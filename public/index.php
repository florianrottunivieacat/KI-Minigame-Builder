<?php
// Seiten und Schnittstellen für die Teams.
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/endpoints.php';
security_headers();

const COOKIE = 'mg_team';

function set_team_cookie(string $value): void
{
    setcookie(COOKIE, $value, [
        'expires' => time() + 60 * 60 * 24 * 30, 'path' => '/', 'httponly' => true,
        'samesite' => 'Lax', 'secure' => str_starts_with(config('base_url'), 'https://'),
    ]);
}

/** Session und Chat werden immer aus dem Cookie abgeleitet, nie aus Parametern. */
function team(): ?array
{
    $t = $_COOKIE[COOKIE] ?? '';
    if (!is_string($t) || $t === '') {
        return null;
    }
    $row = q(
        'SELECT s.id AS session_id, s.nickname, c.id AS chat_id, c.locked_at, w.title, w.task_text, w.status, w.max_messages
         FROM sessions s JOIN workshops w ON w.id=s.workshop_id JOIN chats c ON c.session_id=s.id
         WHERE s.resume_hash=? ORDER BY c.id DESC LIMIT 1',
        [hash('sha256', $t)]
    )->fetch();
    return $row ? $row + ['token' => $t] : null;
}

function require_post_csrf(array $team): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_for($team['token']), (string) ($_SERVER['HTTP_X_CSRF'] ?? ''))) {
        json_out(['error' => 'Bitte ladet die Seite neu.'], 403);
    }
}

$route = is_string($_GET['r'] ?? null) ? $_GET['r'] : '';

if ($route === 'join') {
    $joinToken = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
    $w = q('SELECT *, join_expires_at > NOW() AS valid FROM workshops WHERE join_token=?', [$joinToken])->fetch();
    if (!$w || !$w['valid'] || $w['status'] !== 'open') {
        fail(403, 'Dieser Beitrittscode ist derzeit nicht gültig. Fragt eure Workshop-Leitung.');
    }
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $nick = post('nickname', 60);
        if ($nick === '' || post('consent') !== '1' || post('version') !== hash('sha256', $w['consent_text'])) {
            $error = 'Bitte gebt einen Teamnamen ein und bestätigt die Checkbox.';
        } else {
            db()->beginTransaction();
            q('SELECT id FROM workshops WHERE id=? FOR UPDATE', [$w['id']]);
            $count = (int) q('SELECT COUNT(*) FROM sessions WHERE workshop_id=?', [$w['id']])->fetchColumn();
            if ($count >= (int) $w['max_sessions']) {
                db()->rollBack();
                fail(403, 'Die maximale Anzahl an Teams ist erreicht.');
            }
            $resume = token();
            q('INSERT INTO sessions (workshop_id, nickname, endpoint, resume_hash, resume_token_enc, consent_accepted_at, consent_text_snapshot)
               VALUES (?,?,?,?,?,NOW(),?)', [$w['id'], $nick, assign_endpoint((int) $w['id']), hash('sha256', $resume), seal($resume), $w['consent_text']]);
            q('INSERT INTO chats (session_id) VALUES (?)', [db()->lastInsertId()]);
            db()->commit();
            set_team_cookie($resume);
            redirect('index.php');
        }
    }
    page($w['title'], '<main class="card"><h1>' . e($w['title']) . '</h1>'
        . ($error ? '<p class="error">' . e($error) . '</p>' : '')
        . '<form method="post"><label>Teamname (keine echten Namen)<input name="nickname" maxlength="60" required></label>'
        . '<div class="consent">' . nl2br(e($w['consent_text'])) . '</div>'
        . '<input type="hidden" name="version" value="' . hash('sha256', $w['consent_text']) . '">'
        . '<label class="check"><input type="checkbox" name="consent" value="1" required> Wir haben den Text gelesen und stimmen zu.</label>'
        . '<button>Los geht’s</button></form></main>');
    exit;
}

if ($route === 'resume') {
    $t = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
    if (!q('SELECT 1 FROM sessions WHERE resume_hash=?', [hash('sha256', $t)])->fetch()) {
        fail(404, 'Dieser Wiedereinstiegscode ist ungültig.');
    }
    set_team_cookie($t);
    redirect('index.php');
}

$team = team();
if (!$team) {
    if ($route !== '') {
        json_out(['error' => 'Keine Session. Bitte scannt euren QR-Code.'], 401);
    }
    fail(401, 'Bitte scannt den QR-Code eurer Workshop-Leitung.');
}

if ($route === 'state') {
    q('UPDATE sessions SET last_seen_at=NOW() WHERE id=?', [$team['session_id']]);
    $messages = q('SELECT id, role, content, status FROM messages WHERE chat_id=? ORDER BY id', [$team['chat_id']])->fetchAll();
    $versions = q('SELECT id, version FROM artifacts WHERE chat_id=? ORDER BY version', [$team['chat_id']])->fetchAll();
    $usage = q("SELECT COALESCE(SUM(role='user'),0) AS used, COALESCE(SUM(tokens_in),0) AS tin, COALESCE(SUM(tokens_out),0) AS tout FROM messages WHERE chat_id=?", [$team['chat_id']])->fetch();
    json_out([
        'usage' => ['used' => (int) $usage['used'], 'max' => (int) $team['max_messages'], 'tokens_in' => (int) $usage['tin'], 'tokens_out' => (int) $usage['tout']],
        'messages' => $messages, 'versions' => $versions,
        'status' => $team['locked_at'] ? 'locked' : $team['status'],
    ]);
}

if ($route === 'work') {
    require_post_csrf($team);
    require __DIR__ . '/../src/queue.php';
    work_in_background();
    exit;
}

if ($route === 'send') {
    require_post_csrf($team);
    $text = post('text', 2000);
    if ($text === '') {
        json_out(['error' => 'Bitte schreibt eine Nachricht.'], 422);
    }
    if ($team['status'] !== 'open' || $team['locked_at']) {
        json_out(['error' => 'Der Chat ist gerade pausiert.'], 409);
    }
    db()->beginTransaction();
    q('SELECT id FROM chats WHERE id=? FOR UPDATE', [$team['chat_id']]);
    if (q("SELECT 1 FROM messages WHERE chat_id=? AND status IN ('pending','running') LIMIT 1", [$team['chat_id']])->fetch()) {
        db()->rollBack();
        json_out(['error' => 'Wartet bitte auf die laufende Antwort.'], 409);
    }
    $used = (int) q("SELECT COUNT(*) FROM messages WHERE chat_id=? AND role='user'", [$team['chat_id']])->fetchColumn();
    if ($used >= (int) $team['max_messages']) {
        db()->rollBack();
        json_out(['error' => 'Euer Nachrichtenlimit ist erreicht.'], 429);
    }
    q("INSERT INTO messages (chat_id, role, content) VALUES (?, 'user', ?)", [$team['chat_id'], $text]);
    q("INSERT INTO messages (chat_id, role, content, status) VALUES (?, 'assistant', '', 'pending')", [$team['chat_id']]);
    db()->commit();
    json_out(['ok' => true]);
}

if ($route === 'artifact') {
    $a = q('SELECT html, version FROM artifacts WHERE id=? AND chat_id=?', [(int) ($_GET['id'] ?? 0), $team['chat_id']])->fetch();
    if (!$a) {
        fail(404, 'Version nicht gefunden.');
    }
    if (isset($_GET['download'])) {
        header('Content-Type: text/html; charset=utf-8');
        header('Content-Disposition: attachment; filename="spiel-v' . (int) $a['version'] . '.html"');
        echo $a['html'];
        exit;
    }
    require __DIR__ . '/../src/sandbox.php';
    serve_sandboxed($a['html']);
    exit;
}

if ($route !== '') {
    fail(404, 'Seite nicht gefunden.');
}

$resumeUrl = url('/index.php?r=resume&t=' . $team['token']);
page($team['title'], '<div id="app" data-csrf="' . csrf_for($team['token']) . '">'
    . '<header><strong>' . e($team['title']) . '</strong><span>' . e($team['nickname']) . '</span>'
    . '<button type="button" data-open="resume">Wiedereinstieg</button></header>'
    . '<nav class="tabs"><button type="button" data-tab="chat" class="active">Chat</button><button type="button" data-tab="game">Spiel</button></nav>'
    . '<div class="split" data-view="chat"><section class="chat"><div class="task">' . nl2br(e($team['task_text'])) . '</div>'
    . '<div id="log" aria-live="polite"></div><div id="usage" class="usage" hidden><div class="bar"><span id="bar"></span></div><small id="usage-text"></small></div><p id="notice" class="error"></p>'
    . '<form id="form"><textarea id="text" rows="3" maxlength="2000" placeholder="Beschreibt eure Spielidee …"></textarea><button id="send">Senden</button></form></section>'
    . '<section class="game"><div class="toolbar"><select id="version" aria-label="Version"></select>'
    . '<button type="button" id="restart">Neustart</button><button type="button" id="full">Vollbild</button>'
    . '<a id="download" class="button">Download</a><button type="button" id="broken" hidden>Fehler an KI schicken</button></div>'
    . '<p id="empty">Hier erscheint euer Spiel.</p><iframe id="frame" title="Euer Spiel" sandbox="allow-scripts" hidden></iframe></section></div>'
    . '<dialog id="resume"><h2>Wieder einsteigen</h2><p>Scannt den Code, um genau diesen Chat auf einem Gerät zu öffnen. Zeigt ihn nur eurem Team.</p>'
    . '<div data-qr="' . e($resumeUrl) . '"></div><p class="url">' . e($resumeUrl) . '</p><button type="button" data-close>Schließen</button></dialog></div>', true);
