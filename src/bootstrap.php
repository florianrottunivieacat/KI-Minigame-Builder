<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
declare(strict_types=1);

$configFile = getenv('MINIGAME_CONFIG') ?: __DIR__ . '/../config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit("config.php fehlt (siehe config.sample.php)\n");
}
$GLOBALS['config'] = require $configFile;
if (strlen($GLOBALS['config']['app_key']) < 32) {
    http_response_code(500);
    exit("app_key in config.php ist zu kurz\n");
}

mb_internal_encoding('UTF-8');

function config(string $key): mixed
{
    $value = $GLOBALS['config'];
    foreach (explode('.', $key) as $part) {
        $value = $value[$part];
    }
    return $value;
}

function db(): PDO
{
    static $pdo = null;
    return $pdo ??= new PDO(config('db.dsn'), config('db.user'), config('db.password'), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path): string
{
    return config('base_url') . $path;
}

function token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function seal(string $plain): string
{
    $iv = random_bytes(12);
    $key = hash('sha256', config('app_key'), true);
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $cipher);
}

function unseal(string $sealed): string
{
    $raw = base64_decode($sealed);
    $key = hash('sha256', config('app_key'), true);
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if ($plain === false) {
        throw new RuntimeException('Entschlüsselung fehlgeschlagen (app_key geändert?)');
    }
    return $plain;
}

function csrf_for(string $secret): string
{
    return hash_hmac('sha256', 'csrf|' . $secret, config('app_key'));
}

function cron_key(): string
{
    return hash_hmac('sha256', 'cron', config('app_key'));
}

function redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

function fail(int $code, string $message): never
{
    http_response_code($code);
    page('Hinweis', '<main class="card"><h1>Hinweis</h1><p>' . e($message) . '</p></main>');
    exit;
}

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function security_headers(): void
{
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
}

function page(string $title, string $body, bool $scripts = false): void
{
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . ' – ' . e(app_name()) . '</title><link rel="stylesheet" href="assets/style.css"><link rel="stylesheet" href="index.php?r=theme"></head><body>'
        . $body
        . (str_contains($body, 'id="app"') ? '' : '<footer class="site-footer">' . ($brand = e(brand_line())) . ($brand !== '' ? ' · ' : '') . about_link() . '</footer>')
        . ($scripts ? '<script src="assets/qrcode.js"></script><script src="assets/app.js"></script>' : '')
        . '</body></html>';
}

function post(string $key, int $max = 10000): string
{
    $v = $_POST[$key] ?? '';
    return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
}

require __DIR__ . '/settings.php';
