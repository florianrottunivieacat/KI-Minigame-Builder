<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
// Optionaler Aufruf durch einen Cronjob im Hosting-Panel oder einen Cron-Dienst. Die Adresse steht im Admin unter "Systemtest".
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

if (!is_string($_GET['key'] ?? null) || !hash_equals(cron_key(), $_GET['key'])) {
    http_response_code(403);
    exit;
}
if (($_GET['task'] ?? '') === 'backup') {
    require __DIR__ . '/../src/backup.php';
    echo basename(backup_to_dir()) . "\n";
    exit;
}
require __DIR__ . '/../src/queue.php';
work_in_background();
