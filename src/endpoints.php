<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
declare(strict_types=1);

// Verteilt Sessions auf mehrere API-Zugänge. Eine Session bleibt fix bei ihrem Zugang.

const FAILURES_BEFORE_PAUSE = 3;

/** @return array<string,array> Zugänge nach Name */
function endpoints(): array
{
    $ai = $GLOBALS['config']['ai'];
    $list = $ai['endpoints'] ?? ['api1' => [ // ältere config.php mit nur einem Zugang
        'base_url' => $ai['base_url'], 'client_id' => $ai['client_id'], 'client_secret' => $ai['client_secret'],
    ]];
    $out = [];
    foreach ($list as $name => $ep) {
        $out[(string) $name] = $ep + [
            'type' => 'uai', // uai = Uni-Wien-API, openai = OpenAI und kompatible Server, azure = Azure OpenAI
            'weight' => 1,
            'max_parallel' => $ai['max_parallel'] ?? 10,
            'requests_per_minute' => $ai['requests_per_minute'] ?? 30,
        ];
    }
    return $out;
}

function endpoint_type(array $ep): string
{
    return in_array($ep['type'] ?? 'uai', ['openai', 'azure'], true) ? $ep['type'] : 'uai';
}

function endpoint_label(array $ep): string
{
    return ['uai' => 'Uni-API', 'openai' => 'OpenAI-kompatibel', 'azure' => 'Azure OpenAI'][endpoint_type($ep)];
}

/** Modellname bei diesem Zugang: model_map, sonst default_model, sonst der Name des Workshops. */
function endpoint_model(array $ep, string $workshopModel): string
{
    return (string) (($ep['model_map'][$workshopModel] ?? null) ?: ($ep['default_model'] ?? null) ?: $workshopModel);
}

/** Erlaubte Zugänge eines Workshops. Ohne Auswahl (NULL) nur die Uni-Zugänge; gibt es keine, alle. @return string[] */
function allowed_endpoints(?string $stored): array
{
    $all = endpoints();
    $names = array_map('strval', array_keys($all));
    if ($stored !== null && $stored !== '') {
        $picked = array_values(array_intersect($names, explode(',', $stored)));
        if ($picked) {
            return $picked;
        }
    }
    return array_values(array_filter($names, fn ($n) => endpoint_type($all[$n]) === 'uai')) ?: $names;
}

function workshop_endpoints(int $workshopId): array
{
    return allowed_endpoints(q('SELECT endpoints FROM workshops WHERE id=?', [$workshopId])->fetchColumn() ?: null);
}

/** Namen der Zugänge, die laut Datenbank gerade pausieren. */
function paused_endpoints(): array
{
    return q('SELECT name FROM endpoint_state WHERE paused_until > NOW()')->fetchAll(PDO::FETCH_COLUMN);
}

/** Zugang für eine neue Session: wenigste Sessions im Workshop im Verhältnis zum Gewicht, pausierte nur notfalls. */
function assign_endpoint(int $workshopId): string
{
    $all = endpoints();
    $names = workshop_endpoints($workshopId);
    $names = array_values(array_diff($names, paused_endpoints())) ?: $names;
    $count = q('SELECT endpoint, COUNT(*) FROM sessions WHERE workshop_id=? AND endpoint IS NOT NULL GROUP BY endpoint', [$workshopId])
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $score = fn (string $n) => ((int) ($count[$n] ?? 0) + 1) / max(0.01, (float) $all[$n]['weight']);
    usort($names, fn ($a, $b) => $score($a) <=> $score($b));
    return $names[0];
}

/** Sessions ohne (oder mit nicht mehr konfiguriertem bzw. nicht mehr erlaubtem) Zugang zuteilen, etwa nach einem Update. */
function assign_missing_endpoints(): void
{
    $names = array_map('strval', array_keys(endpoints()));
    $marks = implode(',', array_fill(0, count($names), '?'));
    $todo = q("SELECT id, workshop_id FROM sessions WHERE endpoint IS NULL OR endpoint NOT IN ($marks) ORDER BY id", $names)->fetchAll();
    // Hat die Leitung die Auswahl eines Workshops eingeschränkt, ziehen Sessions an nicht mehr erlaubten Zugängen um.
    foreach (q('SELECT s.id, s.workshop_id, s.endpoint, w.endpoints FROM sessions s JOIN workshops w ON w.id=s.workshop_id WHERE w.endpoints IS NOT NULL')->fetchAll() as $s) {
        if (!in_array($s['endpoint'], allowed_endpoints($s['endpoints']), true) && !in_array($s['id'], array_column($todo, 'id'), false)) {
            $todo[] = $s;
        }
    }
    foreach ($todo as $s) {
        q('UPDATE sessions SET endpoint=? WHERE id=?', [assign_endpoint((int) $s['workshop_id']), $s['id']]);
    }
}

/** Manueller Umzug durch die Workshop-Leitung; wartende Anfragen starten sofort neu. */
function move_session(int $sessionId, int $workshopId, string $target): void
{
    if (!in_array($target, workshop_endpoints($workshopId), true)) {
        return; // nur auf Zugänge, die dieser Workshop nutzen darf
    }
    q('UPDATE sessions SET endpoint=? WHERE id=? AND workshop_id=?', [$target, $sessionId, $workshopId]);
    q("UPDATE messages m JOIN chats c ON c.id=m.chat_id JOIN sessions s ON s.id=c.session_id
       SET m.attempts=0, m.next_attempt_at=NOW()
       WHERE s.id=? AND s.workshop_id=? AND m.status='pending'", [$sessionId, $workshopId]);
}

function endpoint_ok(string $name): void
{
    q('INSERT INTO endpoint_state (name, failures, last_ok_at) VALUES (?,0,NOW())
       ON DUPLICATE KEY UPDATE failures=0, paused_until=NULL, last_ok_at=NOW()', [$name]);
}

/** Merkt Fehler und pausiert den Zugang, wenn er gesperrt, ausgeschöpft oder wiederholt gestört ist. */
/** OpenAI meldet ein leeres Guthaben als 429 mit insufficient_quota; das ist keine kurze Überlastung. */
function error_is_quota(string $error): bool
{
    return (bool) preg_match('/insufficient_quota|billing_hard_limit|exceeded your current quota|quota exceeded/i', $error);
}

function endpoint_failed(string $name, int $status, string $error): int
{
    q('INSERT INTO endpoint_state (name, failures, last_error, last_error_at) VALUES (?,1,?,NOW())
       ON DUPLICATE KEY UPDATE failures=failures+1, last_error=VALUES(last_error), last_error_at=NOW()',
        [$name, mb_substr($error, 0, 500)]);
    $failures = (int) q('SELECT failures FROM endpoint_state WHERE name=?', [$name])->fetchColumn();
    $seconds = match (true) {
        in_array($status, [401, 402, 403], true) => 300, // Zugang abgelehnt oder Kontingent erschöpft
        $status === 429 && error_is_quota($error) => 900, // Guthaben leer (OpenAI)
        $status === 429                          => 60,
        $failures >= FAILURES_BEFORE_PAUSE       => 120,
        default                                  => 0,
    };
    if ($seconds > 0) {
        q('UPDATE endpoint_state SET paused_until=NOW() + INTERVAL ? SECOND WHERE name=?', [$seconds, $name]);
    }
    return $seconds;
}
