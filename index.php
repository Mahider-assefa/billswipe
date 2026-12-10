<?php
declare(strict_types=1);

/* PHP's built-in dev server: serve real static files, block private folders. */
if (PHP_SAPI === 'cli-server') {
    $p = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if (preg_match('#^/(src|storage)(/|$)|^/config\.php$#', $p)) {
        http_response_code(403);
        exit;
    }
    $f = __DIR__ . $p;
    if ($p !== '/' && is_file($f) && !preg_match('/\.php$/', $f)) {
        return false;
    }
}

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/api.php';

start_session();
send_security_headers();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$base = base_path();
if ($base !== '' && strpos($path, $base) === 0) {
    $path = substr($path, strlen($base));
}
$path = '/' . trim($path, '/');
if ($path === '/index.php') {
    $path = '/';
}

function not_found(): void
{
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    $pageTitle = 'Page not found';
    require ROOT . '/src/templates/not_found.php';
    exit;
}

try {
    /* ----- JSON API ----- */
    if (strpos($path, '/api/') === 0) {
        $isWebhook = $path === '/api/webhooks/chapa';
        if ($method !== 'GET' && !$isWebhook) {
            require_csrf();
        }
        $m = [];
        $route = function (string $verb, string $re) use ($method, $path, &$m): bool {
            return $method === $verb && preg_match('#^' . $re . '$#', $path, $m) === 1;
        };

        if ($route('GET', '/api/me')) { ok(me_payload()); }
        if ($route('POST', '/api/register')) { api_register(); }
        if ($route('POST', '/api/login')) { api_login(); }
        if ($route('POST', '/api/logout')) { api_logout(); }

        if ($route('GET', '/api/deck')) { api_deck(); }
        if ($route('POST', '/api/deck/reset')) { api_deck_reset(); }
        if ($route('POST', '/api/bills/(\d+)/pass')) { api_pass((int) $m[1]); }
        if ($route('POST', '/api/bills/(\d+)/pay')) { api_pay((int) $m[1]); }
        if ($route('GET', '/api/wallet')) { api_wallet(); }
        if ($route('POST', '/api/wallet/checkout')) { api_wallet_checkout(); }
        if ($route('GET', '/api/receipts')) { api_receipts(); }

        if ($route('POST', '/api/bills')) { api_bill_create(); }
        if ($route('GET', '/api/bills/mine')) { api_bills_mine(); }
        if ($route('POST', '/api/bills/(\d+)/thanks')) { api_bill_thanks((int) $m[1]); }

        if ($route('GET', '/api/admin/overview')) { api_admin_overview(); }
        if ($route('POST', '/api/admin/bills/(\d+)/(approve|reject)')) { api_admin_review((int) $m[1], $m[2]); }
        if ($route('POST', '/api/admin/bills/(\d+)/settle')) { api_admin_settle((int) $m[1]); }

        if ($route('POST', '/api/webhooks/chapa')) { api_webhook_chapa(); }

        fail('Not found.', 404);
    }

    /* ----- Images (private, checked per request) ----- */
    if ($method === 'GET' && preg_match('#^/media/(\d+)$#', $path, $mm)) {
        route_media((int) $mm[1]);
        exit;
    }

    /* ----- Payments ----- */
    if ($method === 'GET' && $path === '/pay/demo') { page_demo_pay(); exit; }
    if ($method === 'POST' && $path === '/pay/demo/confirm') { page_demo_confirm(); exit; }
    if ($method === 'GET' && $path === '/pay/return') { page_pay_return(); exit; }

    /* ----- Pages ----- */
    if ($method === 'GET' && $path === '/') {
        header('Content-Type: text/html; charset=utf-8');
        $pageTitle = cfg('app_name') . ': pay a stranger\'s bill';
        require ROOT . '/src/templates/landing.php';
        exit;
    }
    if ($method === 'GET' && $path === '/app') {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        $pageTitle = cfg('app_name');
        require ROOT . '/src/templates/app.php';
        exit;
    }

    not_found();
} catch (Throwable $e) {
    error_log('BillSwipe error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (strpos($path, '/api/') === 0) {
        fail('Something went wrong on our side. Try again.', 500);
    }
    http_response_code(500);
    echo 'Something went wrong. Please try again.';
}
