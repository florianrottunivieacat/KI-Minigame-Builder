<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
declare(strict_types=1);

/** Liefert KI-generiertes HTML isoliert aus: eigener (leerer) Ursprung, keine Netzwerkzugriffe. */
function serve_sandboxed(string $html): void
{
    header_remove('Content-Security-Policy');
    header("Content-Security-Policy: sandbox allow-scripts; default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data: blob:; media-src data: blob:; font-src data:; form-action 'none'; base-uri 'none'");
    header('Content-Type: text/html; charset=utf-8');

    // Meldet JavaScript-Fehler an die Plattform ("Fehler an KI schicken").
    $reporter = '<script>addEventListener("error",function(e){parent.postMessage({gameError:String(e.message)+" (Zeile "+e.lineno+")"},"*")});</script>';
    $out = preg_replace('/<head\b[^>]*>/i', '$0' . $reporter, $html, 1, $count);
    echo $count ? $out : $reporter . $html;
}
