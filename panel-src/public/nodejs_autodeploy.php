<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('nodejs.view');

$user = Auth::user();
$id = (int) ($_GET['id'] ?? 0);
$embed = ($_GET['embed'] ?? '') === '1';
$embedSuffix = $embed ? '&embed=1' : '';
$app = NodeService::find($id);
if ($app === null) {
    flash('error', 'Aplikasi tidak ditemukan');
    redirect('/nodejs');
}

$activeNodejsTab = 'autodeploy';
$autodeploy = [
    'type' => 'nodejs', 'id' => $id, 'label' => (string) $app['app_name'],
    'manage' => 'nodejs.control', 'self' => '/nodejs_autodeploy',
    'nav' => '/nodejs_settings_nav.php', 'back' => NodeService::listUrl($app),
];
require __DIR__ . '/partials/autodeploy.php';
