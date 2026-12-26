<?php
// Router php -S yang meniru vhost Nginx panel: file statis dilayani apa
// adanya, /halaman -> public/halaman.php, sisanya index.php. Folder internal
// (app, storage, scripts) tidak pernah bisa diakses, sama seperti Nginx.
$root = getenv('YUUKA_PANEL_ROOT') . '/public';
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (str_contains($path, '..') || preg_match('#^/(app|storage|scripts|internal)/#', $path)) {
    http_response_code(403);
    return true;
}
if ($path !== '/' && is_file($root . $path) && !str_ends_with($path, '.php')) {
    $types = ['js' => 'application/javascript', 'css' => 'text/css', 'png' => 'image/png', 'svg' => 'image/svg+xml',
        'woff2' => 'font/woff2', 'woff' => 'font/woff', 'ico' => 'image/x-icon', 'map' => 'application/json'];
    header('Content-Type: ' . ($types[pathinfo($path, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
    readfile($root . $path);
    return true;
}
$file = $root . rtrim($path, '/') . '.php';
if ($path !== '/' && is_file($file)) {
    $_SERVER['SCRIPT_NAME'] = $path . '.php';
    require $file;
    return true;
}
require $root . '/index.php';
