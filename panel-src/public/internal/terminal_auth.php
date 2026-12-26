<?php
declare(strict_types=1);

/**
 * Nginx auth_request target ONLY (see modules/terminal.sh's generated
 * snippet: `location = /internal/terminal_auth.php { internal; ... }`).
 * Never reachable directly by a browser - Nginx's `internal;` directive
 * plus the panel vhost's own `location ~* ^/(...|internal)/ { deny all; }`
 * both block that. Body is irrelevant; Nginx only inspects the status
 * code (200 = allow the WebSocket proxy through to ttyd, 401/403 = deny).
 */
// Subrequest: Nginx drops this response's Set-Cookie headers, so the
// session layer must not regenerate the id or rotate the refresh token
// here (see Auth::isPassive()).
define('PANEL_SESSION_PASSIVE', true);
require __DIR__ . '/../../bootstrap.php';

if (!Auth::check()) {
    http_response_code(401);
    exit;
}
// "Wajibkan 2FA" aktif tapi user ini belum setup: terminal juga ditutup.
if (Auth::needsTwoFactorEnrollment()) {
    http_response_code(403);
    exit;
}

$user = Auth::user();
if (!Rbac::can($user['role'] ?? '', 'terminal.access')) {
    http_response_code(403);
    exit;
}

http_response_code(200);
