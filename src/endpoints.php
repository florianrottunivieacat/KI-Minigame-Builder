<?php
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
            'weight' => 1,
            'max_parallel' => $ai['max_parallel'] ?? 10,
            'requests_per_minute' => $ai['requests_per_minute'] ?? 30,
        ];
    }
    return $out;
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
    $names = array_map('strval', array_keys($all));
    $names = array_values(array_diff($names, paused_endpoints())) ?: $names;
    $count = q('SELECT endpoint, COUNT(*) FROM sessions WHERE workshop_id=? AND endpoint IS NOT NULL GROUP BY endpoint', [$workshopId])
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $score = fn (string $n) => ((int) ($count[$n] ?? 0) + 1) / max(0.01, (float) $all[$n]['weight']);
    usort($names, fn ($a, $b) => $score($a) <=> $score($b));
    return $names[0];
}

/** Sessions ohne (oder mit nicht mehr konfiguriertem) Zugang zuteilen, etwa nach einem Update. */
function assign_missing_endpoints(): void
{
    $names = array_map('strval', array_keys(endpoints()));
    $marks = implode(',', array_fill(0, count($names), '?'));
    foreach (q("SELECT id, workshop_id FROM sessions WHERE endpoint IS NULL OR endpoint NOT IN ($marks) ORDER BY id", $names)->fetchAll() as $s) {
        q('UPDATE sessions SET endpoint=? WHERE id=?', [assign_endpoint((int) $s['workshop_id']), $s['id']]);
    }
}

/** Manueller Umzug durch die Workshop-Leitung; wartende Anfragen starten sofort neu. */
function move_session(int $sessionId, int $workshopId, string $target): void
{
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
function endpoint_failed(string $name, int $status, string $error): int
{
    q('INSERT INTO endpoint_state (name, failures, last_error, last_error_at) VALUES (?,1,?,NOW())
       ON DUPLICATE KEY UPDATE failures=failures+1, last_error=VALUES(last_error), last_error_at=NOW()',
        [$name, mb_substr($error, 0, 500)]);
    $failures = (int) q('SELECT failures FROM endpoint_state WHERE name=?', [$name])->fetchColumn();
    $seconds = match (true) {
        in_array($status, [401, 402, 403], true) => 300, // Zugang abgelehnt oder Kontingent erschöpft
        $status === 429                          => 60,
        $failures >= FAILURES_BEFORE_PAUSE       => 120,
        default                                  => 0,
    };
    if ($seconds > 0) {
        q('UPDATE endpoint_state SET paused_until=NOW() + INTERVAL ? SECOND WHERE name=?', [$seconds, $name]);
    }
    return $seconds;
}
