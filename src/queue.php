<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
// Warteschlange: holt offene Anfragen aus der Datenbank und ruft die API parallel auf.
// Läuft entweder im Webserver (angestoßen durch Browser oder Cron-URL) oder als CLI-Dauerprozess.
declare(strict_types=1);

require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/endpoints.php';
require_once __DIR__ . '/tai.php';

/** Anfragen, deren Prozess abgebrochen wurde (z. B. Zeitlimit des Webservers), wieder einreihen. */
function recover_stale(): void
{
    $limit = (int) config('ai.timeout_seconds') + 30;
    $max = (int) config('ai.max_attempts');
    $stale = "status='running' AND (started_at IS NULL OR started_at < NOW() - INTERVAL $limit SECOND)";
    q("UPDATE messages SET status='error', error='Prozess wurde abgebrochen', content='Das hat leider nicht geklappt. Bitte versucht es noch einmal.'
       WHERE $stale AND attempts >= $max");
    q("UPDATE messages SET status='pending', error='Prozess wurde abgebrochen', next_attempt_at=NOW() WHERE $stale");
}

/** Reserviert startbereite Anfragen. Die Datenbanksperre verhindert, dass zwei Prozesse Limits überschreiten. */
function claim_jobs(): array
{
    if ((int) q("SELECT GET_LOCK(CONCAT('minigame_claim_', DATABASE()), 5)")->fetchColumn() !== 1) {
        return [];
    }
    try {
        recover_stale();
        assign_missing_endpoints();
        $paused = paused_endpoints();
        $claimed = [];
        foreach (endpoints() as $name => $ep) {
            $name = (string) $name;
            if (in_array($name, $paused, true)) {
                continue;
            }
            $running = (int) q("SELECT COUNT(*) FROM messages WHERE endpoint=? AND status='running'", [$name])->fetchColumn();
            $recent = (int) q('SELECT COUNT(*) FROM messages WHERE endpoint=? AND started_at > NOW() - INTERVAL 60 SECOND', [$name])->fetchColumn();
            $free = min((int) $ep['max_parallel'] - $running, (int) $ep['requests_per_minute'] - $recent);
            if ($free <= 0) {
                continue;
            }
            $jobs = q(
                "SELECT m.id, m.chat_id, m.attempts, w.id AS workshop_id, w.model, w.system_prompt
                 FROM messages m JOIN chats c ON c.id=m.chat_id JOIN sessions s ON s.id=c.session_id
                 JOIN workshops w ON w.id=s.workshop_id
                 WHERE s.endpoint=? AND m.status='pending' AND m.next_attempt_at<=NOW() AND w.status='open' AND c.locked_at IS NULL
                 ORDER BY m.next_attempt_at, m.id LIMIT " . (int) $free, [$name]
            )->fetchAll();
            foreach ($jobs as $job) {
                $used = endpoint_model($ep, (string) $job['model']);
                q("UPDATE messages SET status='running', endpoint=?, model=?, attempts=attempts+1, started_at=NOW() WHERE id=?", [$name, $used, $job['id']]);
                $claimed[] = $job + ['api' => $name, 'type' => endpoint_type($ep), 'model_used' => $used];
            }
        }
        return $claimed;
    } finally {
        q("SELECT RELEASE_LOCK(CONCAT('minigame_claim_', DATABASE()))");
    }
}

/** Zweiter Wert: tai_id (oder null bei Rückfall). */
function job_request(array $job): array
{
    $tai = tai_for_job($job);
    $history = q(
        "SELECT role, content FROM messages WHERE chat_id=? AND id<? AND status='done' ORDER BY id DESC LIMIT 20",
        [$job['chat_id'], $job['id']]
    )->fetchAll();
    $html = q('SELECT html FROM artifacts WHERE chat_id=? ORDER BY version DESC LIMIT 1', [$job['chat_id']])->fetchColumn();
    $mode = $job['type'] !== 'uai' ? 'system' : ($tai === null ? 'embed' : 'tai');
    $messages = build_messages($job, array_reverse($history), $html === false ? null : $html, $mode);
    return [ai_request(endpoints()[$job['api']], $job['model_used'], $messages, $tai), $tai];
}

/**
 * @param int $acceptSeconds 0 = Dauerbetrieb. Sonst: so lange neue Anfragen annehmen, laufende zu Ende führen, dann beenden.
 */
function run_queue(int $acceptSeconds, ?Closure $log = null): void
{
    $log ??= fn (string $s) => null;
    $multi = curl_multi_init();
    $running = []; // spl_object_id => [handle, job]
    $begin = time();
    $lastClaim = 0.0;
    $interval = $acceptSeconds === 0 ? 0.5 : 3.0;

    while (true) {
        $accepting = $acceptSeconds === 0 || time() - $begin < $acceptSeconds;
        if (microtime(true) - $lastClaim >= $interval) {
            $lastClaim = microtime(true);
            if ($accepting) {
                foreach (claim_jobs() as $job) {
                    [$ch, $tai] = job_request($job);
                    $job['tai'] = $tai;
                    curl_multi_add_handle($multi, $ch);
                    $running[spl_object_id($ch)] = [$ch, $job];
                    $log("Start #{$job['id']} über {$job['api']}");
                }
            } else {
                q('SELECT 1'); // hält die Datenbankverbindung offen
            }
        }
        if (!$running && $acceptSeconds > 0) {
            return;
        }

        curl_multi_exec($multi, $active);
        while ($info = curl_multi_info_read($multi)) {
            $ch = $info['handle'];
            [, $job] = $running[spl_object_id($ch)];
            $error = $info['result'] === CURLE_OK ? '' : curl_strerror($info['result']);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $r = ai_parse($status, curl_multi_getcontent($ch), (string) $error, $job['type']);
            curl_multi_remove_handle($multi, $ch);
            unset($running[spl_object_id($ch)]);
            if ($r['ok']) {
                endpoint_ok($job['api']);
            } else {
                $pause = endpoint_failed($job['api'], $status, $r['error']);
                if ($pause > 0) {
                    $log("Zugang {$job['api']} pausiert für $pause s");
                }
                // Bei gesperrtem Zugang wartet die Anfrage, damit die Leitung die Session umziehen kann.
                $r['retry'] = $r['retry'] || in_array($status, [401, 402, 403], true) || ($status === 429 && error_is_quota($r['error']));
                if ($status === 404 && !empty($job['tai'])) { // Tailored AI wurde bei der API gelöscht: neu anlegen lassen
                    q('UPDATE workshop_ai SET tai_id=NULL, prompt_hash=\'\', last_error=NULL WHERE tai_id=?', [$job['tai']]);
                    $r['retry'] = true;
                }
            }
            finish_job($job, $r, $log);
        }

        if ($running) {
            if (curl_multi_select($multi, 0.5) === -1) {
                usleep(100_000);
            }
        } else {
            usleep(500_000);
        }
    }
}

function finish_job(array $job, array $r, Closure $log): void
{
    $id = $job['id'];
    $name = $job['api'];
    if (!$r['ok']) {
        $attempt = (int) $job['attempts'] + 1;
        if ($r['retry'] && $attempt < (int) config('ai.max_attempts')) {
            q("UPDATE messages SET status='pending', error=?, next_attempt_at=NOW() + INTERVAL ? SECOND WHERE id=? AND status='running'",
                [mb_substr($r['error'], 0, 500), $attempt * 15, $id]);
            $log("Wiederholung #$id nach Fehler bei $name: {$r['error']}");
        } else {
            q("UPDATE messages SET status='error', error=?, content=? WHERE id=? AND status='running'",
                [mb_substr($r['error'], 0, 500), 'Das hat leider nicht geklappt. Bitte versucht es noch einmal.', $id]);
            $log("Fehler #$id bei $name: {$r['error']}");
        }
        return;
    }
    [$text, $html] = split_artifact($r['content'], $r['finish']);
    db()->beginTransaction();
    $st = q("UPDATE messages SET status='done', content=?, error=NULL, finish_reason=?, tokens_in=?, tokens_out=? WHERE id=? AND status='running'",
        [$text, $r['finish'], $r['in'], $r['out'], $id]);
    if ($st->rowCount() === 1 && $html !== null) {
        $version = (int) q('SELECT COALESCE(MAX(version),0)+1 FROM artifacts WHERE chat_id=?', [$job['chat_id']])->fetchColumn();
        q('INSERT INTO artifacts (chat_id, message_id, version, html) VALUES (?,?,?,?)', [$job['chat_id'], $id, $version, $html]);
    }
    db()->commit();
    $log("Fertig #$id über $name, {$job['model_used']} ({$r['in']}/{$r['out']} Tokens" . ($job['type'] === 'uai' && empty($job['tai']) ? ', ohne Tailored AI' : '') . ')');
}

/** Beantwortet die Anfrage sofort (wenn der Server das kann) und arbeitet danach weiter. */
function work_in_background(int $acceptSeconds = 45): void
{
    ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }
    header('Content-Type: application/json');
    echo '{"ok":true}';
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    }
    run_queue($acceptSeconds);
}
