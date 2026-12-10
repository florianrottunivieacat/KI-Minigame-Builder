<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
// Aufruf: php bin/create-admin.php mail@example.at   (Passwort wird abgefragt)
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$email = $argv[1] ?? '';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    exit("Aufruf: php bin/create-admin.php <email>\n");
}
echo 'Passwort (mind. 12 Zeichen): ';
$tty = stream_isatty(STDIN) && DIRECTORY_SEPARATOR === '/';
if ($tty) {
    shell_exec('stty -echo');
}
$password = rtrim((string) fgets(STDIN), "\r\n");
if ($tty) {
    shell_exec('stty echo');
}
echo "\n";
if (mb_strlen($password) < 12) {
    exit("Zu kurz.\n");
}
q('INSERT INTO users (email, password_hash) VALUES (?,?) ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash)',
    [$email, password_hash($password, PASSWORD_DEFAULT)]);
echo "Admin gespeichert.\n";
