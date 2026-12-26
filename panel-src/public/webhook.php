<?php
declare(strict_types=1);

/**
 * Penerima webhook auto-deploy: POST /webhook?id=<public_id> dari server git.
 * Bukan halaman untuk browser - tanpa sesi, tanpa CSRF (tidak ada cookie
 * yang bisa ditunggangi); setiap request dibuktikan dengan secret per
 * webhook di WebhookService::handle() (HMAC-SHA256 atau token). Nginx
 * melepas Basic Auth panel khusus untuk lokasi ini (modules/panel.sh).
 */
define('PANEL_STATELESS', true);
require __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$respond = static function (int $http, string $status, string $message): void {
    http_response_code($http);
    echo json_encode(['status' => $status, 'message' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $respond(405, 'method_not_allowed', 'Gunakan POST');
    exit;
}

$body = (string) file_get_contents('php://input', false, null, 0, WebhookService::MAX_BODY_BYTES + 1);
if (strlen($body) > WebhookService::MAX_BODY_BYTES) {
    $respond(413, 'too_large', 'Payload terlalu besar');
    exit;
}

$headers = [];
foreach ($_SERVER as $key => $value) {
    if (is_string($value) && str_starts_with($key, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) {
    $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
}

try {
    $result = WebhookService::handle((string) ($_GET['id'] ?? ''), $headers, $body, Auth::clientIp());
} catch (Throwable $e) {
    error_log('webhook: ' . $e->getMessage());
    $respond(500, 'error', 'Kesalahan internal');
    exit;
}

$respond($result['http'], $result['status'], $result['message']);

if ($result['run']) {
    // Server git hanya menunggu ~10 detik: respons dikirim dulu, git pull
    // dan build jalan sesudahnya di worker PHP-FPM yang sama.
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        flush();
    }
    try {
        WebhookService::process($result['hook'], $result['delivery_id']);
    } catch (Throwable $e) {
        error_log('webhook process: ' . $e->getMessage());
    }
}
