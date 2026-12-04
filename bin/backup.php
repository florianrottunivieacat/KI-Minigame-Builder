<?php
// Optional, nur mit Serverzugang: verschlüsseltes Backup für cron.
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/backup.php';

try {
    echo backup_to_dir() . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Backup fehlgeschlagen: ' . $e->getMessage() . "\n");
    exit(1);
}
