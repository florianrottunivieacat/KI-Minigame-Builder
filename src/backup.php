<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
declare(strict_types=1);

// Format: eine Zeile je Block, jeweils komprimiert und mit app_key verschlüsselt (AES-256-GCM).
// Reihenfolge = Fremdschlüssel-Reihenfolge.
const BACKUP_TABLES = ['users', 'workshops', 'sessions', 'chats', 'messages', 'artifacts', 'settings'];

/** @param resource $out */
function write_backup($out): void
{
    $block = function (array $data) use ($out): void {
        $line = seal(gzencode(json_encode($data, JSON_THROW_ON_ERROR))) . "\n";
        if (fwrite($out, $line) !== strlen($line)) {
            throw new RuntimeException('Backup konnte nicht vollständig geschrieben werden');
        }
    };
    db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    db()->beginTransaction();
    $block(['type' => 'header', 'format' => 1, 'created' => date('c')]);
    $total = 0;
    foreach (BACKUP_TABLES as $table) {
        $rows = [];
        foreach (q("SELECT * FROM $table ORDER BY " . ($table === 'settings' ? 'k' : 'id')) as $row) {
            $rows[] = $row;
            if (count($rows) === 50) {
                $block(['type' => 'rows', 'table' => $table, 'rows' => $rows]);
                $total += 50;
                $rows = [];
            }
        }
        if ($rows) {
            $block(['type' => 'rows', 'table' => $table, 'rows' => $rows]);
            $total += count($rows);
        }
    }
    $block(['type' => 'end', 'rows' => $total]);
    db()->commit();
}

/** Legt ein Backup im Backup-Ordner an, löscht alte und gibt den Pfad zurück. */
function backup_to_dir(): string
{
    $old = umask(0077);
    $dir = $GLOBALS['config']['backup']['dir'] ?? __DIR__ . '/../backups';
    $keep = max(1, (int) ($GLOBALS['config']['backup']['keep'] ?? 14));
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        throw new RuntimeException("Backup-Ordner kann nicht angelegt werden: $dir");
    }
    if (!is_file($dir . '/.htaccess')) {
        file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    $file = $dir . '/minigame-' . date('Ymd-His') . '.mgbak';
    try {
        $out = fopen($file . '.part', 'x') ?: throw new RuntimeException('Datei kann nicht angelegt werden');
        write_backup($out);
        if (!fclose($out) || !rename($file . '.part', $file)) {
            throw new RuntimeException('Datei kann nicht gespeichert werden');
        }
    } catch (Throwable $e) {
        @unlink($file . '.part');
        throw $e;
    } finally {
        umask($old);
    }
    $files = glob($dir . '/minigame-*.mgbak');
    rsort($files);
    array_map('unlink', array_slice($files, $keep));
    return $file;
}

/** Spielt ein Backup in eine Datenbank mit bereits importiertem schema.sql ein. Alles oder nichts. */
function restore_backup(string $file, bool $overwrite): int
{
    $in = fopen($file, 'r') ?: throw new RuntimeException("Datei nicht lesbar: $file");
    db()->beginTransaction();
    try {
        if ($overwrite) {
            foreach (array_reverse(BACKUP_TABLES) as $table) {
                q("DELETE FROM $table");
            }
        } else {
            foreach (BACKUP_TABLES as $table) {
                if (!in_array($table, ['users', 'settings'], true) && q("SELECT 1 FROM $table LIMIT 1")->fetch()) {
                    throw new RuntimeException("Tabelle $table ist nicht leer (--force überschreibt)");
                }
            }
            q('DELETE FROM users');
            q('DELETE FROM settings');
        }
        $total = 0;
        $complete = false;
        while (($line = fgets($in)) !== false) {
            $data = json_decode((string) gzdecode(unseal(trim($line))), true, 512, JSON_THROW_ON_ERROR);
            if ($data['type'] === 'end') {
                $complete = $data['rows'] === $total;
            }
            if ($data['type'] !== 'rows') {
                continue;
            }
            if (!in_array($data['table'], BACKUP_TABLES, true)) {
                throw new RuntimeException('Unbekannte Tabelle im Backup');
            }
            foreach ($data['rows'] as $row) {
                $columns = implode(',', array_map(fn ($c) => '`' . str_replace('`', '', $c) . '`', array_keys($row)));
                $marks = implode(',', array_fill(0, count($row), '?'));
                q("INSERT INTO {$data['table']} ($columns) VALUES ($marks)", array_values($row));
                $total++;
            }
        }
        if (!$complete) {
            throw new RuntimeException('Backup ist unvollständig');
        }
        db()->commit();
        return $total;
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}
