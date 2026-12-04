<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/endpoints.php';
security_headers();
session_name('mg_admin');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => str_starts_with(config('base_url'), 'https://'), 'path' => '/']);
session_start();

$action = is_string($_GET['a'] ?? null) ? $_GET['a'] : '';
$id = (int) ($_GET['id'] ?? 0);
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$_SESSION['csrf'] ??= token();
$csrf = '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
if ($isPost && !hash_equals($_SESSION['csrf'], post('csrf'))) {
    fail(403, 'Sitzung abgelaufen. Bitte neu laden.');
}

if (empty($_SESSION['admin'])) {
    $error = '';
    if ($isPost) {
        $u = q('SELECT * FROM users WHERE email=?', [post('email', 190)])->fetch();
        if ($u && password_verify((string) ($_POST['password'] ?? ''), $u['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin'] = (int) $u['id'];
            redirect('admin.php');
        }
        sleep(2);
        $error = '<p class="error">Anmeldung fehlgeschlagen.</p>';
    }
    page('Admin', '<main class="card"><h1>Admin</h1>' . $error . '<form method="post">' . $csrf
        . '<label>E-Mail<input type="email" name="email" required></label><label>Passwort<input type="password" name="password" required></label><button>Anmelden</button></form></main>');
    exit;
}

const STATUS = ['open' => 'offen', 'paused' => 'pausiert', 'closed' => 'beendet'];


function layout(string $title, string $body): void
{
    page($title, '<main class="card wide"><p><a href="admin.php">Workshops</a></p><h1>' . e($title) . '</h1>' . $body . '</main>', true);
}

if ($action === 'logout' && $isPost) {
    session_destroy();
    redirect('admin.php');
}

if ($action === 'check') {
    require __DIR__ . '/../src/check.php';
    layout('Systemtest', check_page($csrf, $isPost));
    exit;
}

if ($action === 'export' && $isPost) {
    require __DIR__ . '/../src/export.php';
    set_time_limit(300);
    $path = build_export($id ?: null);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="export-' . ($id ? "workshop-$id" : 'alle') . '-' . date('Ymd-Hi') . '.zip"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    unlink($path);
    exit;
}

if ($action === 'backup' && $isPost) {
    require __DIR__ . '/../src/backup.php';
    set_time_limit(300);
    $tmp = tmpfile();
    write_backup($tmp);
    rewind($tmp);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="minigame-' . date('Ymd-His') . '.mgbak"');
    fpassthru($tmp);
    exit;
}

if ($action === 'edit') {
    $w = $id ? q('SELECT * FROM workshops WHERE id=?', [$id])->fetch() : [
        'title' => '', 'task_text' => 'Erfindet ein Story-Game mit mindestens drei Entscheidungen.',
        'system_prompt' => 'Hilf dem Team, Schritt für Schritt ein verzweigtes Story-Game zu entwickeln. Stelle am Ende eine Frage, die die Idee weiterbringt.',
        'consent_text' => '', 'model' => 'gpt-4o', 'status' => 'paused', 'max_sessions' => 20, 'max_messages' => 40,
    ];
    if (!$w) {
        fail(404, 'Workshop nicht gefunden.');
    }
    $error = '';
    if ($isPost) {
        foreach (['title' => 150, 'task_text' => 5000, 'system_prompt' => 8000, 'consent_text' => 10000, 'model' => 100] as $f => $max) {
            $w[$f] = post($f, $max);
        }
        $w['status'] = isset(STATUS[post('status')]) ? post('status') : 'paused';
        $w['max_sessions'] = max(1, min(500, (int) post('max_sessions')));
        $w['max_messages'] = max(1, min(500, (int) post('max_messages')));
        $hours = (int) post('join_hours');
        if ($w['title'] === '' || $w['model'] === '' || $w['consent_text'] === '') {
            $error = '<p class="error">Titel, Modell und Zustimmungstext sind Pflicht.</p>';
        } else {
            $values = [$w['title'], $w['system_prompt'], $w['task_text'], $w['consent_text'], $w['model'], $w['status'], $w['max_sessions'], $w['max_messages']];
            if ($id) {
                q('UPDATE workshops SET title=?, system_prompt=?, task_text=?, consent_text=?, model=?, status=?, max_sessions=?, max_messages=? WHERE id=?', [...$values, $id]);
            } else {
                q('INSERT INTO workshops (title, system_prompt, task_text, consent_text, model, status, max_sessions, max_messages, join_token, join_expires_at)
                   VALUES (?,?,?,?,?,?,?,?,?,NOW())', [...$values, token()]);
                $id = (int) db()->lastInsertId();
                $hours = $hours ?: 8;
            }
            if ($hours > 0) {
                q('UPDATE workshops SET join_expires_at=NOW() + INTERVAL ? HOUR WHERE id=?', [min($hours, 720), $id]);
            }
            redirect('admin.php?a=workshop&id=' . $id);
        }
    }
    $input = fn (string $label, string $name, string $type = 'text') => "<label>$label<input type=\"$type\" name=\"$name\" value=\"" . e((string) $w[$name]) . '" required></label>';
    $area = fn (string $label, string $name, int $rows) => "<label>$label<textarea name=\"$name\" rows=\"$rows\">" . e($w[$name]) . '</textarea></label>';
    $options = '';
    foreach (STATUS as $key => $label) {
        $options .= "<option value=\"$key\"" . ($w['status'] === $key ? ' selected' : '') . ">$label</option>";
    }
    layout($id ? 'Workshop bearbeiten' : 'Neuer Workshop', $error . '<form method="post">' . $csrf
        . $input('Titel', 'title') . $area('Arbeitsauftrag (sehen die Teams)', 'task_text', 3)
        . $area('Instruktionen für die KI', 'system_prompt', 6) . $area('Zustimmungstext (Pflicht-Checkbox)', 'consent_text', 8)
        . $input('Modell', 'model') . "<label>Status<select name=\"status\">$options</select></label>"
        . $input('Maximale Teams', 'max_sessions', 'number') . $input('Nachrichten je Team', 'max_messages', 'number')
        . '<label>Beitritts-QR gültig für weitere Stunden (leer = unverändert, neu: 8)<input type="number" name="join_hours" min="1" max="720"></label>'
        . '<button>Speichern</button></form>');
    exit;
}

if ($action === 'workshop') {
    $w = q('SELECT * FROM workshops WHERE id=?', [$id])->fetch() ?: fail(404, 'Workshop nicht gefunden.');
    $apiNames = array_map('strval', array_keys(endpoints()));
    if ($isPost && in_array(post('target'), $apiNames, true)) {
        $ids = post('move') !== '' ? [(int) post('move')]
            : q('SELECT id FROM sessions WHERE workshop_id=? AND endpoint=?', [$id, post('from')])->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $sessionId) {
            move_session((int) $sessionId, $id, post('target'));
        }
        redirect('admin.php?a=workshop&id=' . $id);
    }
    if ($isPost && isset(STATUS[post('status')])) {
        q('UPDATE workshops SET status=? WHERE id=?', [post('status'), $id]);
        redirect('admin.php?a=workshop&id=' . $id);
    }
    $buttons = '';
    foreach (STATUS as $key => $label) {
        $buttons .= "<button name=\"status\" value=\"$key\"" . ($w['status'] === $key ? ' disabled' : '') . ">$label</button> ";
    }
    $rows = '';
    $sessions = q(
        "SELECT s.*, c.id AS chat_id, c.locked_at,
           (SELECT COUNT(*) FROM messages m WHERE m.chat_id=c.id AND m.role='user') AS msgs,
           (SELECT COALESCE(SUM(tokens_in+tokens_out),0) FROM messages m WHERE m.chat_id=c.id) AS tokens
         FROM sessions s JOIN chats c ON c.session_id=s.id WHERE s.workshop_id=? ORDER BY s.id", [$id]
    )->fetchAll();
    foreach ($sessions as $s) {
        $dialog = 'qr' . (int) $s['chat_id'];
        $link = url('/index.php?r=resume&t=' . unseal($s['resume_token_enc']));
        $choices = '';
        foreach ($apiNames as $n) {
            $choices .= '<option' . ($s['endpoint'] === $n ? ' selected' : '') . '>' . e($n) . '</option>';
        }
        $mover = '<form method="post">' . $csrf . '<input type="hidden" name="move" value="' . (int) $s['id'] . '"><select name="target" aria-label="API-Zugang">' . $choices . '</select> <button>Umziehen</button></form>';
        $rows .= '<tr><td><a href="admin.php?a=chat&id=' . (int) $s['chat_id'] . '">' . e($s['nickname']) . '</a>' . ($s['locked_at'] ? ' (gesperrt)' : '') . '</td>'
            . '<td>' . (int) $s['msgs'] . '</td><td>' . (int) $s['tokens'] . '</td><td>' . e($s['last_seen_at']) . '</td><td>' . $mover . '</td>'
            . "<td><button type=\"button\" data-open=\"$dialog\">QR</button><dialog id=\"$dialog\"><h2>" . e($s['nickname']) . '</h2><div data-qr="' . e($link) . '"></div><p class="url">' . e($link) . '</p><button type="button" data-close>Schließen</button></dialog></td></tr>';
    }
    $usage = [];
    foreach (q(
        "SELECT m.endpoint, SUM(m.status='done') AS ok, COALESCE(SUM(m.tokens_in),0) AS t_in, COALESCE(SUM(m.tokens_out),0) AS t_out
         FROM messages m JOIN chats c ON c.id=m.chat_id JOIN sessions s ON s.id=c.session_id
         WHERE s.workshop_id=? AND m.endpoint IS NOT NULL GROUP BY m.endpoint", [$id]
    ) as $u) {
        $usage[$u['endpoint']] = $u;
    }
    $state = [];
    foreach (q('SELECT *, paused_until > NOW() AS paused FROM endpoint_state') as $st) {
        $state[$st['name']] = $st;
    }
    $sessionCount = array_count_values(array_filter(array_column($sessions, 'endpoint')));
    $apiRows = '';
    foreach (array_keys(endpoints() + $usage) as $name) {
        $u = $usage[$name] ?? ['ok' => 0, 't_in' => 0, 't_out' => 0];
        $st = $state[$name] ?? null;
        $info = $st && $st['paused'] ? '<span class="error">pausiert bis ' . e($st['paused_until']) . '</span>' : 'bereit';
        if ($st && $st['failures'] > 0) {
            $info .= '<br><small>Letzter Fehler ' . e($st['last_error_at']) . ': ' . e(mb_substr($st['last_error'], 0, 160)) . '</small>';
        }
        $moveAll = '';
        $others = array_diff($apiNames, [(string) $name]);
        if (($sessionCount[$name] ?? 0) > 0 && $others) {
            $choices = implode('', array_map(fn ($n) => '<option>' . e($n) . '</option>', $others));
            $moveAll = '<form method="post">' . $csrf . '<input type="hidden" name="from" value="' . e((string) $name) . '"><select name="target" aria-label="Ziel">' . $choices . '</select> <button>Alle umziehen</button></form>';
        }
        $apiRows .= '<tr><td>' . e((string) $name) . '</td><td>' . (int) ($sessionCount[$name] ?? 0) . '</td><td>' . (int) $u['ok'] . '</td><td>' . (int) $u['t_in'] . '</td><td>' . (int) $u['t_out'] . '</td><td>' . $info . $moveAll . '</td></tr>';
    }
    $join = url('/index.php?r=join&t=' . $w['join_token']);
    layout($w['title'], '<form method="post">' . $csrf . 'Status: ' . $buttons . '</form><p><a href="admin.php?a=edit&id=' . $id . '">Bearbeiten</a></p>'
        . '<form method="post" action="admin.php?a=export&id=' . $id . '">' . $csrf . '<button>Workshop exportieren (ZIP)</button></form>'
        . '<h2>Beitritt für neue Teams</h2><p>Gültig bis ' . e($w['join_expires_at']) . ', nur bei Status „offen“.</p><div data-qr="' . e($join) . '"></div><p class="url">' . e($join) . '</p>'
        . '<h2>API-Zugänge</h2><table><tr><th>Zugang</th><th>Sessions</th><th>Antworten</th><th>Tokens Eingabe</th><th>Tokens Ausgabe</th><th>Zustand</th></tr>' . $apiRows . '</table>'
        . '<h2>Teams</h2><table><tr><th>Team</th><th>Nachrichten</th><th>Tokens</th><th>Zuletzt aktiv</th><th>API-Zugang</th><th>Wiedereinstieg</th></tr>' . $rows . '</table>');
    exit;
}

if ($action === 'artifact') {
    $a = q('SELECT html FROM artifacts WHERE id=?', [$id])->fetch() ?: fail(404, 'Version nicht gefunden.');
    require __DIR__ . '/../src/sandbox.php';
    // Auch für Admins nur isoliert ausliefern.
    serve_sandboxed($a['html']);
    exit;
}

if ($action === 'chat') {
    $c = q('SELECT c.*, s.nickname, s.workshop_id, s.consent_accepted_at, s.consent_text_snapshot FROM chats c JOIN sessions s ON s.id=c.session_id WHERE c.id=?', [$id])->fetch()
        ?: fail(404, 'Chat nicht gefunden.');
    if ($isPost) {
        q('UPDATE chats SET locked_at=IF(locked_at IS NULL, NOW(), NULL) WHERE id=?', [$id]);
        redirect('admin.php?a=chat&id=' . $id);
    }
    $out = '<p><a href="admin.php?a=workshop&id=' . (int) $c['workshop_id'] . '">Zurück zum Workshop</a></p>'
        . '<form method="post">' . $csrf . '<button>' . ($c['locked_at'] ? 'Chat entsperren' : 'Chat sperren') . '</button></form>'
        . '<details><summary>Zugestimmt am ' . e($c['consent_accepted_at']) . '</summary><p>' . nl2br(e($c['consent_text_snapshot'])) . '</p></details><h2>Spielversionen</h2><p>';
    foreach (q('SELECT id, version FROM artifacts WHERE chat_id=? ORDER BY version', [$id]) as $a) {
        $out .= '<a href="admin.php?a=artifact&id=' . (int) $a['id'] . '" target="_blank" rel="noopener">Version ' . (int) $a['version'] . '</a> ';
    }
    $out .= '</p><h2>Verlauf</h2><table>';
    foreach (q('SELECT * FROM messages WHERE chat_id=? ORDER BY id', [$id]) as $m) {
        $out .= '<tr><th>' . ($m['role'] === 'user' ? 'Team' : 'KI') . '</th><td>' . nl2br(e($m['content']))
            . ($m['status'] !== 'done' ? ' <em>(' . e($m['status']) . ')</em>' : '') . ($m['error'] ? '<p class="error">' . e($m['error']) . '</p>' : '') . '</td></tr>';
    }
    layout($c['nickname'], $out . '</table>');
    exit;
}

$rows = '';
foreach (q('SELECT id, title, status FROM workshops ORDER BY id DESC') as $w) {
    $rows .= '<tr><td><a href="admin.php?a=workshop&id=' . (int) $w['id'] . '">' . e($w['title']) . '</a></td><td>' . STATUS[$w['status']] . '</td></tr>';
}
layout('Workshops', '<p><a class="button" href="admin.php?a=edit">Neuer Workshop</a> <a href="admin.php?a=check">Systemtest</a></p><table><tr><th>Titel</th><th>Status</th></tr>' . $rows
    . '</table><h2>Sichern</h2><form method="post" action="admin.php?a=export">' . $csrf . '<button>Alles exportieren (ZIP)</button></form>'
    . '<p></p><form method="post" action="admin.php?a=backup">' . $csrf . '<button>Backup jetzt herunterladen</button></form><p></p>'
    . '<form method="post" action="admin.php?a=logout">' . $csrf . '<button>Abmelden</button></form>');
