<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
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

            // OpenAI direkt oder kompatible Server (Mistral, vLLM, Ollama, LiteLLM …). Auskommentiert lassen, solange der Datenschutz nicht geklärt ist.
            // Neue Zugänge werden Workshops nie automatisch zugeteilt, die Leitung hakt sie je Workshop an.
            // 'openai-1' => [
            //     'type'          => 'openai',
            //     'base_url'      => 'https://api.openai.com/v1',  // inkl. /v1
            //     'api_key'       => 'sk-…',
            //     'weight'        => 1, 'max_parallel' => 10, 'requests_per_minute' => 60,
            //     'credit'        => 50.0,                          // optional, Monatsguthaben in USD (Schätzung in der Statistik)
            //     'default_model' => 'gpt-4o',                      // genutzt, wenn der Workshop-Modellname hier nicht in model_map steht
            //     'model_map'     => ['gpt-4o' => 'gpt-4o-2024-11-20'],
            //     'prices'        => ['gpt-4o-2024-11-20' => ['in' => 2.5, 'out' => 10.0]], // USD je 1 Mio. Tokens; ohne Eintrag keine Kostenschätzung
            //     // optional: 'token_param' => 'auto' (auto | max_tokens | max_completion_tokens | none), 'reasoning' => true/false, 'headers' => ['X-Foo: bar'],
            // ],
            // Azure OpenAI: mit api_version die klassische Adresse (Bereitstellungsname = Modellname bei model_map), ohne api_version die neue /openai/v1-Schnittstelle.
            // 'azure-1' => [
            //     'type'        => 'azure',
            //     'base_url'    => 'https://MEINE-RESSOURCE.openai.azure.com',
            //     'api_key'     => '…',
            //     'api_version' => '2024-10-21',
            //     'model_map'   => ['gpt-4o' => 'mein-gpt4o-deployment'],
            //     'prices'      => ['mein-gpt4o-deployment' => ['in' => 2.5, 'out' => 10.0]],
            //     'weight' => 1, 'max_parallel' => 10, 'requests_per_minute' => 60,
            // ],
        ],
        'use_tailored_ai'    => true,  // je Workshop und Zugang eine Tailored AI; bei Fehlern automatischer Rückfall
        'max_output_tokens'  => 16000,
        'reasoning_effort'   => 'low', // nur für gpt-5* und o*-Modelle
        'timeout_seconds'    => 240,
        'max_attempts'       => 3,     // je Anfrage, über alle Zugänge
    ],
];
