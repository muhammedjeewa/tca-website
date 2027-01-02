<?php
declare(strict_types=1);

/* The Cupping Academy · JSON API front controller */
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/mail.php';
require __DIR__ . '/lib/paystack.php';
require __DIR__ . '/lib/learning.php';
require __DIR__ . '/lib/exam.php';
require __DIR__ . '/lib/migrate.php';
require __DIR__ . '/lib/shop.php';

send_security_headers();
try { run_migrations(); } catch (Throwable $e) { error_log('TCA migration failed: ' . $e->getMessage()); }
try { shop_install(); } catch (Throwable $e) { error_log('TCA shop install failed: ' . $e->getMessage()); }

$routes = [];
function route(string $method, string $pattern, callable $handler): void
{
    global $routes;
    $routes[] = [$method, '#^' . preg_replace('#:(\w+)#', '(?P<$1>[\w.-]+)', $pattern) . '$#', $handler];
}

require __DIR__ . '/routes/auth.php';
require __DIR__ . '/routes/public.php';
require __DIR__ . '/routes/library.php';
require __DIR__ . '/routes/portal.php';
require __DIR__ . '/routes/exam.php';
require __DIR__ . '/routes/admin.php';

$path = '/' . trim((string)($_GET['__route'] ?? ''), '/');
if ($path === '/' && isset($_SERVER['PATH_INFO'])) $path = '/' . trim($_SERVER['PATH_INFO'], '/');
$method = $_SERVER['REQUEST_METHOD'];

// Webhooks are verified by signature instead of session/CSRF
$isWebhook = str_starts_with($path, '/payments/paystack/');
if (!$isWebhook) {
    start_session();
    verify_csrf();
}

try {
    foreach ($routes as [$m, $re, $h]) {
        if ($m === $method && preg_match($re, $path, $mm)) {
            $params = array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY);
            $h($params);
            exit;
        }
    }
    fail('Not found.', 404);
} catch (PDOException $ex) {
    error_log('DB error: ' . $ex->getMessage());
    fail('A database error occurred. Please try again.', 500);
} catch (Throwable $ex) {
    error_log('API error: ' . $ex->getMessage() . ' @ ' . $ex->getFile() . ':' . $ex->getLine());
    fail(config('app_env') === 'development' ? $ex->getMessage() : 'Something went wrong. Please try again.', 500);
}
