<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
// Statistik: Anfragen, Tokens und geschätzte Kosten je API-Zugang (UAI), gesamt oder je Workshop.
declare(strict_types=1);
require_once __DIR__ . '/endpoints.php';

/** Preise (USD je Token, umgerechnet von „je 1000 Tokens“) laut GET /api/v1/llm/models, je Zugang, 10 Minuten in der Admin-Sitzung zwischengespeichert. */
function model_prices(string $endpoint): array
{
    $ep = endpoints()[$endpoint] ?? null;
    $cache = $_SESSION['prices_v2'][$endpoint] ?? null;
    if ($ep && endpoint_type($ep) === 'uai' && $cache && $cache['at'] > time() - 600) {
        return $cache['data'];
    }
    $prices = [];
    if ($ep && endpoint_type($ep) !== 'uai') {
        // OpenAI/Azure liefern keine Preise: aus config.php, USD je 1 Mio. Tokens ['modell' => ['in' => 2.5, 'out' => 10]]
        foreach ($ep['prices'] ?? [] as $model => $p) {
            if (isset($p['in'], $p['out'])) {
                $prices[(string) $model] = ['in' => (float) $p['in'] / 1e6, 'out' => (float) $p['out'] / 1e6];
            }
        }
        return $prices;
    }
    if ($ep) {
        $ch = curl_init(rtrim($ep['base_url'], '/') . '/api/v1/llm/models');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['X-Client-ID: ' . $ep['client_id'], 'X-Client-Secret: ' . $ep['client_secret']]]);
        $list = json_decode((string) curl_exec($ch), true)['data'] ?? [];
        foreach (is_array($list) ? $list : [] as $m) {
            // Die API nennt den Preis je 1000 Tokens (nicht je Token). Manche Modelle haben mehrere Stufen
            // (z. B. langer Kontext): wir nehmen die niedrigste, weil unsere Anfragen klein sind.
            $tiers = ['input_tokens' => [], 'output_tokens' => []];
            foreach ($m['costs'] ?? [] as $c) {
                if (isset($tiers[$c['costType'] ?? ''])) {
                    $tiers[$c['costType']][] = (float) $c['cost'] / 1000;
                }
            }
            $p = ['in' => $tiers['input_tokens'] ? min($tiers['input_tokens']) : null, 'out' => $tiers['output_tokens'] ? min($tiers['output_tokens']) : null];
            if (isset($m['modelName']) && $p['in'] !== null && $p['out'] !== null) {
                $prices[$m['modelName']] = $p;
            }
        }
    }
    $_SESSION['prices_v2'][$endpoint] = ['at' => $prices ? time() : time() - 540, 'data' => $prices]; // Fehlschlag nach 60 s erneut versuchen
    return $prices;
}

/** USD je Token oder null, wenn die API für das Modell keinen Preis nennt. */
function price_for(string $endpoint, string $model): ?array
{
    return model_prices($endpoint)[$model] ?? null;
}

function money(float $v): string
{
    return number_format($v, 2, ',', '.') . ' USD';
}

function num(int|float|string|null $v): string
{
    return number_format((float) ($v ?? 0), 0, ',', '.');
}

function stats_page(?int $workshopId): string
{
    $where = $workshopId ? 'AND w.id=' . (int) $workshopId : '';
    $base = "FROM messages m JOIN chats c ON c.id=m.chat_id JOIN sessions s ON s.id=c.session_id JOIN workshops w ON w.id=s.workshop_id
             WHERE m.role='assistant' AND m.endpoint IS NOT NULL $where";
    $agg = "COUNT(*) AS requests, SUM(m.status='done') AS ok, SUM(m.status='error') AS failed,
            COALESCE(SUM(m.tokens_in),0) AS t_in, COALESCE(SUM(m.tokens_out),0) AS t_out,
            AVG(CASE WHEN m.status='done' THEN TIMESTAMPDIFF(SECOND, m.started_at, m.updated_at) END) AS secs,
            SUM(m.finish_reason='length') AS cut";

    // je Zugang und Modell (für die Kostenrechnung)
    $perModel = q("SELECT m.endpoint, COALESCE(m.model, w.model) AS model, $agg $base GROUP BY m.endpoint, COALESCE(m.model, w.model) ORDER BY m.endpoint, COALESCE(m.model, w.model)")->fetchAll();
    $byEp = [];
    foreach ($perModel as $r) {
        $e = &$byEp[$r['endpoint']];
        $e ??= ['requests' => 0, 'ok' => 0, 'failed' => 0, 't_in' => 0, 't_out' => 0, 'cut' => 0, 'secs' => 0.0, 'cost' => 0.0, 'unpriced' => 0, 'models' => []];
        $price = price_for($r['endpoint'], $r['model']);
        $e['requests'] += (int) $r['requests'];
        $e['ok'] += (int) $r['ok'];
        $e['failed'] += (int) $r['failed'];
        $e['t_in'] += (int) $r['t_in'];
        $e['t_out'] += (int) $r['t_out'];
        $e['cut'] += (int) $r['cut'];
        $e['secs'] += (float) $r['secs'] * (int) $r['ok'];
        if ($price) {
            $e['cost'] += $r['t_in'] * $price['in'] + $r['t_out'] * $price['out'];
        } else {
            $e['unpriced'] += (int) $r['t_in'] + (int) $r['t_out'];
        }
        $e['models'][$r['model']] = true;
        unset($e);
    }

    // Verbrauch im laufenden Monat (alle Workshops): das Guthaben setzt sich am 1. jeden Monats zurück.
    $monthCost = [];
    foreach (q("SELECT m.endpoint, COALESCE(m.model, w.model) AS model, COALESCE(SUM(m.tokens_in),0) AS t_in, COALESCE(SUM(m.tokens_out),0) AS t_out
                FROM messages m JOIN chats c ON c.id=m.chat_id JOIN sessions s ON s.id=c.session_id JOIN workshops w ON w.id=s.workshop_id
                WHERE m.role='assistant' AND m.endpoint IS NOT NULL AND m.created_at >= DATE_FORMAT(NOW(), '%Y-%m-01') GROUP BY m.endpoint, COALESCE(m.model, w.model)") as $r) {
        $pr = price_for($r['endpoint'], $r['model']);
        $monthCost[$r['endpoint']] = ($monthCost[$r['endpoint']] ?? 0.0) + ($pr ? $r['t_in'] * $pr['in'] + $r['t_out'] * $pr['out'] : 0.0);
    }
    $monthStart = q("SELECT DATE_FORMAT(NOW(), '01.%m.%Y')")->fetchColumn();
    $configured = endpoints();
    $names = array_values(array_unique([...array_map('strval', array_keys($configured)), ...array_keys($byEp)]));
    $sum = ['requests' => 0, 'ok' => 0, 'failed' => 0, 't_in' => 0, 't_out' => 0, 'cost' => 0.0];
    $rows = '';
    $credit = '';
    foreach ($names as $n) {
        $e = $byEp[$n] ?? ['requests' => 0, 'ok' => 0, 'failed' => 0, 't_in' => 0, 't_out' => 0, 'cut' => 0, 'secs' => 0, 'cost' => 0.0, 'unpriced' => 0, 'models' => []];
        foreach (['requests', 'ok', 'failed', 't_in', 't_out', 'cost'] as $k) {
            $sum[$k] += $e[$k];
        }
        $avg = $e['ok'] > 0 ? round($e['secs'] / $e['ok'], 1) . ' s' : '–';
        $rows .= '<tr><td>' . e($n) . (isset($configured[$n]) ? '<br><small>' . e(endpoint_label($configured[$n])) . '</small>' : '') . '</td><td>' . num($e['requests']) . '</td><td>' . num($e['ok']) . '</td><td>' . ($e['failed'] ? '<span class="error">' . num($e['failed']) . '</span>' : '0')
            . '</td><td>' . num($e['t_in']) . '</td><td>' . num($e['t_out']) . '</td><td>' . num($e['t_in'] + $e['t_out']) . '</td><td>' . $avg . '</td><td>' . num($e['cut']) . '</td>'
            . '<td>' . money($e['cost']) . ($e['unpriced'] ? '<br><small>ohne Preis: ' . num($e['unpriced']) . ' Tokens</small>' : '') . '</td></tr>';
        $budget = $configured[$n]['credit'] ?? null;
        if (!$workshopId && $budget !== null) {
            $used = $monthCost[$n] ?? 0.0;
            $left = (float) $budget - $used;
            $pct = $budget > 0 ? min(100, max(0, round($used / (float) $budget * 100))) : 0;
            $credit .= '<tr><td>' . e($n) . '</td><td>' . money((float) $budget) . '</td><td>' . money($used) . ' (' . $pct . ' %)</td><td>'
                . ($left < 0 ? '<span class="error">' . money($left) . '</span>' : money($left)) . '</td></tr>';
        }
    }
    $rows .= '<tr><th>Summe</th><th>' . num($sum['requests']) . '</th><th>' . num($sum['ok']) . '</th><th>' . num($sum['failed']) . '</th><th>' . num($sum['t_in']) . '</th><th>' . num($sum['t_out'])
        . '</th><th>' . num($sum['t_in'] + $sum['t_out']) . '</th><th></th><th></th><th>' . money($sum['cost']) . '</th></tr>';

    $out = '<table><tr><th>Zugang</th><th>Anfragen</th><th>Erfolgreich</th><th>Fehler</th><th>Tokens Eingabe</th><th>Tokens Ausgabe</th><th>Tokens gesamt</th><th>Ø Dauer</th><th>Abgeschnitten</th><th>Kosten (geschätzt)</th></tr>' . $rows . '</table>';
    $used = '';
    foreach ($names as $n) {
        foreach (array_keys($byEp[$n]['models'] ?? []) as $model) {
            $p = price_for($n, (string) $model);
            $used .= '<tr><td>' . e($n) . '</td><td>' . e((string) $model) . '</td><td>' . ($p ? e(sprintf('%.4f', $p['in'] * 1e6)) . ' / ' . e(sprintf('%.4f', $p['out'] * 1e6)) : 'kein Preis') . '</td></tr>';
        }
    }
    if ($used !== '') {
        $out .= '<details><summary>Verwendete Preise (USD je 1 Mio. Tokens, Eingabe / Ausgabe; Uni-API aus der Modellliste, OpenAI/Azure aus config.php)</summary><table><tr><th>Zugang</th><th>Modell</th><th>Preis</th></tr>' . $used . '</table></details>';
    }
    if ($credit !== '') {
        $out .= '<h2>Guthaben im laufenden Monat (Schätzung)</h2><p><small>Monatsguthaben aus <code>config.php</code>, gezählt ab dem 1. des Monats ' . e($monthStart) . ', danach wieder voll.</small></p><table><tr><th>Zugang</th><th>Guthaben pro Monat</th><th>Verbraucht seit 1.</th><th>Rest</th></tr>' . $credit . '</table>';
    } elseif (!$workshopId) {
        $out .= '<p><small>Für eine Restguthaben-Anzeige in <code>config.php</code> je Zugang <code>\'credit\' => 100.0</code> pro Monat in USD eintragen.</small></p>';
    }

    // je Tag (letzte 30 Tage) und Zugang
    $days = q("SELECT DATE(m.created_at) AS d, m.endpoint, COUNT(*) AS n, COALESCE(SUM(m.tokens_in+m.tokens_out),0) AS t $base AND m.created_at > NOW() - INTERVAL 30 DAY
               GROUP BY d, m.endpoint ORDER BY d DESC, m.endpoint")->fetchAll();
    if ($days) {
        $out .= '<h2>Verlauf je Tag</h2><table><tr><th>Tag</th><th>Zugang</th><th>Anfragen</th><th>Tokens</th></tr>';
        foreach ($days as $d) {
            $out .= '<tr><td>' . e($d['d']) . '</td><td>' . e($d['endpoint']) . '</td><td>' . num($d['n']) . '</td><td>' . num($d['t']) . '</td></tr>';
        }
        $out .= '</table>';
    }

    if (!$workshopId) { // je Workshop und Zugang
        $per = q("SELECT w.id, w.title, COALESCE(m.model, w.model) AS model, m.endpoint, $agg $base GROUP BY w.id, w.title, COALESCE(m.model, w.model), m.endpoint ORDER BY w.id DESC, m.endpoint")->fetchAll();
        if ($per) {
            $out .= '<h2>Je Workshop</h2><table><tr><th>Workshop</th><th>Zugang</th><th>Anfragen</th><th>Fehler</th><th>Tokens Eingabe</th><th>Tokens Ausgabe</th><th>Kosten (geschätzt)</th></tr>';
            foreach ($per as $r) {
                $p = price_for($r['endpoint'], $r['model']);
                $cost = $p ? $r['t_in'] * $p['in'] + $r['t_out'] * $p['out'] : null;
                $out .= '<tr><td><a href="admin.php?a=stats&id=' . (int) $r['id'] . '">' . e($r['title']) . '</a></td><td>' . e($r['endpoint']) . '</td><td>' . num($r['requests']) . '</td><td>' . num($r['failed'])
                    . '</td><td>' . num($r['t_in']) . '</td><td>' . num($r['t_out']) . '</td><td>' . ($cost === null ? '<small>kein API-Preis für ' . e($r['model']) . '</small>' : money($cost)) . '</td></tr>';
            }
            $out .= '</table>';
        }
    } else { // je Team
        $teams = q("SELECT s.nickname, m.endpoint, COUNT(*) AS n, COALESCE(SUM(m.tokens_in),0) AS t_in, COALESCE(SUM(m.tokens_out),0) AS t_out $base GROUP BY s.id, s.nickname, m.endpoint ORDER BY SUM(m.tokens_in+m.tokens_out) DESC")->fetchAll();
        if ($teams) {
            $out .= '<h2>Je Team</h2><table><tr><th>Team</th><th>Zugang</th><th>Anfragen</th><th>Tokens Eingabe</th><th>Tokens Ausgabe</th></tr>';
            foreach ($teams as $t) {
                $out .= '<tr><td>' . e($t['nickname']) . '</td><td>' . e($t['endpoint']) . '</td><td>' . num($t['n']) . '</td><td>' . num($t['t_in']) . '</td><td>' . num($t['t_out']) . '</td></tr>';
            }
            $out .= '</table>';
        }
    }
    return $out . '<p><small>Gezählt werden Antworten, die über die Plattform gelaufen sind. Fehlgeschlagene Anfragen haben keine Token-Angabe, Systemtest-Aufrufe zählen nicht. '
        . 'Die Kosten sind eine Schätzung: Tokens mal Preis laut Modellliste der API (die API nennt den Preis je 1000 Tokens, bei mehreren Preisstufen gilt die niedrigste). Das echte Guthaben steht nur beim Anbieter, die API meldet es nicht.</small></p>';
}
