<?php
declare(strict_types=1);

/** Role → permissions. Mirrored in web/src/admin/Admin.jsx for the menu only; this is the source of truth. */
const ROLES = [
    'super_admin' => ['*'],
    'admin'       => ['dashboard', 'students', 'students.manage', 'enrolments', 'course', 'orders', 'payments', 'products', 'messages', 'users', 'activity', 'settings'],
    'instructor'  => ['dashboard', 'students', 'course', 'messages'],
    'finance'     => ['dashboard', 'enrolments', 'orders', 'payments', 'activity'],
    'support'     => ['dashboard', 'students', 'orders', 'messages'],
    'student'     => [],
];

function current_user(): ?array
{
    static $u = false;
    if ($u !== false) return $u;
    $u = null;
    if (!empty($_SESSION['uid'])) {
        $u = row('SELECT id, role, first_name, last_name, email, phone, status, nudges, created_at FROM users WHERE id = ?', [$_SESSION['uid']]);
        if (!$u || $u['status'] !== 'active') {
            $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
            $u = null;
        } else {
            $u['id'] = (int)$u['id'];
            $u['nudges'] = (int)$u['nudges'];
            // light-touch activity stamp (once per 5 minutes)
            if (empty($_SESSION['stamp']) || time() - $_SESSION['stamp'] > 300) {
                q('UPDATE users SET last_active_at = ? WHERE id = ?', [now(), $u['id']]);
                $_SESSION['stamp'] = time();
            }
        }
    }
    return $u;
}

function public_user(?array $u): ?array
{
    if (!$u) return null;
    return [
        'id' => $u['id'], 'role' => $u['role'], 'first_name' => $u['first_name'], 'last_name' => $u['last_name'],
        'email' => $u['email'], 'phone' => $u['phone'], 'nudges' => (int)$u['nudges'],
    ];
}

function require_user(): array
{
    $u = current_user();
    if (!$u) fail('Please log in to continue.', 401);
    return $u;
}

function can(array $u, string $perm): bool
{
    $p = ROLES[$u['role']] ?? [];
    return in_array('*', $p, true) || in_array($perm, $p, true);
}

function require_perm(string ...$perms): array
{
    $u = require_user();
    if ($u['role'] === 'student') fail('Not allowed.', 403);
    foreach ($perms as $p) if (can($u, $p)) return $u;
    fail('Your role does not have access to this.', 403);
}

function login_user(array $u): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['role'] = $u['role'];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $_SESSION['seen'] = time();
    q('UPDATE users SET last_login_at = ?, last_active_at = ? WHERE id = ?', [now(), now(), $u['id']]);
}
