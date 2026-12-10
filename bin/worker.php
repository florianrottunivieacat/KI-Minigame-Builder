<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
// Optional, nur mit Serverzugang: Dauerprozess für die Warteschlange.
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/queue.php';

$log = function (string $s): void {
    echo date('H:i:s') . " $s\n";
};
$log('Worker gestartet mit Zugängen: ' . implode(', ', array_keys(endpoints())));
// Bei Datenbankfehlern beendet sich der Prozess; systemd startet ihn neu.
run_queue(0, $log);
