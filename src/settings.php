<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
// Einstellungen der Oberfläche: Name, Organisation und Farben (im Admin unter „Einstellungen“ änderbar).
declare(strict_types=1);

const SETTING_DEFAULTS = [
    'app_name'      => 'Minigame-Workshop',
    'org_name'      => '',
    'source_url'    => '', // Adresse des Quellcodes dieser Installation (AGPL-3.0, Abschnitt 13); leer = Hinweis auf das Originalprojekt
    'color_primary' => '#0063a6', // Knöpfe, aktive Reiter, Nachrichten des Teams
    'color_nav'     => '#17202a', // Leiste im Admin
    'color_bg'      => '#f4f6f8', // Seitenhintergrund
    'color_text'    => '#17202a', // Schriftfarbe
];

/** @return array<string,string> */
function settings(): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = SETTING_DEFAULTS;
        try { // vor der Einrichtung gibt es die Tabelle noch nicht
            foreach (q('SELECT k, v FROM settings')->fetchAll() as $row) {
                if (array_key_exists($row['k'], SETTING_DEFAULTS)) {
                    $cache[$row['k']] = (string) $row['v'];
                }
            }
        } catch (Throwable) {
        }
    }
    return $cache;
}

function setting(string $key): string
{
    return settings()[$key] ?? '';
}

function settings_save(array $values): void
{
    foreach ($values as $k => $v) {
        if (array_key_exists($k, SETTING_DEFAULTS)) {
            q('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v=VALUES(v)', [$k, $v]);
        }
    }
}

function is_color(string $c): bool
{
    return (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $c);
}

/** Relative Helligkeit nach WCAG, 0 (schwarz) bis 1 (weiß). */
function luminance(string $hex): float
{
    $c = array_map(fn ($i) => hexdec(substr($hex, $i, 2)) / 255, [1, 3, 5]);
    $c = array_map(fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
}

function contrast(string $a, string $b): float
{
    [$l1, $l2] = [luminance($a), luminance($b)];
    return (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
}

/** Schriftfarbe auf einer Fläche: weiß oder dunkel, je nachdem was besser lesbar ist. */
function on_color(string $bg): string
{
    return contrast($bg, '#ffffff') >= contrast($bg, '#17202a') ? '#ffffff' : '#17202a';
}

function theme_css(): string
{
    $s = settings();
    return ":root {\n  --accent: {$s['color_primary']};\n  --on-accent: " . on_color($s['color_primary']) . ";\n  --nav: {$s['color_nav']};\n  --on-nav: "
        . on_color($s['color_nav']) . ";\n  --bg: {$s['color_bg']};\n  --text: {$s['color_text']};\n}\n";
}

function app_name(): string
{
    return setting('app_name') ?: SETTING_DEFAULTS['app_name'];
}

function brand_line(): string
{
    return trim(app_name() . (setting('org_name') !== '' ? ' · ' . setting('org_name') : ''));
}

/** Fußzeilen-Link zur Lizenzseite (Quellcode und Namensnennung gemäß AGPL-3.0). */
function about_link(): string
{
    return '<a href="index.php?r=about">Freie Software · Lizenz und Quellcode</a>';
}
