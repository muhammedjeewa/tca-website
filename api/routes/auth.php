<?php
declare(strict_types=1);

route('GET', '/auth/session', function () {
    json_out(['user' => public_user(current_user()), 'csrf' => csrf_token()]);
});

route('POST', '/auth/register', function () {
    $in = input();
    if (!empty($in['website'])) fail('Registration failed.', 400); // honeypot
    if (!rate_limit('register:' . client_ip(), 8, 3600)) fail('Too many sign-ups from your network. Please try again later.', 429);
    $first = s($in['first_name'] ?? '', 80);
    $last = s($in['last_name'] ?? '', 80);
    $email = mb_strtolower(s($in['email'] ?? '', 190));
    $phone = s($in['phone'] ?? '', 30);
    $pass = (string)($in['password'] ?? '');
    if ($first === '' || $last === '') fail('Please enter your first and last name.');
    if (!valid_email($email)) fail('Please enter a valid email address.');
    if ($err = password_ok($pass)) fail($err);
    if (empty($in['consent'])) fail('Please accept the User Agreement and Privacy Policy.');
    if (val('SELECT 1 FROM users WHERE email = ?', [$email])) fail('An account with this email already exists. Try logging in or reset your password.', 409);
    $id = insert('users', [
        'role' => 'student', 'first_name' => $first, 'last_name' => $last, 'email' => $email, 'phone' => $phone,
        'password_hash' => hash_password($pass), 'status' => 'active', 'nudges' => 1, 'created_at' => now(),
    ]);
    $u = row('SELECT * FROM users WHERE id = ?', [$id]);
    login_user($u);
    log_activity($id, 'student.registered', $email);
    notify($id, 'welcome', 'Welcome to The Cupping Academy',
        "Your student account is ready. From your portal you can enrol in the Cupping Therapy Practitioner Programme, follow each module step by step and track your results.",
        'Open my portal', '/portal', true);
    json_out(['user' => public_user(current_user()), 'csrf' => csrf_token()]);
});

route('POST', '/auth/login', function () {
    $in = input();
    $email = mb_strtolower(s($in['email'] ?? '', 190));
    $pass = (string)($in['password'] ?? '');
    $ip = client_ip();
    // Only failed attempts count: 6 per account and 30 per IP per 15 minutes
    if (rate_hits('login-ip:' . $ip, 900) >= 30 || rate_hits('login:' . $email, 900) >= 6) {
        log_activity(null, 'auth.throttled', "$email from $ip");
        fail('Too many login attempts. Please wait 15 minutes and try again.', 429);
    }
    ensure_preview_account($email);
    $u = row('SELECT * FROM users WHERE email = ?', [$email]);
    // Constant-ish time: always verify against a hash
    $hash = $u['password_hash'] ?? password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
    $ok = password_verify($pass, $hash);
    if (!$u || !$ok) {
        rate_limit('login-ip:' . $ip, 30, 900);
        rate_limit('login:' . $email, 6, 900);
        log_activity($u ? (int)$u['id'] : null, 'auth.failed', $email);
        fail('Incorrect email or password.', 401);
    }
    if ($u['status'] !== 'active') fail('This account is suspended. Please contact the academy.', 403);
    if (password_needs_rehash($u['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [hash_password($pass), $u['id']]);
    }
    login_user($u);
    log_activity((int)$u['id'], 'auth.login', $u['role']);
    json_out(['user' => public_user(current_user()), 'csrf' => csrf_token()]);
});

route('POST', '/auth/logout', function () {
    $u = current_user();
    if ($u) log_activity($u['id'], 'auth.logout');
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    json_out(['ok' => true, 'csrf' => csrf_token()]);
});

route('POST', '/auth/forgot', function () {
    $email = mb_strtolower(s(input()['email'] ?? '', 190));
    if (!rate_limit('forgot:' . client_ip(), 5, 3600)) fail('Too many requests. Please try again later.', 429);
    $u = valid_email($email) ? row('SELECT id, first_name, email FROM users WHERE email = ? AND status = "active"', [$email]) : null;
    if ($u) {
        $token = bin2hex(random_bytes(32));
        insert('password_resets', ['user_id' => $u['id'], 'token_hash' => hash('sha256', $token), 'expires_at' => date('Y-m-d H:i:s', time() + 3600), 'created_at' => now()]);
        $link = app_url('/reset-password?token=' . $token);
        send_mail($u['email'], 'Reset your password', email_html('Reset your password',
            '<p>Hi ' . e($u['first_name']) . ',</p><p>We received a request to reset your password. This link is valid for 1 hour. If you did not ask for this, you can ignore this email.</p>',
            'Choose a new password', $link));
        log_activity((int)$u['id'], 'auth.reset_requested');
    }
    json_out(['ok' => true]); // never reveal whether the email exists
});

route('POST', '/auth/reset', function () {
    $in = input();
    $token = s($in['token'] ?? '', 128);
    $pass = (string)($in['password'] ?? '');
    if (!rate_limit('reset:' . client_ip(), 10, 3600)) fail('Too many attempts.', 429);
    if ($err = password_ok($pass)) fail($err);
    $r = row('SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?', [hash('sha256', $token), now()]);
    if (!$r) fail('This reset link is invalid or has expired. Please request a new one.');
    q('UPDATE users SET password_hash = ? WHERE id = ?', [hash_password($pass), $r['user_id']]);
    q('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [now(), $r['user_id']]);
    log_activity((int)$r['user_id'], 'auth.password_reset');
    json_out(['ok' => true]);
});
