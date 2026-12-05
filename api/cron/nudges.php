<?php
declare(strict_types=1);
/**
 * Daily cron job. Hostinger hPanel → Advanced → Cron Jobs → Custom:
 *   /usr/bin/php /home/<user>/domains/<domain>/public_html/api/cron/nudges.php
 * Schedule: once a day, e.g. 08:00.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/db.php';
require dirname(__DIR__) . '/lib/auth.php';
require dirname(__DIR__) . '/lib/mail.php';
require dirname(__DIR__) . '/lib/paystack.php';
require dirname(__DIR__) . '/lib/learning.php';
require __DIR__ . '/nudges_lib.php';
$n = run_nudges();
log_activity(null, 'nudges.run_cron', "$n sent");
q('DELETE FROM rate_limits WHERE window_start < ?', [time() - 86400]);
q('DELETE FROM password_resets WHERE expires_at < ?', [date('Y-m-d H:i:s', time() - 86400 * 7)]);
echo date('c') . " nudges sent: $n\n";
