<?php
// Nach config.php kopieren und ausfüllen. config.php nie in Git einchecken.
return [
    'base_url' => 'https://games.example.at',   // ohne / am Ende; steht in den QR-Codes
    'app_key'  => 'BITTE-ERSETZEN',             // php -r "echo bin2hex(random_bytes(32));"

    'db' => [
        'dsn'      => 'mysql:host=127.0.0.1;dbname=minigame;charset=utf8mb4',
        'user'     => 'minigame',
        'password' => '',
    ],

    'backup' => [
        'dir'  => __DIR__ . '/backups', // außerhalb von public/
        'keep' => 14,                   // Anzahl aufbewahrter Dateien
    ],

    'ai' => [
        // Ein oder mehrere API-Zugänge. 'weight' = Anteil an der Last, z. B. im Verhältnis der Kontingente.
        'endpoints' => [
            'uai-1' => [
                'base_url'            => 'https://api.example.com', // ohne /api/v1
                'client_id'           => '',
                'client_secret'       => '',
                'weight'              => 1,
                'max_parallel'        => 10,  // gleichzeitige Anfragen
                'requests_per_minute' => 30,  // Rate-Limit dieses API-Clients
                'credit'              => 100.0, // optional: Monatsguthaben dieses Zugangs in USD, die Statistik setzt es am 1. jeden Monats zurück
            ],
            'uai-2' => [
                'base_url'            => 'https://api.example.com',
                'client_id'           => '',
                'client_secret'       => '',
                'weight'              => 1,
                'max_parallel'        => 10,
                'requests_per_minute' => 30,
            ],
        ],
        'use_tailored_ai'    => true,  // je Workshop und Zugang eine Tailored AI; bei Fehlern automatischer Rückfall
        'max_output_tokens'  => 16000,
        'reasoning_effort'   => 'low', // nur für gpt-5* und o*-Modelle
        'timeout_seconds'    => 240,
        'max_attempts'       => 3,     // je Anfrage, über alle Zugänge
    ],
];
