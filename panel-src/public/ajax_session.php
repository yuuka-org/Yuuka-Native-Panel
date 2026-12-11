<?php
declare(strict_types=1);

/**
 * Session keep-alive / refresh endpoint for assets/js/app.js.
 *
 * Pinged (fetch + X-Requested-With) only while the admin is actually
 * active on an open page - typing in a long form or the File Manager
 * editor doesn't hit the server for minutes, and used to end in an idle
 * logout + "token keamanan tidak valid" on save. bootstrap.php's
 * Auth::enforceSessionPolicy() already did the real work by the time this
 * runs (bumped last_activity, or silently restored an expired session
 * from the refresh token); this just reports the current CSRF token so
 * the page can update every form it already rendered.
 */
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin(); // 401 JSON (not a redirect) for AJAX callers

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

echo json_encode([
    'ok' => true,
    'csrf' => Csrf::token(),
    'idle_timeout' => Auth::idleTimeout(),
    'remember' => Auth::hasRefreshToken(),
]);
