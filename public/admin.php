<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/endpoints.php';
require __DIR__ . '/../src/tai.php';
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


function layout(string $title, string $body, string $crumbs = ''): void
{
    global $action, $csrf;
    $items = ['' => 'Workshops', 'stats' => 'Statistik', 'check' => 'Systemtest', 'settings' => 'Einstellungen', 'safe' => 'Sichern'];
    $section = in_array($action, ['workshop', 'edit', 'chat'], true) ? '' : $action;
    $nav = '';
    foreach ($items as $key => $label) {
        $nav .= '<a href="admin.php' . ($key === '' ? '' : '?a=' . $key) . '"' . ($section === $key ? ' class="on" aria-current="page"' : '') . '>' . $label . '</a>';
    }
    page($title, '<nav class="admin-nav"><strong>' . e(app_name()) . ' · Admin</strong>' . $nav
        . '<form method="post" action="admin.php?a=logout">' . $csrf . '<button class="link">Abmelden</button></form></nav>'
        . '<main class="card wide">' . ($crumbs !== '' ? '<p class="crumbs">' . $crumbs . '</p>' : '') . '<h1>' . e($title) . '</h1>' . $body . '</main>', true);
}

/** Reiter innerhalb eines Workshops. */
function workshop_tabs(int $id, string $active): string
{
    $tabs = ['overview' => ['Übersicht', 'admin.php?a=workshop&id=%d'], 'edit' => ['Einstellungen', 'admin.php?a=edit&id=%d'],
        'ai' => ['KI und Zugänge', 'admin.php?a=workshop&tab=ai&id=%d'], 'stats' => ['Statistik', 'admin.php?a=stats&id=%d']];
    $out = '<div class="tabbar">';
    foreach ($tabs as $key => [$label, $href]) {
        $out .= '<a href="' . sprintf($href, $id) . '"' . ($key === $active ? ' class="on" aria-current="page"' : '') . '>' . $label . '</a>';
    }
    return $out . '</div>';
}

/** Balken für das Anfragenbudget, dazu die Tokens nur zur Anzeige. */
function usage_bar(int $used, int $max, int $in, int $out): string
{
    $pct = $max > 0 ? min(100, (int) round($used / $max * 100)) : 0;
    $cls = $used >= $max ? ' full' : ($max - $used <= max(2, $max * 0.2) ? ' low' : '');
    $f = fn (int $n) => number_format($n, 0, ',', '.');
    return '<div class="usage' . $cls . '"><div class="bar"><span data-w="' . $pct . '"></span></div><small>Anfragen: ' . $used . ' von ' . $max . ' · Verbrauch: '
        . $f($in + $out) . ' Tokens (Eingabe ' . $f($in) . ', Ausgabe ' . $f($out) . ')</small></div>';
}

if ($action === 'logout' && $isPost) {
    session_destroy();
    redirect('admin.php');
}

if ($action === 'stats') {
    require __DIR__ . '/../src/stats.php';
    $title = $id ? (q('SELECT title FROM workshops WHERE id=?', [$id])->fetchColumn() ?: fail(404, 'Workshop nicht gefunden.')) : '';
    layout($id ? (string) $title : 'Statistik', ($id ? workshop_tabs($id, 'stats') : '') . stats_page($id ?: null), $id ? '<a href="admin.php">Workshops</a> › Statistik' : '');
    exit;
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
        'consent_text' => '', 'model' => 'gpt-4o', 'status' => 'paused', 'max_sessions' => 20, 'max_messages' => 40, 'edit_mode' => 'both', 'endpoints' => null,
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
        $w['edit_mode'] = in_array(post('edit_mode'), ['both', 'chat', 'editor'], true) ? post('edit_mode') : 'both';
        $hours = (int) post('join_hours');
        $picked = array_values(array_intersect(array_map('strval', array_keys(endpoints())), array_map('strval', (array) ($_POST['endpoints'] ?? []))));
        $w['endpoints'] = $picked === allowed_endpoints(null) ? null : implode(',', $picked); // NULL = Standard (alle Uni-Zugänge)
        if ($w['title'] === '' || $w['model'] === '' || $w['consent_text'] === '') {
            $error = '<p class="error">Titel, Modell und Zustimmungstext sind Pflicht.</p>';
        } elseif (!$picked) {
            $error = '<p class="error">Bitte mindestens einen API-Zugang erlauben.</p>';
        } elseif (mb_strlen($w['system_prompt']) > prompt_budget($picked)) {
            $error = '<p class="error">Die Instruktion ist ' . mb_strlen($w['system_prompt']) . ' Zeichen lang, erlaubt sind ' . prompt_budget($picked)
                . (prompt_budget($picked) < OPEN_MAX_PROMPT ? ' (Rest der 2000 Zeichen der Uni-Tailored-AI belegt die feste Basisinstruktion; mit nur OpenAI/Azure-Zugängen sind ' . OPEN_MAX_PROMPT . ' möglich).' : '.') . '</p>';
        } else {
            $values = [$w['title'], $w['system_prompt'], $w['task_text'], $w['consent_text'], $w['model'], $w['status'], $w['max_sessions'], $w['max_messages'], $w['edit_mode'], $w['endpoints']];
            if ($id) {
                q('UPDATE workshops SET title=?, system_prompt=?, task_text=?, consent_text=?, model=?, status=?, max_sessions=?, max_messages=?, edit_mode=?, endpoints=? WHERE id=?', [...$values, $id]);
            } else {
                q('INSERT INTO workshops (title, system_prompt, task_text, consent_text, model, status, max_sessions, max_messages, edit_mode, endpoints, join_token, join_expires_at)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())', [...$values, token()]);
                $id = (int) db()->lastInsertId();
                $hours = $hours ?: 8;
            }
            if ($hours > 0) {
                q('UPDATE workshops SET join_expires_at=NOW() + INTERVAL ? HOUR WHERE id=?', [min($hours, 720), $id]);
            }
            if (tai_enabled()) {
                tai_sync_workshop(q('SELECT id, title, system_prompt FROM workshops WHERE id=?', [$id])->fetch());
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
    $selected = $isPost ? ($picked ?? []) : allowed_endpoints($w['endpoints'] ?? null);
    $boxes = '';
    $external = false;
    foreach (endpoints() as $n => $ep) {
        $n = (string) $n;
        $external = $external || endpoint_type($ep) !== 'uai';
        $boxes .= '<label class="check"><input type="checkbox" name="endpoints[]" value="' . e($n) . '"' . (in_array($n, $selected, true) ? ' checked' : '') . '> '
            . e($n) . ' <small>(' . e(endpoint_label($ep)) . ')</small></label>';
    }
    $access = '<fieldset><legend>Erlaubte API-Zugänge</legend>' . $boxes
        . '<p><small>Die Teams werden nach Gewicht auf die angehakten Zugänge verteilt. Standard sind die Uni-Zugänge. '
        . ($external ? 'OpenAI und Azure OpenAI sind andere Anbieter als die Uni: Datenschutz klären und den Zustimmungstext entsprechend anpassen. ' : '')
        . 'Mit Uni-Zugängen gilt für die Instruktion die Grenze der Tailored AI (' . prompt_budget(allowed_endpoints(null)) . ' Zeichen), mit nur OpenAI/Azure sind ' . OPEN_MAX_PROMPT . ' möglich.</small></p></fieldset>';
    layout($id ? $w['title'] : 'Neuer Workshop', ($id ? workshop_tabs($id, 'edit') : '') . $error . '<form method="post">' . $csrf
        . $input('Titel', 'title') . $area('Arbeitsauftrag (sehen die Teams)', 'task_text', 3)
        . $area('Instruktionen für die KI (max. ' . prompt_budget($selected) . ' Zeichen bei den gewählten Zugängen, davor steht die feste Basisinstruktion)', 'system_prompt', 6) . $area('Zustimmungstext (Pflicht-Checkbox). Die Teams geben ihre Vornamen ein, bitte im Text erwähnen.', 'consent_text', 8)
        . $input('Modell (Name wie bei der Uni-API; bei OpenAI/Azure per model_map in config.php zugeordnet)', 'model') . $access . "<label>Status<select name=\"status\">$options</select></label>"
        . '<label>Arbeitsweise der Teams<select name="edit_mode">' . implode('', array_map(fn ($k, $l) => '<option value="' . $k . '"' . (($w['edit_mode'] ?? 'both') === $k ? ' selected' : '') . '>' . $l . '</option>',
            ['both', 'chat', 'editor'], ['Chat und HTML-Editor', 'Nur Chat mit der KI', 'Nur HTML-Editor (ohne KI)'])) . '</select></label>'
        . $input('Maximale Teams', 'max_sessions', 'number') . $input('Anfragen je Team (Budget; Tokens werden nur angezeigt)', 'max_messages', 'number')
        . '<label>Beitritts-QR gültig für weitere Stunden (leer = unverändert, neu: 8)<input type="number" name="join_hours" min="1" max="720"></label>'
        . '<button>Speichern</button></form>'
        . '<details><summary>Feste Basisinstruktion (' . mb_strlen(BASE_PROMPT) . ' Zeichen)</summary><p>' . nl2br(e(BASE_PROMPT)) . '</p></details>');
    exit;
}

if ($action === 'workshop') {
    $w = q('SELECT * FROM workshops WHERE id=?', [$id])->fetch() ?: fail(404, 'Workshop nicht gefunden.');
    $apiNames = array_map('strval', array_keys(endpoints()));
    $allowed = workshop_endpoints($id);
    if ($isPost && in_array(post('target'), $allowed, true)) {
        $ids = post('move') !== '' ? [(int) post('move')]
            : q('SELECT id FROM sessions WHERE workshop_id=? AND endpoint=?', [$id, post('from')])->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $sessionId) {
            move_session((int) $sessionId, $id, post('target'));
        }
        redirect('admin.php?a=workshop&id=' . $id);
    }
    if ($isPost && post('tai') === 'sync') {
        tai_sync_workshop($w, true);
        redirect('admin.php?a=workshop&id=' . $id);
    }
    if ($isPost && post('tai') === 'delete') {
        [$n, $errors] = tai_delete_workshop($id);
        $_SESSION['flash'] = "$n Tailored AI gelöscht." . ($errors ? ' Fehler: ' . implode('; ', $errors) : '');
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
           (SELECT COALESCE(SUM(tokens_in),0) FROM messages m WHERE m.chat_id=c.id) AS tin,
           (SELECT COALESCE(SUM(tokens_out),0) FROM messages m WHERE m.chat_id=c.id) AS tout
         FROM sessions s JOIN chats c ON c.session_id=s.id WHERE s.workshop_id=? ORDER BY s.id", [$id]
    )->fetchAll();
    foreach ($sessions as $s) {
        $dialog = 'qr' . (int) $s['chat_id'];
        $link = url('/index.php?r=resume&t=' . unseal($s['resume_token_enc']));
        $choices = '';
        foreach ($allowed as $n) {
            $choices .= '<option' . ($s['endpoint'] === $n ? ' selected' : '') . '>' . e($n) . '</option>';
        }
        $mover = '<form method="post">' . $csrf . '<input type="hidden" name="move" value="' . (int) $s['id'] . '"><select name="target" aria-label="API-Zugang">' . $choices . '</select> <button>Umziehen</button></form>';
        $rows .= '<tr><td><a href="admin.php?a=chat&id=' . (int) $s['chat_id'] . '">' . e($s['nickname']) . '</a>' . ($s['locked_at'] ? ' (gesperrt)' : '') . '</td>'
            . '<td>' . usage_bar((int) $s['msgs'], (int) $w['max_messages'], (int) $s['tin'], (int) $s['tout']) . '</td><td>' . e($s['last_seen_at']) . '</td><td>' . $mover . '</td>'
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
        $others = array_diff($allowed, [(string) $name]);
        if (($sessionCount[$name] ?? 0) > 0 && $others) {
            $choices = implode('', array_map(fn ($n) => '<option>' . e($n) . '</option>', $others));
            $moveAll = '<form method="post">' . $csrf . '<input type="hidden" name="from" value="' . e((string) $name) . '"><select name="target" aria-label="Ziel">' . $choices . '</select> <button>Alle umziehen</button></form>';
        }
        $cfg = endpoints()[$name] ?? null;
        $label = ($cfg ? '<br><small>' . e(endpoint_label($cfg)) . (in_array((string) $name, $allowed, true) ? '' : ', für diesen Workshop nicht freigegeben') . '</small>' : '');
        $apiRows .= '<tr><td>' . e((string) $name) . $label . '</td><td>' . (int) ($sessionCount[$name] ?? 0) . '</td><td>' . (int) $u['ok'] . '</td><td>' . (int) $u['t_in'] . '</td><td>' . (int) $u['t_out'] . '</td><td>' . $info . $moveAll . '</td></tr>';
    }
    $taiRows = '';
    $taiInfo = array_column(q('SELECT * FROM workshop_ai WHERE workshop_id=?', [$id])->fetchAll(), null, 'endpoint');
    $currentHash = hash('sha256', full_prompt((string) $w['system_prompt']) . "\n" . tai_name($w));
    foreach (array_filter($apiNames, fn ($n) => endpoint_type(endpoints()[$n]) === 'uai') as $n) {
        $t = $taiInfo[$n] ?? null;
        $state = !$t ? 'noch nicht angelegt' : ($t['last_error'] !== null ? '<span class="error">Fehler: ' . e(mb_substr($t['last_error'], 0, 200)) . '</span>'
            : ($t['prompt_hash'] === $currentHash ? '✅ synchron' : 'veraltet (wird beim nächsten Einsatz abgeglichen)'));
        $taiRows .= '<tr><td>' . e($n) . '</td><td>' . e((string) ($t['tai_id'] ?? '–')) . '</td><td>' . $state . '</td><td>' . e((string) ($t['synced_at'] ?? '')) . '</td></tr>';
    }
    $flash = isset($_SESSION['flash']) ? '<p>' . e((string) $_SESSION['flash']) . '</p>' : '';
    unset($_SESSION['flash']);
    $taiSection = '<h2>Tailored AI</h2>' . $flash . (tai_enabled()
        ? '<p>Nur für Uni-API-Zugänge. OpenAI- und Azure-Zugänge bekommen Basisinstruktion und Instruktion als Systemnachricht.</p><p>Je Uni-Zugang eine eigene Tailored AI mit Basisinstruktion und eurer Instruktion (' . mb_strlen(full_prompt((string) $w['system_prompt'])) . ' von ' . TAI_MAX_PROMPT . ' Zeichen). Ohne Tailored AI nutzt die Plattform automatisch den Rückfall (Regeln in der ersten Nachricht).</p>'
          . '<table><tr><th>Zugang</th><th>ID</th><th>Zustand</th><th>Zuletzt</th></tr>' . $taiRows . '</table>'
          . '<form method="post">' . $csrf . '<button name="tai" value="sync">Jetzt abgleichen</button> <button name="tai" value="delete">Tailored AIs löschen</button></form>'
        : '<p>Ausgeschaltet (<code>use_tailored_ai</code> in config.php).</p>');
    $join = url('/index.php?r=join&t=' . $w['join_token']);
    $tab = ($_GET['tab'] ?? '') === 'ai' ? 'ai' : 'overview';
    $head = '<p class="status status-' . e($w['status']) . '">' . STATUS[$w['status']] . '</p>' . workshop_tabs($id, $tab);
    if ($tab === 'ai') {
        layout($w['title'], $head . $taiSection
            . '<h2>API-Zugänge</h2><table><tr><th>Zugang</th><th>Sessions</th><th>Antworten</th><th>Tokens Eingabe</th><th>Tokens Ausgabe</th><th>Zustand</th></tr>' . $apiRows . '</table>',
            '<a href="admin.php">Workshops</a> › KI und Zugänge');
        exit;
    }
    layout($w['title'], $head . '<form method="post" class="inline">' . $csrf . 'Status: ' . $buttons . '</form>'
        . '<h2>Beitritt für neue Teams</h2><p>Gültig bis ' . e($w['join_expires_at']) . ', nur bei Status „offen“.</p><div data-qr="' . e($join) . '"></div><p class="url">' . e($join) . '</p>'
        . '<h2>Teams</h2><table><tr><th>Team</th><th>Anfragen und Verbrauch</th><th>Zuletzt aktiv</th><th>API-Zugang</th><th>Wiedereinstieg</th></tr>' . $rows . '</table>'
        . '<form method="post" action="admin.php?a=export&id=' . $id . '">' . $csrf . '<button>Workshop exportieren (ZIP)</button></form>',
        '<a href="admin.php">Workshops</a> › Übersicht');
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
    $wTitle = (string) q('SELECT title FROM workshops WHERE id=?', [$c['workshop_id']])->fetchColumn();
    $crumbs = '<a href="admin.php">Workshops</a> › <a href="admin.php?a=workshop&id=' . (int) $c['workshop_id'] . '">' . e($wTitle) . '</a> › ' . e($c['nickname']);
    $out = '<form method="post">' . $csrf . '<button>' . ($c['locked_at'] ? 'Chat entsperren' : 'Chat sperren') . '</button></form>'
        . '<details><summary>Zugestimmt am ' . e($c['consent_accepted_at']) . '</summary><p>' . nl2br(e($c['consent_text_snapshot'])) . '</p></details><h2>Spielversionen</h2><p>';
    foreach (q('SELECT id, version, source FROM artifacts WHERE chat_id=? ORDER BY version', [$id]) as $a) {
        $out .= '<a href="admin.php?a=artifact&id=' . (int) $a['id'] . '" target="_blank" rel="noopener">Version ' . (int) $a['version'] . ($a['source'] === 'manual' ? ' (von Hand)' : '') . '</a> ';
    }
    $msgs = q('SELECT * FROM messages WHERE chat_id=? ORDER BY id', [$id])->fetchAll();
    $maxMsg = (int) q('SELECT max_messages FROM workshops WHERE id=?', [$c['workshop_id']])->fetchColumn();
    $out .= '</p><h2>Verlauf</h2>' . usage_bar(count(array_filter($msgs, fn ($m) => $m['role'] === 'user')), $maxMsg, (int) array_sum(array_column($msgs, 'tokens_in')), (int) array_sum(array_column($msgs, 'tokens_out'))) . '<table>';
    foreach ($msgs as $m) {
        $tok = $m['role'] === 'assistant' && $m['status'] === 'done' ? '<br><small>' . number_format((int) $m['tokens_in'], 0, ',', '.') . ' Tokens Eingabe · ' . number_format((int) $m['tokens_out'], 0, ',', '.') . ' Ausgabe · ' . e((string) $m['endpoint']) . '</small>' : '';
        $out .= '<tr><th>' . ($m['role'] === 'user' ? 'Team' : 'KI') . '</th><td>' . nl2br(e($m['content']))
            . ($m['status'] !== 'done' ? ' <em>(' . e($m['status']) . ')</em>' : '') . ($m['error'] ? '<p class="error">' . e($m['error']) . '</p>' : '') . $tok . '</td></tr>';
    }
    layout($c['nickname'], $out . '</table>', $crumbs);
    exit;
}

if ($action === 'settings') {
    $error = '';
    $v = settings();
    if ($isPost && post('reset') === '1') {
        settings_save(SETTING_DEFAULTS);
        $_SESSION['flash'] = 'Auf die Standardwerte zurückgesetzt.';
        redirect('admin.php?a=settings');
    }
    if ($isPost) {
        $v = ['app_name' => post('app_name', 60), 'org_name' => post('org_name', 100)];
        foreach (['color_primary', 'color_nav', 'color_bg', 'color_text'] as $k) {
            $v[$k] = strtolower(post($k, 7));
        }
        $v['source_url'] = post('source_url', 200);
        if ($v['app_name'] === '') {
            $error = 'Der Name darf nicht leer sein.';
        } elseif ($v['source_url'] !== '' && !preg_match('#^https?://[^\s<>"\']+$#i', $v['source_url'])) {
            $error = 'Die Quellcode-Adresse muss mit http:// oder https:// beginnen.';
        } elseif (array_filter(array_intersect_key($v, array_flip(['color_primary', 'color_nav', 'color_bg', 'color_text'])), fn ($c) => !is_color($c))) {
            $error = 'Farben bitte als Hexwert angeben, z. B. #0063a6.';
        } elseif (contrast($v['color_primary'], '#ffffff') < 3) {
            $error = 'Die Hauptfarbe ist zu hell: Sie wird auch als Schriftfarbe auf Weiß verwendet (Kontrast mindestens 3:1, jetzt ' . number_format(contrast($v['color_primary'], '#ffffff'), 1) . ':1).';
        } elseif (contrast($v['color_text'], $v['color_bg']) < 4.5) {
            $error = 'Schriftfarbe und Hintergrund haben zu wenig Kontrast (mindestens 4,5:1, jetzt ' . number_format(contrast($v['color_text'], $v['color_bg']), 1) . ':1).';
        } else {
            settings_save($v);
            $_SESSION['flash'] = 'Gespeichert.';
            redirect('admin.php?a=settings');
        }
        $error = '<p class="error">' . e($error) . '</p>';
    }
    $flash = isset($_SESSION['flash']) ? '<p>' . e((string) $_SESSION['flash']) . '</p>' : '';
    unset($_SESSION['flash']);
    $color = fn (string $label, string $k) => '<label>' . $label . '<input type="color" name="' . $k . '" value="' . e($v[$k]) . '"></label>';
    layout('Einstellungen', $flash . $error . '<form method="post">' . $csrf
        . '<label>Name der Anwendung<input name="app_name" maxlength="60" value="' . e($v['app_name']) . '" required></label>'
        . '<label>Organisation (erscheint unten und im Kopf des Chats, leer lassen für keine)<input name="org_name" maxlength="100" value="' . e($v['org_name']) . '"></label>'
        . '<label>Adresse des Quellcodes dieser Installation (Pflicht der AGPL, wenn ihr den Code verändert habt; sonst leer lassen)<input name="source_url" maxlength="200" value="' . e($v['source_url']) . '" placeholder="https://"></label>'
        . '<h2>Farben</h2><div class="colors">' . $color('Hauptfarbe (Knöpfe, Reiter, Nachrichten)', 'color_primary') . $color('Leiste im Admin', 'color_nav')
        . $color('Hintergrund', 'color_bg') . $color('Schrift', 'color_text') . '</div>'
        . '<p><button>Speichern</button></p></form>'
        . '<form method="post">' . $csrf . '<button name="reset" value="1">Auf Standard zurücksetzen</button></form>'
        . '<p><small>Die Schriftfarbe auf Knöpfen und in der Leiste wird automatisch Weiß oder Dunkel, je nachdem, was auf eurer Farbe besser lesbar ist. '
        . 'Alle Teams sehen Änderungen beim nächsten Laden der Seite.</small></p>');
    exit;
}

if ($action === 'safe') {
    layout('Sichern', '<p>Export und Backup enthalten alle Workshops, Chats und Spiele.</p>'
        . '<form method="post" action="admin.php?a=export">' . $csrf . '<button>Alles exportieren (ZIP)</button></form><p></p>'
        . '<form method="post" action="admin.php?a=backup">' . $csrf . '<button>Backup jetzt herunterladen</button></form>');
    exit;
}

$rows = '';
foreach (q('SELECT w.id, w.title, w.status, (SELECT COUNT(*) FROM sessions s WHERE s.workshop_id=w.id) AS teams FROM workshops w ORDER BY w.id DESC') as $w) {
    $rows .= '<tr><td><a href="admin.php?a=workshop&id=' . (int) $w['id'] . '">' . e($w['title']) . '</a></td><td><span class="status status-' . e($w['status']) . '">' . STATUS[$w['status']] . '</span></td><td>' . (int) $w['teams'] . '</td></tr>';
}
layout('Workshops', '<p><a class="button" href="admin.php?a=edit">Neuer Workshop</a></p><table><tr><th>Titel</th><th>Status</th><th>Teams</th></tr>' . $rows . '</table>');
