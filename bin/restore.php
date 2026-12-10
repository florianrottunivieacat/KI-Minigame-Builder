<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
// Aufruf: php bin/restore.php <datei.mgbak> [--force]
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/backup.php';

if (!isset($argv[1])) {
    exit("Aufruf: php bin/restore.php <datei.mgbak> [--force]\n");
}
try {
    $rows = restore_backup($argv[1], in_array('--force', $argv, true));
    echo "$rows Datensätze wiederhergestellt.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Wiederherstellung abgebrochen, nichts geändert: ' . $e->getMessage() . "\n");
    exit(1);
}
