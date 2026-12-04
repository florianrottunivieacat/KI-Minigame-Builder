<?php
// Admin-Seite "Systemtest": ersetzt die Prüfung per Kommandozeile.
declare(strict_types=1);
require_once __DIR__ . '/queue.php';

function http_status(string $url): int
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_NOBODY => true]);
    curl_exec($ch);
    return (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
}

function check_page(string $csrf, bool $isPost): string
{
    $out = '';
    $names = array_map('strval', array_keys(endpoints()));
    $model = $isPost ? post('model', 100) : 'gpt-4o';

    if ($isPost && in_array(post('api'), $names, true)) {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $ep = endpoints()[post('api')];
        $start = microtime(true);
        if (post('test') === 'models') {
            $ch = curl_init(rtrim($ep['base_url'], '/') . '/api/v1/llm/models');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => ['X-Client-ID: ' . $ep['client_id'], 'X-Client-Secret: ' . $ep['client_secret']]]);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $list = json_decode((string) $raw, true)['data'] ?? null;
            if ($status === 200 && is_array($list)) {
                $out .= '<h2>Modelle bei ' . e(post('api')) . '</h2><table><tr><th>Modell</th><th>Max. Antwort (Tokens)</th></tr>';
                foreach ($list as $m) {
                    $out .= '<tr><td>' . e((string) ($m['modelName'] ?? '?')) . '</td><td>' . (int) ($m['outputTokenLimit'] ?? 0) . '</td></tr>';
                }
                $out .= '</table>';
            } else {
                $out .= '<p class="error">HTTP ' . $status . ' ' . e(curl_error($ch) ?: mb_substr((string) $raw, 0, 400)) . '</p>';
            }
        } else {
            $workshop = ['system_prompt' => 'Technischer Test.'];
            $ch = ai_request($ep, $model, build_messages($workshop, [['role' => 'user', 'content' => 'Erstelle ein kurzes Story-Game im Weltraum mit 5 Szenen.']], null));
            $raw = curl_exec($ch);
            $r = ai_parse((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $raw === false ? null : $raw, curl_error($ch));
            $seconds = round(microtime(true) - $start, 1);
            if ($r['ok']) {
                [, $html] = split_artifact($r['content'], $r['finish']);
                $out .= '<h2>Probespiel bei ' . e(post('api')) . '</h2><p>Dauer ' . $seconds . ' s · Tokens ' . $r['in'] . ' / ' . $r['out'] . ' · finishReason ' . e((string) $r['finish'])
                    . ' · ' . ($html !== null ? '✅ vollständige HTML-Datei' : '<span class="error">keine vollständige HTML-Datei</span>') . '</p>';
            } else {
                $out .= '<p class="error">Nach ' . $seconds . ' s: ' . e($r['error']) . '</p>';
            }
        }
    }

    $options = implode('', array_map(fn ($n) => '<option' . ($isPost && post('api') === $n ? ' selected' : '') . '>' . e($n) . '</option>', $names));
    $out .= '<h2>API testen</h2><form method="post">' . $csrf . '<label>Zugang<select name="api">' . $options . '</select></label>'
        . '<label>Modell für das Probespiel<input name="model" value="' . e($model) . '"></label>'
        . '<button name="test" value="models">Modelle abrufen</button> <button name="test" value="chat">Probespiel erzeugen (kann Minuten dauern)</button></form>';

    $leak = http_status(url('/schema.sql'));
    $fast = function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    $out .= '<h2>Server</h2><table>'
        . '<tr><th>PHP</th><td>' . e(PHP_VERSION . ' (' . PHP_SAPI . ')') . '</td></tr>'
        . '<tr><th>Antwort vor Arbeitsende möglich</th><td>' . ($fast ? 'ja' : 'nein (funktioniert trotzdem, bitte Lasttest machen)') . '</td></tr>'
        . '<tr><th>max_execution_time</th><td>' . e((string) ini_get('max_execution_time')) . ' s' . (function_exists('set_time_limit') ? ' (wird aufgehoben)' : ' <span class="error">nicht änderbar</span>') . '</td></tr>'
        . '<tr><th>Interne Dateien geschützt</th><td>' . ($leak === 200 ? '<span class="error">NEIN: ' . e(url('/schema.sql')) . ' ist abrufbar. Webverzeichnis auf public/ legen!</span>' : 'schema.sql nicht abrufbar (HTTP ' . $leak . ')') . '</td></tr>'
        . '<tr><th>install.php</th><td>' . (is_file(__DIR__ . '/../public/install.php') ? '<span class="error">noch vorhanden, bitte löschen</span>' : 'gelöscht') . '</td></tr></table>'
        . '<h2>Cronjob (optional)</h2><p>Anfragen laufen auch ohne Cron, solange eine Teamseite geöffnet ist. Zusätzlich möglich, jede Minute:</p><p class="url">' . e(url('/cron.php?key=' . cron_key())) . '</p>'
        . '<p>Nächtliches Backup auf dem Server:</p><p class="url">' . e(url('/cron.php?task=backup&key=' . cron_key())) . '</p>';
    return $out;
}
