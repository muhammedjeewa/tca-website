<?php
declare(strict_types=1);

/** Branded HTML email shell. $body is trusted HTML built by the API (user values escaped via e()). */
function email_html(string $title, string $body, ?string $ctaText = null, ?string $ctaUrl = null): string
{
    $logo = app_url('/images/tca-logo.png');
    $cta = $ctaText && $ctaUrl
        ? '<p style="margin:28px 0 8px"><a href="' . e($ctaUrl) . '" style="display:inline-block;background:#d10a14;background-image:linear-gradient(135deg,#ff2a35,#d10a14 45%,#8f0009);color:#fff;text-decoration:none;padding:14px 28px;border-radius:999px;font-family:Arial,sans-serif;font-size:15px">' . e($ctaText) . '</a></p>'
        : '';
    return '<!doctype html><html><body style="margin:0;background:#f3f6fb;font-family:Poppins,Arial,sans-serif;color:#0a1430">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f6fb;padding:30px 12px"><tr><td align="center">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#fff;border-radius:22px;overflow:hidden">
<tr><td style="background:#050f2b;padding:26px 32px;border-bottom:3px solid #22deff"><img src="' . e($logo) . '" width="52" alt="TCA" style="border-radius:6px;vertical-align:middle"> <span style="color:#fff;font-size:18px;vertical-align:middle;margin-left:10px">The Cupping Academy</span></td></tr>
<tr><td style="padding:34px 32px 10px"><h1 style="font-size:26px;line-height:1.2;margin:0 0 16px;color:#0a1f4a">' . e($title) . '</h1>
<div style="font-size:15px;line-height:1.7;color:#46506a">' . $body . '</div>' . $cta . '</td></tr>
<tr><td style="padding:24px 32px 30px;font-size:12px;color:#8a93a8;line-height:1.6">The Cupping Academy · Gauteng, South Africa · +27 84 084 5110 · WhatsApp +27 69 049 5505<br>
You receive learning emails because you have a student account. <a href="' . e(app_url('/portal/profile')) . '" style="color:#1849b0">Manage email preferences</a>.</td></tr>
</table></td></tr></table></body></html>';
}

function e($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function send_mail(string $to, string $subject, string $html): bool
{
    if (!valid_email($to)) return false;
    $fromEmail = (string)config('mail.from_email', 'no-reply@localhost');
    $fromName = (string)config('mail.from_name', 'The Cupping Academy');
    $subject = str_replace(["\r", "\n"], '', $subject);
    $text = trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/h1|\/li)>/i', "\n", $html)), ENT_QUOTES, 'UTF-8'));
    $boundary = 'tca_' . bin2hex(random_bytes(8));
    $headers = [
        'MIME-Version: 1.0',
        'From: ' . mb_encode_mimeheader($fromName) . " <{$fromEmail}>",
        'Reply-To: ' . (config('mail.admin_to') ?: $fromEmail),
        "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
        'X-Mailer: TCA',
    ];
    $body = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
        . "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
        . "--{$boundary}--\r\n";

    if (config('app_env') === 'development' && !config('mail.smtp.host')) {
        error_log("[mail:dev] to={$to} subject={$subject}");
        return true;
    }
    $smtp = config('mail.smtp', []);
    try {
        if (!empty($smtp['host'])) return smtp_send($smtp, $fromEmail, $to, $subject, $headers, $body);
        return mail($to, mb_encode_mimeheader($subject), $body, implode("\r\n", $headers), '-f' . $fromEmail);
    } catch (Throwable $ex) {
        error_log('mail failed: ' . $ex->getMessage());
        return false;
    }
}

/** Minimal SMTP client (AUTH LOGIN over SSL/STARTTLS), enough for Hostinger mailboxes. */
function smtp_send(array $c, string $from, string $to, string $subject, array $headers, string $body): bool
{
    $secure = $c['secure'] ?? 'ssl';
    $host = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . (int)($c['port'] ?? 465);
    $fp = stream_socket_client($host, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]));
    if (!$fp) throw new RuntimeException("SMTP connect failed: $errstr");
    stream_set_timeout($fp, 15);
    $read = function () use ($fp) {
        $data = '';
        while (($line = fgets($fp, 515)) !== false) {
            $data .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        return $data;
    };
    $cmd = function (string $c, array $ok) use ($fp, $read) {
        fwrite($fp, $c . "\r\n");
        $r = $read();
        if (!in_array((int)substr($r, 0, 3), $ok, true)) throw new RuntimeException('SMTP error: ' . trim($r));
        return $r;
    };
    $read();
    $ehlo = parse_url(app_url(), PHP_URL_HOST) ?: 'localhost';
    $cmd("EHLO $ehlo", [250]);
    if ($secure === 'tls') {
        $cmd('STARTTLS', [220]);
        stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        $cmd("EHLO $ehlo", [250]);
    }
    $cmd('AUTH LOGIN', [334]);
    $cmd(base64_encode($c['user']), [334]);
    $cmd(base64_encode($c['pass']), [235]);
    $cmd("MAIL FROM:<$from>", [250]);
    $cmd("RCPT TO:<$to>", [250, 251]);
    $cmd('DATA', [354]);
    $msg = implode("\r\n", array_merge($headers, [
        'To: <' . $to . '>',
        'Subject: ' . mb_encode_mimeheader($subject),
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $ehlo . '>',
    ])) . "\r\n\r\n" . preg_replace('/^\./m', '..', $body);
    $cmd($msg . "\r\n.", [250]);
    fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return true;
}

/** In-app notification + optional email (respects the student's nudges preference for nudge emails). */
function notify(int $userId, string $type, string $title, string $body, ?string $ctaText = null, ?string $ctaPath = null, bool $force = false): void
{
    $u = row('SELECT email, first_name, nudges FROM users WHERE id = ?', [$userId]);
    if (!$u) return;
    $emailed = 0;
    $isNudge = str_starts_with($type, 'nudge');
    if ($force || !$isNudge || (int)$u['nudges'] === 1) {
        $html = email_html($title, '<p>Hi ' . e($u['first_name']) . ',</p><p>' . nl2br(e($body)) . '</p>', $ctaText, $ctaPath ? app_url($ctaPath) : null);
        $emailed = send_mail($u['email'], $title, $html) ? 1 : 0;
    }
    insert('notifications', ['user_id' => $userId, 'type' => $type, 'title' => $title, 'body' => $body, 'emailed' => $emailed, 'created_at' => now()]);
}

function notify_admin(string $subject, string $bodyHtml): void
{
    $to = (string)config('mail.admin_to', '');
    if ($to) send_mail($to, $subject, email_html($subject, $bodyHtml, 'Open admin', app_url('/admin')));
}
