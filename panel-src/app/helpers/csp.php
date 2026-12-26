<?php
declare(strict_types=1);

/**
 * Content-Security-Policy panel.
 *
 * Semua aset dilayani dari server sendiri (assets/vendor), jadi kebijakannya
 * cukup 'self'. Skrip inline hanya jalan bila membawa nonce acak per request
 * (<script nonce="<?= csp_nonce() ?>">) - HTML yang disisipkan penyerang
 * lewat celah XSS tidak tahu nonce-nya, dan handler atribut (onclick=...)
 * tidak pernah diizinkan: panel memakai atribut data-* yang ditangani
 * app.js (lihat "Aksi deklaratif" di sana).
 *
 * Style inline tetap diizinkan ('unsafe-inline' di style-src): banyak
 * atribut style="" di markup, dan Bootstrap/CodeMirror mengatur style lewat
 * JS. Risikonya jauh lebih kecil daripada skrip.
 *
 * Mode lewat .env CSP_MODE: enforce (default) | report-only | off.
 */

function csp_nonce(): string
{
    static $nonce = null;
    if ($nonce === null) {
        $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }
    return $nonce;
}

/**
 * @param bool $allowInlineScripts true hanya untuk halaman plugin (kode
 *        plugin dipercaya penuh, lihat PluginService) - skrip inline tanpa
 *        nonce boleh jalan di halaman itu saja.
 */
function csp_policy(bool $allowInlineScripts = false): string
{
    $script = $allowInlineScripts ? "'self' 'unsafe-inline'" : "'self' 'nonce-" . csp_nonce() . "'";
    return implode('; ', [
        "default-src 'self'",
        "script-src {$script}",
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' data: blob:",
        "font-src 'self'",
        "connect-src 'self'",
        "frame-src 'self'",
        "frame-ancestors 'self'",
        "form-action 'self'",
        "base-uri 'self'",
        "object-src 'none'",
    ]);
}

function csp_send(bool $allowInlineScripts = false): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    $mode = strtolower((string) Config::get('CSP_MODE', 'enforce'));
    if ($mode === 'off') {
        header_remove('Content-Security-Policy');
        header_remove('Content-Security-Policy-Report-Only');
        return;
    }
    $name = $mode === 'report-only' ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
    header($name . ': ' . csp_policy($allowInlineScripts));
}
