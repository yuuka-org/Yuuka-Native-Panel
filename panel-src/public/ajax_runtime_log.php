<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('monitoring.view');

jsonResponse([
    'ok' => true,
    'log' => LogService::runtimeTaskLog(200),
    'running' => RuntimeService::taskRunning(),
]);
