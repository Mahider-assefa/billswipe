<?php
declare(strict_types=1);

define('ROOT', dirname(__DIR__));
$GLOBALS['CFG'] = require ROOT . '/config.php';

function cfg(string $key, $default = null)
{
    return $GLOBALS['CFG'][$key] ?? $default;
}

mb_internal_encoding('UTF-8');
date_default_timezone_set('UTC');

/* ---------- URLs ---------- */

function base_path(): string
{
    $d = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($d === '.' || $d === '/') ? '' : $d;
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function app_url(): string
{
    $u = (string) cfg('app_url', '');
    if ($u !== '') {
        return rtrim($u, '/');
    }
    return (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . base_path();
}

function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* ---------- Session and security ---------- */

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $dir = (string) cfg('session_dir');
    if ($dir !== '') {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }
    }
    ini_set('session.gc_maxlifetime', (string) (60 * 60 * 24 * 30));
    ini_set('session.use_strict_mode', '1');
    session_name((string) cfg('session_name', 'billswipe'));
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 30,
        'path'     => base_path() === '' ? '/' : base_path() . '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
}

function send_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; manifest-src 'self'; worker-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function csrf_token(): string
{
    return (string) ($_SESSION['csrf'] ?? '');
}

function require_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    if (!is_string($sent) || $sent === '' || !hash_equals(csrf_token(), $sent)) {
        fail('Your session expired. Reload the page and try again.', 403, ['code' => 'csrf']);
    }
}

/* ---------- Request and response helpers ---------- */

function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ok(array $data = []): void
{
    json_out(['ok' => true] + $data);
}

function fail(string $message, int $status = 400, array $extra = []): void
{
    json_out(['ok' => false, 'error' => $message] + $extra, $status);
}

function body(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($type, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $j = json_decode($raw === false ? '' : $raw, true);
        return $cache = is_array($j) ? $j : [];
    }
    return $cache = $_POST;
}

function str_field(array $src, string $key, int $max): string
{
    $v = $src[$key] ?? '';
    $v = is_scalar($v) ? trim((string) $v) : '';
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $v) ?? '';
    return mb_substr($v, 0, $max);
}

function now(): string
{
    return gmdate('Y-m-d H:i:s');
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/* ---------- Money ---------- */

function service_fee(int $cents): int
{
    return (int) round($cents * (float) cfg('service_rate', 0.025));
}

function make_ref(): string
{
    return 'TXN-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
}

function money(int $cents): string
{
    $code = strtoupper((string) cfg('currency', 'USD'));
    $symbols = ['USD' => '$', 'EUR' => '€', 'GBP' => '£'];
    $n = number_format($cents / 100, 2);
    return isset($symbols[$code]) ? $symbols[$code] . $n : $code . ' ' . $n;
}

function asset(string $path): string
{
    return base_path() . '/' . ltrim($path, '/') . '?v=' . urlencode((string) cfg('version', '1'));
}

function provider(): string
{
    return cfg('payment_provider', 'demo') === 'chapa' ? 'chapa' : 'demo';
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/payments.php';
