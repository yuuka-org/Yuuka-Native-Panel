<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('nodejs.view');

// Progres deploy background satu aplikasi (partials/deploy_progress.php).
$app = NodeService::find((int) ($_GET['id'] ?? 0));
if ($app === null) {
    jsonResponse(['ok' => false, 'error' => 'not_found'], 404);
}
$status = NodeService::deployStatus($app, 400);
jsonResponse(['ok' => true] + $status);
