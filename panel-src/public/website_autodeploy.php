<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('website.view');

$user = Auth::user();
$id = (int) ($_GET['id'] ?? 0);
$embed = ($_GET['embed'] ?? '') === '1';
$embedSuffix = $embed ? '&embed=1' : '';
$site = NginxService::find($id);
if ($site === null) {
    flash('error', 'Website tidak ditemukan');
    redirect('/websites');
}

$activeWebsiteTab = 'autodeploy';
$autodeploy = [
    'type' => 'website', 'id' => $id, 'label' => (string) $site['domain'],
    'manage' => 'website.create', 'self' => '/website_autodeploy',
    'nav' => '/website_settings_nav.php', 'back' => '/websites',
];
require __DIR__ . '/partials/autodeploy.php';
