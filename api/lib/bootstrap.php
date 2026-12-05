<?php
declare(strict_types=1);

/* ------------------------------------------------------------------
 * Bootstrap: config, errors, headers, session, CSRF, JSON helpers.
 * ------------------------------------------------------------------ */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
date_default_timezone_set('Africa/Johannesburg');

function config(?string $key = null, $default = null)
{
    static $cfg = null;
    if ($cfg === null) {
        $candidates = array_filter([
            getenv('TCA_CONFIG') ?: null,
            dirname(__DIR__, 3) . '/tca-config.php',   // outside public_html (recommended)
            dirname(__DIR__, 2) . '/tca-config.php',
            dirname(__DIR__) . '/config.local.php',    // fallback, blocked by .htaccess
        ]);
        foreach ($candidates as $file) {
            if (is_file($file)) {
                $cfg = require $file;
                break;
            }
        }
        if (!is_array($cfg)) {
            http_response_code(503);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Server not configured. Create tca-config.php (see DEPLOYMENT.md).']);
            exit;
        }
    }
    if ($key === null) return $cfg;
    $v = $cfg;
    foreach (explode('.', $key) as $k) {
        if (!is_array($v) || !array_key_exists($k, $v)) return $default;
        $v = $v[$k];
    }
    return $v;
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443);
}

function client_ip(): string
{
    // Hostinger/Cloudflare pass the real IP; only trust CF header when present alongside CF-Ray.
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && !empty($_SERVER['HTTP_CF_RAY'])) {
        return substr($_SERVER['HTTP_CF_CONNECTING_IP'], 0, 45);
    }
    return substr($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 0, 45);
}

function send_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Cache-Control: no-store, max-age=0');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    if (is_https()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 14));
    session_name('TCASESS');
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 14,
        'path' => '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

    // Idle timeouts: staff 2 hours, students 14 days
    $now = time();
    if (!empty($_SESSION['uid'])) {
        $limit = (($_SESSION['role'] ?? 'student') === 'student') ? 60 * 60 * 24 * 14 : 60 * 60 * 2;
        if (!empty($_SESSION['seen']) && $now - $_SESSION['seen'] > $limit) {
            $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
            session_regenerate_id(true);
        }
    }
    $_SESSION['seen'] = $now;
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ?? '';
}

function verify_csrf(): void
{
    $method = $_SERVER['REQUEST_METHOD'];
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) return;
    // Same-origin check (defence in depth)
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $host = parse_url($origin, PHP_URL_HOST);
        $self = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '');
        if (!$host || strcasecmp($host, $self) !== 0) fail('Cross-site request blocked.', 403);
    }
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!$sent || !hash_equals(csrf_token(), $sent)) {
        fail('Your session expired. Please refresh the page and try again.', 419);
    }
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function fail(string $message, int $code = 400, array $extra = []): void
{
    json_out(['error' => $message] + $extra, $code);
}

function input(): array
{
    static $data = null;
    if ($data !== null) return $data;
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'application/json') !== false) {
        $raw = file_get_contents('php://input', false, null, 0, 1024 * 1024);
        $data = json_decode($raw ?: '[]', true);
        if (!is_array($data)) fail('Invalid request body.');
    } else {
        $data = $_POST;
    }
    return $data;
}

/** Trimmed string with max length; strips control characters. */
function s($v, int $max = 255): string
{
    if (!is_scalar($v)) return '';
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$v) ?? '';
    return mb_substr(trim($v), 0, $max);
}

function valid_email(string $e): bool
{
    return (bool)filter_var($e, FILTER_VALIDATE_EMAIL) && mb_strlen($e) <= 190;
}

function password_ok(string $p): ?string
{
    if (mb_strlen($p) < 10) return 'Password must be at least 10 characters.';
    if (!preg_match('/[A-Za-z]/', $p) || !preg_match('/\d/', $p)) return 'Password must include letters and numbers.';
    if (mb_strlen($p) > 200) return 'Password is too long.';
    return null;
}

function hash_password(string $p): string
{
    return password_hash($p, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
}

function app_url(string $path = ''): string
{
    return rtrim((string)config('app_url', ''), '/') . $path;
}

function now(): string
{
    return date('Y-m-d H:i:s');
}
