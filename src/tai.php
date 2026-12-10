<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
// Tailored AI: je Workshop und API-Zugang eine eigene Tailored AI mit Systemprompt = Basisinstruktion + Auftrag.
declare(strict_types=1);

require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/endpoints.php';

const TAI_PREFIX = 'GB-';
const TAI_RETRY_AFTER = 60; // Sekunden Pause nach einem fehlgeschlagenen Abgleich, danach Rückfall ohne Tailored AI

function tai_enabled(): bool
{
    return (bool) ($GLOBALS['config']['ai']['use_tailored_ai'] ?? true);
}

/** @return array{0:int,1:?array,2:string} Status, JSON, Fehlertext */
function tai_call(array $ep, string $method, string $path, ?array $body = null): array
{
    $ch = curl_init(rtrim($ep['base_url'], '/') . '/api/v1/tailored-ai' . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_POSTFIELDS     => $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Client-ID: ' . $ep['client_id'], 'X-Client-Secret: ' . $ep['client_secret']],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $raw === false ? curl_error($ch) : '';
    $json = is_string($raw) ? json_decode($raw, true) : null;
    if ($err === '' && ($status < 200 || $status >= 300)) {
        $err = "HTTP $status: " . mb_substr((string) $raw, 0, 300);
    }
    return [$status, is_array($json) ? $json : null, $err];
}

function tai_name(array $w): string
{
    return mb_substr(TAI_PREFIX . (int) $w['id'] . '-' . preg_replace('/\s+/u', ' ', (string) $w['title']), 0, 50);
}

/**
 * Legt die Tailored AI für Workshop und Zugang an oder gleicht sie ab.
 * @return ?string tai_id, null bei Fehler (Fehler steht in workshop_ai.last_error)
 */
function tai_sync(array $w, string $endpoint, bool $force = false): ?string
{
    $ep = endpoints()[$endpoint] ?? null;
    if ($ep === null || endpoint_type($ep) !== 'uai') { // Tailored AI gibt es nur bei der Uni-API
        return null;
    }
    $wid = (int) $w['id'];
    $prompt = full_prompt((string) $w['system_prompt']);
    $hash = hash('sha256', $prompt . "\n" . tai_name($w));
    $row = q('SELECT * FROM workshop_ai WHERE workshop_id=? AND endpoint=?', [$wid, $endpoint])->fetch();

    if ($row && $row['tai_id'] !== null && $row['prompt_hash'] === $hash && !$force) {
        return $row['tai_id'];
    }
    // Nach einem Fehler nicht bei jeder Nachricht neu versuchen.
    if ($row && $row['last_error'] !== null && !$force
        && strtotime((string) $row['synced_at']) > time() - TAI_RETRY_AFTER) {
        return null;
    }
    $save = function (?string $id, ?string $error) use ($wid, $endpoint, $hash): void {
        q('INSERT INTO workshop_ai (workshop_id, endpoint, tai_id, prompt_hash, last_error, synced_at) VALUES (?,?,?,?,?,NOW())
           ON DUPLICATE KEY UPDATE tai_id=VALUES(tai_id), prompt_hash=VALUES(prompt_hash), last_error=VALUES(last_error), synced_at=NOW()',
            [$wid, $endpoint, $id, $hash, $error]);
    };
    if (mb_strlen($prompt) > TAI_MAX_PROMPT) {
        $save($row['tai_id'] ?? null, 'Instruktion zu lang: ' . mb_strlen($prompt) . ' von ' . TAI_MAX_PROMPT . ' Zeichen');
        return null;
    }
    $body = ['name' => tai_name($w), 'summary' => mb_substr('Mini-Game-Workshop ' . $wid . ': ' . $w['title'], 0, 100), 'systemPrompt' => $prompt];

    if ($row && $row['tai_id'] !== null) {
        [$status, , $err] = tai_call($ep, 'PUT', '/' . rawurlencode($row['tai_id']), $body);
        if ($err === '') {
            $save($row['tai_id'], null);
            return $row['tai_id'];
        }
        if ($status !== 404) {
            $save($row['tai_id'], $err); // ID bleibt erhalten (zum Löschen); bis zum nächsten Versuch gilt der Rückfall
            return null;
        }
    }
    [, $json, $err] = tai_call($ep, 'POST', '/', $body);
    $id = $json['data']['id'] ?? null;
    if ($err !== '' || !is_string($id)) {
        $save(null, $err !== '' ? $err : 'Antwort ohne ID');
        return null;
    }
    $save($id, null);
    return $id;
}

/** @return array<string,?string> Zugang => tai_id */
function tai_sync_workshop(array $w, bool $force = false): array
{
    $out = [];
    foreach (endpoints() as $name => $ep) {
        if (endpoint_type($ep) === 'uai') {
            $out[(string) $name] = tai_sync($w, (string) $name, $force);
        }
    }
    return $out;
}

/** tai_id für eine Anfrage, null = Rückfall auf die Regeln in der ersten Nachricht. */
function tai_for_job(array $job): ?string
{
    if (!tai_enabled()) {
        return null;
    }
    $w = q('SELECT id, title, system_prompt FROM workshops WHERE id=?', [$job['workshop_id']])->fetch();
    return $w ? tai_sync($w, $job['api']) : null;
}

/** Löscht die Tailored AIs eines Workshops bei der API und in der Datenbank. @return array{0:int,1:string[]} gelöscht, Fehler */
function tai_delete_workshop(int $workshopId): array
{
    $n = 0;
    $errors = [];
    foreach (q('SELECT * FROM workshop_ai WHERE workshop_id=?', [$workshopId])->fetchAll() as $row) {
        $ep = endpoints()[$row['endpoint']] ?? null;
        if ($row['tai_id'] !== null && $ep !== null) {
            [$status, , $err] = tai_call($ep, 'DELETE', '/' . rawurlencode($row['tai_id']));
            if ($err !== '' && $status !== 404) {
                $errors[] = $row['endpoint'] . ': ' . $err;
                continue;
            }
            $n++;
        }
        q('DELETE FROM workshop_ai WHERE workshop_id=? AND endpoint=?', [$workshopId, $row['endpoint']]);
    }
    return [$n, $errors];
}

/** Tailored AIs dieses Systems bei einem Zugang (Namenspräfix GB-). @return array{0:?array,1:string} */
function tai_list(array $ep): array
{
    [, $json, $err] = tai_call($ep, 'GET', '/');
    if ($err !== '') {
        return [null, $err];
    }
    $mine = array_values(array_filter($json['data'] ?? [], fn ($t) => str_starts_with((string) ($t['name'] ?? ''), TAI_PREFIX)));
    return [$mine, ''];
}
