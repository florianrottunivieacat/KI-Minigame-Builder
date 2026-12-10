<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
// Einrichtung ohne Serverzugang: Tabellen anlegen/aktualisieren, Admin anlegen, Backup einspielen.
// Alle Aktionen verlangen den app_key aus config.php. Nach der Einrichtung diese Datei löschen.
declare(strict_types=1);

$configFile = getenv('MINIGAME_CONFIG') ?: __DIR__ . '/../config.php';
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'");

if (!is_file($configFile)) {
    echo '<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="assets/style.css"><main class="card"><h1>config.php fehlt</h1>'
        . '<p>Kopiert <code>config.sample.php</code> nach <code>config.php</code>, füllt sie aus und ladet sie hoch. Ein zufälliger <code>app_key</code>:</p>'
        . '<p class="url"><code>' . bin2hex(random_bytes(32)) . '</code></p><p>Diesen Schlüssel zusätzlich sicher aufbewahren. Danach diese Seite neu laden.</p></main>';
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

$done = [];
$error = '';
$missing = array_filter(['pdo_mysql', 'curl', 'openssl', 'mbstring', 'zip', 'zlib'], fn ($x) => !extension_loaded($x));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(config('app_key'), post('app_key', 200))) {
            sleep(2);
            throw new RuntimeException('app_key stimmt nicht.');
        }
        $exists = (bool) q("SHOW TABLES LIKE 'users'")->fetch();
        if (!$exists) {
            foreach (array_filter(array_map('trim', explode(";\n", str_replace("\r", '', file_get_contents(__DIR__ . '/../schema.sql'))))) as $sql) {
                db()->exec($sql);
            }
            $done[] = 'Tabellen angelegt.';
        } else {
            foreach ([['sessions', 'endpoint', 'VARCHAR(60) NULL AFTER nickname'], ['messages', 'endpoint', 'VARCHAR(60) NULL AFTER finish_reason'],
                      ['messages', 'started_at', 'DATETIME NULL AFTER endpoint'], ['messages', 'model', 'VARCHAR(100) NULL AFTER endpoint'], ['workshops', 'endpoints', 'VARCHAR(500) NULL'],
                      ['workshops', 'edit_mode', "VARCHAR(10) NOT NULL DEFAULT 'both'"], ['artifacts', 'source', "VARCHAR(10) NOT NULL DEFAULT 'ai' AFTER message_id"]] as [$table, $column, $type]) {
                if (!q("SHOW COLUMNS FROM $table LIKE '$column'")->fetch()) {
                    db()->exec("ALTER TABLE $table ADD COLUMN $column $type");
                    $done[] = "Spalte $table.$column ergänzt.";
                }
            }
            if (q("SHOW COLUMNS FROM sessions LIKE 'nickname'")->fetch()['Type'] === 'varchar(60)') {
                db()->exec('ALTER TABLE sessions MODIFY nickname VARCHAR(150) NOT NULL');
                $done[] = 'sessions.nickname auf 150 Zeichen erweitert.';
            }
            if (q("SHOW COLUMNS FROM artifacts LIKE 'message_id'")->fetch()['Null'] === 'NO') {
                db()->exec('ALTER TABLE artifacts MODIFY message_id BIGINT UNSIGNED NULL');
                $done[] = 'artifacts.message_id darf leer sein.';
            }
            db()->exec('CREATE TABLE IF NOT EXISTS endpoint_state (name VARCHAR(60) PRIMARY KEY, failures INT UNSIGNED NOT NULL DEFAULT 0, paused_until DATETIME NULL,
                last_ok_at DATETIME NULL, last_error VARCHAR(500) NULL, last_error_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            db()->exec('CREATE TABLE IF NOT EXISTS workshop_ai (workshop_id INT UNSIGNED NOT NULL, endpoint VARCHAR(60) NOT NULL, tai_id VARCHAR(64) NULL,
                prompt_hash CHAR(64) NOT NULL DEFAULT \'\', last_error VARCHAR(500) NULL, synced_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (workshop_id, endpoint), FOREIGN KEY (workshop_id) REFERENCES workshops(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            db()->exec('CREATE TABLE IF NOT EXISTS settings (k VARCHAR(60) NOT NULL PRIMARY KEY, v VARCHAR(300) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $done[] = 'Datenbank ist aktuell.';
        }
        if (($_FILES['backup']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['backup']['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Upload fehlgeschlagen (Datei zu groß?). Limit: ' . ini_get('upload_max_filesize'));
            }
            require __DIR__ . '/../src/backup.php';
            $done[] = restore_backup($_FILES['backup']['tmp_name'], post('force') === '1') . ' Datensätze wiederhergestellt.';
        }
        $email = post('email', 190);
        if ($email !== '') {
            $password = (string) ($_POST['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($password) < 12) {
                throw new RuntimeException('Gültige E-Mail und Passwort mit mindestens 12 Zeichen angeben.');
            }
            q('INSERT INTO users (email, password_hash) VALUES (?,?) ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash)',
                [$email, password_hash($password, PASSWORD_DEFAULT)]);
            $done[] = 'Admin gespeichert.';
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

page('Einrichtung', '<main class="card"><h1>Einrichtung</h1>'
    . '<p>PHP ' . e(PHP_VERSION) . ($missing ? ' · <span class="error">Fehlende Erweiterungen: ' . e(implode(', ', $missing)) . '</span>' : ' · alle Erweiterungen vorhanden') . '</p>'
    . ($error ? '<p class="error">' . e($error) . '</p>' : '')
    . implode('', array_map(fn ($d) => '<p>✅ ' . e($d) . '</p>', $done))
    . '<form method="post" enctype="multipart/form-data"><label>app_key aus config.php<input type="password" name="app_key" required></label>'
    . '<label>Admin-E-Mail (leer = keinen anlegen)<input type="email" name="email"></label>'
    . '<label>Admin-Passwort (mind. 12 Zeichen)<input type="password" name="password" autocomplete="new-password"></label>'
    . '<details><summary>Backup einspielen</summary><label>Backup-Datei<input type="file" name="backup" accept=".mgbak"></label>'
    . '<label class="check"><input type="checkbox" name="force" value="1"> Vorhandene Daten überschreiben</label></details><p></p>'
    . '<button>Ausführen</button></form><p><a href="admin.php">Zum Admin</a></p>'
    . '<p class="error">Nach der Einrichtung <code>install.php</code> vom Server löschen.</p></main>');
