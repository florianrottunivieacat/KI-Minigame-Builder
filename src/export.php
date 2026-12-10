<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
declare(strict_types=1);

function slug(string $s): string
{
    $s = strtr(mb_strtolower($s), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    return trim(substr((string) preg_replace('/[^a-z0-9]+/', '-', $s), 0, 40), '-') ?: 'ohne-name';
}

/** Exportierte Spiele dürfen auch beim Öffnen aus dem ZIP nichts nachladen oder senden. */
function offline_html(string $html): string
{
    $meta = '<meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; script-src \'unsafe-inline\'; style-src \'unsafe-inline\'; img-src data: blob:; media-src data: blob:; font-src data:; form-action \'none\'">';
    $out = preg_replace('/<head\b[^>]*>/i', '$0' . $meta, $html, 1, $count);
    return $count ? $out : $meta . $html;
}

function export_page(string $title, string $body): string
{
    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>' . e($title) . '</title>'
        . '<style>body{font:16px/1.5 system-ui,sans-serif;max-width:860px;margin:2rem auto;padding:0 1rem}'
        . '.m{white-space:pre-wrap;border:1px solid #d5dbe1;border-radius:10px;padding:.6rem .8rem;margin:.5rem 0}.user{background:#e6f0f8}</style>'
        . '</head><body><h1>' . e($title) . '</h1>' . $body . '</body></html>';
}

/** Erzeugt ein ZIP für einen Workshop oder (null) für alle. Gibt den Pfad der temporären Datei zurück. */
function build_export(?int $workshopId): string
{
    $path = tempnam(sys_get_temp_dir(), 'mgx');
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('ZIP kann nicht erstellt werden');
    }

    db()->beginTransaction(); // einheitlicher Datenstand, auch während Teams arbeiten
    $workshops = $workshopId === null
        ? q('SELECT * FROM workshops ORDER BY id')->fetchAll()
        : q('SELECT * FROM workshops WHERE id=?', [$workshopId])->fetchAll();
    $index = '<p>Erstellt am ' . date('d.m.Y H:i') . '</p>';

    foreach ($workshops as $w) {
        $wDir = 'workshop-' . $w['id'] . '-' . slug($w['title']);
        unset($w['join_token']); // Zugangscodes gehören nicht in den Export
        $zip->addFromString("$wDir/workshop.json", pretty($w));
        $index .= '<h2>' . e($w['title']) . '</h2><ul>';
        $chats = q(
            'SELECT c.id, c.title, c.locked_at, s.nickname, s.endpoint, s.consent_accepted_at, s.consent_text_snapshot, s.created_at
             FROM chats c JOIN sessions s ON s.id=c.session_id WHERE s.workshop_id=? ORDER BY s.id, c.id', [$w['id']]
        )->fetchAll();

        foreach ($chats as $c) {
            $dir = "$wDir/chat-{$c['id']}-" . slug($c['nickname']);
            $messages = q('SELECT id, role, content, status, error, finish_reason, endpoint, tokens_in, tokens_out, created_at FROM messages WHERE chat_id=? ORDER BY id', [$c['id']])->fetchAll();
            $artifacts = q('SELECT message_id, source, version, html, created_at FROM artifacts WHERE chat_id=? ORDER BY version', [$c['id']])->fetchAll();
            $byMessage = array_column(array_filter($artifacts, fn ($a) => $a['message_id'] !== null), 'version', 'message_id');

            $md = "# {$c['nickname']} – {$w['title']}\n\nZugestimmt am {$c['consent_accepted_at']}:\n\n> "
                . str_replace("\n", "\n> ", $c['consent_text_snapshot']) . "\n";
            $body = '<p><a href="../../index.html">Übersicht</a></p><p>Zugestimmt am ' . e($c['consent_accepted_at']) . '</p><blockquote class="m">' . e($c['consent_text_snapshot']) . '</blockquote>';
            foreach ($messages as $m) {
                $who = $m['role'] === 'user' ? 'Team' : 'KI';
                $state = $m['status'] === 'done' ? '' : " [{$m['status']}]";
                $v = $byMessage[$m['id']] ?? null;
                $md .= "\n## $who ({$m['created_at']})$state\n\n{$m['content']}\n" . ($v ? "\n[Spiel Version $v](spiel-v$v.html)\n" : '');
                $body .= '<div class="m ' . e($m['role']) . '"><strong>' . $who . '</strong> · ' . e($m['created_at'] . $state) . "\n" . e($m['content'])
                    . ($v ? "\n<a href=\"spiel-v$v.html\">Spiel Version $v</a>" : '') . '</div>';
            }
            foreach ($artifacts as $a) { // von Hand im Editor gespeicherte Versionen stehen nicht an einer KI-Antwort
                if ($a['source'] === 'manual') {
                    $md .= "\n## Im Editor gespeichert ({$a['created_at']})\n\n[Spiel Version {$a['version']}](spiel-v{$a['version']}.html)\n";
                    $body .= '<div class="m"><strong>Editor</strong> · ' . e($a['created_at']) . "\n<a href=\"spiel-v{$a['version']}.html\">Spiel Version {$a['version']} (von Hand)</a></div>";
                }
            }
            $zip->addFromString("$dir/chat.md", $md);
            $zip->addFromString("$dir/chat.html", export_page($c['nickname'], $body));
            foreach ($artifacts as &$a) {
                $zip->addFromString("$dir/spiel-v{$a['version']}.html", offline_html($a['html']));
                unset($a['html']);
            }
            unset($a);
            $zip->addFromString("$dir/chat.json", pretty($c + ['messages' => $messages, 'artifacts' => $artifacts]));

            $latest = $artifacts ? end($artifacts)['version'] : null;
            $index .= '<li><a href="' . e("$dir/chat.html") . '">' . e($c['nickname']) . '</a>'
                . ($latest ? ' · <a href="' . e("$dir/spiel-v$latest.html") . '">letztes Spiel (Version ' . $latest . ')</a>' : ' · noch kein Spiel') . '</li>';
        }
        $index .= '</ul>';
    }
    db()->commit();

    $zip->addFromString('index.html', export_page('Export: ' . app_name(), $index));
    if (!$zip->close()) {
        throw new RuntimeException('ZIP kann nicht gespeichert werden');
    }
    return $path;
}

function pretty(array $data): string
{
    return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}
