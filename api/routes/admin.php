<?php
declare(strict_types=1);

/* ------------------------------ Dashboard ------------------------------ */
route('GET', '/admin/dashboard', function () {
    require_perm('dashboard');
    $kpis = [
        'students' => (int)val('SELECT COUNT(*) FROM users WHERE role = "student"'),
        'active_enrolments' => (int)val('SELECT COUNT(*) FROM enrolments WHERE status = "active"'),
        'pending_enrolments' => (int)val('SELECT COUNT(*) FROM enrolments WHERE status = "pending_payment"'),
        'pending_orders' => (int)val('SELECT COUNT(*) FROM orders o WHERE status = "awaiting_payment" AND NOT EXISTS (SELECT 1 FROM enrolments e WHERE e.order_id = o.id)'),
        'revenue' => (float)val('SELECT COALESCE(SUM(total),0) FROM orders WHERE paid_at IS NOT NULL AND status NOT IN ("refunded","cancelled")'),
        'orders_to_fulfil' => (int)val('SELECT COUNT(*) FROM orders WHERE status IN ("paid","processing")'),
        'completions' => (int)val('SELECT COUNT(*) FROM enrolments WHERE completed_at IS NOT NULL'),
        'avg_score' => ($a = val('SELECT AVG(score) FROM quiz_attempts')) !== null ? (int)round((float)$a) : null,
        'new_messages' => (int)val('SELECT COUNT(*) FROM messages WHERE read_at IS NULL'),
    ];
    $signups = [];
    $counts = [];
    foreach (rows('SELECT DATE(created_at) d, COUNT(*) n FROM users WHERE role = "student" AND created_at >= ? GROUP BY d', [date('Y-m-d', strtotime('-13 days'))]) as $r) $counts[$r['d']] = (int)$r['n'];
    for ($i = 13; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i days")); $signups[] = ['day' => $d, 'n' => $counts[$d] ?? 0]; }
    $funnel = rows('SELECT m.num, (SELECT COUNT(DISTINCT a.user_id) FROM quiz_attempts a WHERE a.module_id = m.id AND a.passed = 1) AS passed FROM modules m ORDER BY m.sort, m.id');
    foreach ($funnel as &$f) $f['passed'] = (int)$f['passed'];
    $activity = rows('SELECT a.id, a.action, a.details, a.created_at, CONCAT(u.first_name, " ", u.last_name) AS user_name FROM activity_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 12');
    json_out(['kpis' => $kpis, 'signups' => $signups, 'funnel' => $funnel, 'activity' => $activity]);
});

/* ------------------------------ Students ------------------------------ */
function students_query(string $q): array
{
    $course = main_course();
    $where = 'u.role = "student"';
    $params = [];
    if ($q !== '') {
        $where .= ' AND (u.email LIKE ? OR CONCAT(u.first_name, " ", u.last_name) LIKE ? OR u.phone LIKE ?)';
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
        $params = [$like, $like, $like];
    }
    $list = rows("SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.status, u.created_at, u.last_active_at,
        (SELECT e.status FROM enrolments e WHERE e.user_id = u.id ORDER BY e.id DESC LIMIT 1) AS enrolment_status
        FROM users u WHERE $where ORDER BY u.id DESC LIMIT 500", $params);
    $total = max(1, (int)val('SELECT COUNT(*) FROM lessons l JOIN modules m ON m.id = l.module_id WHERE m.course_id = ?', [$course['id']]));
    $done = [];
    foreach (rows('SELECT lp.user_id, COUNT(*) n FROM lesson_progress lp GROUP BY lp.user_id') as $r) $done[(int)$r['user_id']] = (int)$r['n'];
    foreach ($list as &$s) $s['progress'] = (int)round(($done[(int)$s['id']] ?? 0) / $total * 100);
    return $list;
}

route('GET', '/admin/students', function () {
    require_perm('students');
    json_out(['students' => students_query(s($_GET['q'] ?? '', 100))]);
});

route('GET', '/admin/students.csv', function () {
    $u = require_perm('students');
    log_activity($u['id'], 'admin.export_students');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tca-students-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['First name', 'Last name', 'Email', 'Phone', 'Status', 'Enrolment', 'Progress %', 'Joined', 'Last active']);
    $safe = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : $v; // CSV-injection guard
    foreach (students_query('') as $s) {
        fputcsv($out, array_map($safe, [$s['first_name'], $s['last_name'], $s['email'], $s['phone'], $s['status'], $s['enrolment_status'], $s['progress'], $s['created_at'], $s['last_active_at']]));
    }
    fclose($out);
    exit;
});

route('GET', '/admin/students/:id', function ($p) {
    require_perm('students');
    $id = (int)$p['id'];
    $st = row('SELECT id, first_name, last_name, email, phone, status, nudges, created_at, last_active_at FROM users WHERE id = ? AND role = "student"', [$id]);
    if (!$st) fail('Student not found.', 404);
    $course = main_course();
    $state = course_state($id, (int)$course['id']);
    $enrs = rows('SELECT e.id, e.status, e.created_at, e.activated_at, e.completed_at, c.title AS course_title, o.number AS order_number FROM enrolments e JOIN courses c ON c.id = e.course_id LEFT JOIN orders o ON o.id = e.order_id WHERE e.user_id = ? ORDER BY e.id DESC', [$id]);
    foreach ($enrs as &$e) $e['progress'] = $state['summary']['progress'];
    json_out([
        'student' => $st,
        'enrolments' => $enrs,
        'modules' => array_map(fn($m) => array_diff_key($m, ['lessons' => 1]), $state['modules']),
        'notifications' => rows('SELECT id, title, body, emailed, created_at FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 20', [$id]),
    ]);
});

route('POST', '/admin/students/:id/nudge', function ($p) {
    $me = require_perm('students');
    $id = (int)$p['id'];
    $st = row('SELECT first_name FROM users WHERE id = ? AND role = "student"', [$id]);
    if (!$st) fail('Student not found.', 404);
    $course = main_course();
    $next = course_state($id, (int)$course['id'])['summary']['next'];
    notify($id, 'nudge_manual', 'A note from The Cupping Academy',
        'We noticed you have not been in for a while. ' . ($next ? "Your next step is Module {$next['module_num']}: {$next['title']}. " : '') . 'A few focused minutes today will keep your momentum going.',
        'Continue learning', '/portal', true);
    log_activity($me['id'], 'admin.nudge', "student #$id");
    json_out(['ok' => true, 'message' => 'Nudge email sent.']);
});

route('POST', '/admin/students/:id/enrol', function ($p) {
    $me = require_perm('enrolments', 'students.manage');
    $st = row('SELECT * FROM users WHERE id = ? AND role = "student"', [(int)$p['id']]);
    if (!$st) fail('Student not found.', 404);
    $st['id'] = (int)$st['id'];
    enrol_user($st, main_course(), true, $me['id']);
    json_out(['ok' => true, 'message' => 'Student enrolled and activated.']);
});

route('POST', '/admin/students/:id/status', function ($p) {
    $me = require_perm('students.manage');
    $status = (input()['status'] ?? '') === 'suspended' ? 'suspended' : 'active';
    q('UPDATE users SET status = ? WHERE id = ? AND role = "student"', [$status, (int)$p['id']]);
    log_activity($me['id'], 'admin.student_status', "student #{$p['id']} → $status");
    json_out(['ok' => true, 'message' => "Account $status."]);
});

/* ------------------------------ Enrolments ------------------------------ */
route('GET', '/admin/enrolments', function () {
    require_perm('enrolments');
    $status = s($_GET['status'] ?? '', 30);
    $where = '1=1';
    $params = [];
    if ($status === 'completed') $where = 'e.completed_at IS NOT NULL';
    elseif ($status !== '') { $where = 'e.status = ?'; $params[] = $status; }
    $list = rows("SELECT e.id, e.user_id, e.status, e.created_at, c.title AS course_title, c.id AS course_id, o.number AS order_number,
        CONCAT(u.first_name, ' ', u.last_name) AS student_name, u.email
        FROM enrolments e JOIN users u ON u.id = e.user_id JOIN courses c ON c.id = e.course_id LEFT JOIN orders o ON o.id = e.order_id
        WHERE $where ORDER BY e.id DESC LIMIT 500", $params);
    foreach ($list as &$e) $e['progress'] = course_state((int)$e['user_id'], (int)$e['course_id'])['summary']['progress'];
    json_out(['enrolments' => $list]);
});

route('POST', '/admin/enrolments/:id/activate', function ($p) {
    $me = require_perm('enrolments', 'students.manage');
    $en = row('SELECT * FROM enrolments WHERE id = ?', [(int)$p['id']]);
    if (!$en) fail('Enrolment not found.', 404);
    if ($en['status'] === 'pending_payment' && $en['order_id']) {
        $o = row('SELECT * FROM orders WHERE id = ?', [$en['order_id']]);
        if ($o && !$o['paid_at']) {
            insert('payments', ['order_id' => $o['id'], 'provider' => 'manual', 'reference' => 'marked-paid', 'amount' => $o['total'], 'status' => 'success', 'created_at' => now(), 'recorded_by' => $me['id']]);
        }
        mark_order_paid((int)$en['order_id'], $me['id'], 'marked paid by admin');
    }
    activate_enrolment((int)$en['id'], $me['id']);
    json_out(['ok' => true, 'message' => 'Enrolment activated. The student has been emailed.']);
});

route('POST', '/admin/enrolments/:id/suspend', function ($p) {
    $me = require_perm('enrolments', 'students.manage');
    q('UPDATE enrolments SET status = "suspended" WHERE id = ?', [(int)$p['id']]);
    log_activity($me['id'], 'enrolment.suspended', "#{$p['id']}");
    json_out(['ok' => true, 'message' => 'Access suspended.']);
});

/* ------------------------------ Course builder ------------------------------ */
route('GET', '/admin/course', function () {
    require_perm('course');
    $course = main_course();
    $mods = rows('SELECT m.*, (SELECT COUNT(*) FROM quiz_questions q WHERE q.module_id = m.id) AS question_count FROM modules m WHERE m.course_id = ? ORDER BY m.sort, m.id', [$course['id']]);
    foreach ($mods as &$m) {
        $m['id'] = (int)$m['id'];
        $m['lessons'] = rows('SELECT id, module_id, title, minutes, notes, video_url FROM lessons WHERE module_id = ? ORDER BY sort, id', [$m['id']]);
        foreach ($m['lessons'] as &$l) {
            $l['resources'] = rows('SELECT id, title, url FROM lesson_resources WHERE lesson_id = ? ORDER BY sort, id', [$l['id']]);
            $l['videos'] = lesson_videos((int)$l['id'], $l['video_url']);
        }
        unset($l);
        $m['videos'] = count(array_filter($m['lessons'], fn($l) => count($l['videos']) > 0));
        $m['question_count'] = (int)$m['question_count'];
    }
    json_out(['course' => $course, 'modules' => $mods]);
});

function clean_video_url(string $u): string
{
    $u = s($u, 500);
    if ($u === '') return '';
    if (!preg_match('#^https://#i', $u) || !filter_var($u, FILTER_VALIDATE_URL)) fail('Video URL must be a full https:// link.');
    return $u;
}

/** Replaces a lesson's video parts; returns the first URL for the legacy video_url column. */
function save_videos(int $lessonId, $vids, string $single = ''): string
{
    q('DELETE FROM lesson_videos WHERE lesson_id = ?', [$lessonId]);
    if (!is_array($vids) || !$vids) $vids = $single !== '' ? [['title' => 'Video', 'url' => $single]] : [];
    $i = 0;
    $first = '';
    foreach (array_slice($vids, 0, 40) as $v) {
        $url = clean_video_url((string)($v['url'] ?? ''));
        if ($url === '') continue;
        insert('lesson_videos', ['lesson_id' => $lessonId, 'title' => s($v['title'] ?? '', 160) ?: 'Part ' . ($i + 1), 'url' => $url, 'sort' => $i++]);
        if ($first === '') $first = $url;
    }
    return $first;
}

function save_resources(int $lessonId, $res): void
{
    q('DELETE FROM lesson_resources WHERE lesson_id = ?', [$lessonId]);
    if (!is_array($res)) return;
    $i = 0;
    foreach (array_slice($res, 0, 20) as $r) {
        $url = s($r['url'] ?? '', 500);
        if (!preg_match('#^(/uploads/|https://)#', $url)) continue;
        insert('lesson_resources', ['lesson_id' => $lessonId, 'title' => s($r['title'] ?? 'Download', 160) ?: 'Download', 'url' => $url, 'sort' => $i++]);
    }
}

route('POST', '/admin/modules', function () {
    $me = require_perm('course');
    $in = input();
    $course = main_course();
    $n = (int)val('SELECT COUNT(*) FROM modules WHERE course_id = ?', [$course['id']]) + 1;
    $title = s($in['title'] ?? '', 160);
    if ($title === '') fail('Title is required.');
    insert('modules', ['course_id' => $course['id'], 'num' => str_pad((string)$n, 2, '0', STR_PAD_LEFT), 'sort' => $n, 'title' => $title, 'tag' => s($in['tag'] ?? '', 40), 'icon' => 'book', 'summary' => s($in['summary'] ?? '', 1000)]);
    log_activity($me['id'], 'course.module_created', $title);
    json_out(['ok' => true], 201);
});

route('PUT', '/admin/modules/:id', function ($p) {
    $me = require_perm('course');
    $in = input();
    $title = s($in['title'] ?? '', 160);
    if ($title === '') fail('Title is required.');
    update('modules', ['title' => $title, 'tag' => s($in['tag'] ?? '', 40), 'summary' => s($in['summary'] ?? '', 1000)], 'id = ?', [(int)$p['id']]);
    log_activity($me['id'], 'course.module_updated', "#{$p['id']} $title");
    json_out(['ok' => true]);
});

route('GET', '/admin/modules/:id/quiz', function ($p) {
    require_perm('course');
    $qs = array_map(fn($q) => ['q' => $q['question'], 'options' => json_decode($q['options'], true), 'answer' => (int)$q['answer']], rows('SELECT * FROM quiz_questions WHERE module_id = ? ORDER BY sort, id', [(int)$p['id']]));
    json_out(['questions' => $qs]);
});

route('PUT', '/admin/modules/:id/quiz', function ($p) {
    $me = require_perm('course');
    $mid = (int)$p['id'];
    if (!val('SELECT 1 FROM modules WHERE id = ?', [$mid])) fail('Module not found.', 404);
    $qs = input()['questions'] ?? [];
    if (!is_array($qs) || count($qs) > 50) fail('Invalid questions.');
    $clean = [];
    foreach ($qs as $q) {
        $text = s($q['q'] ?? '', 500);
        $opts = array_values(array_filter(array_map(fn($o) => s($o, 300), (array)($q['options'] ?? [])), fn($o) => $o !== ''));
        $ans = (int)($q['answer'] ?? 0);
        if ($text === '' || count($opts) < 2) fail('Each question needs text and at least two options.');
        if ($ans < 0 || $ans >= count($opts)) fail("Choose a correct answer for: $text");
        $clean[] = [$text, $opts, $ans];
    }
    db()->beginTransaction();
    q('DELETE FROM quiz_questions WHERE module_id = ?', [$mid]);
    foreach ($clean as $i => [$t, $o, $a]) insert('quiz_questions', ['module_id' => $mid, 'sort' => $i, 'question' => $t, 'options' => json_encode($o, JSON_UNESCAPED_UNICODE), 'answer' => $a]);
    db()->commit();
    log_activity($me['id'], 'course.quiz_updated', "module #$mid (" . count($clean) . ' questions)');
    json_out(['ok' => true]);
});

route('POST', '/admin/lessons', function () {
    $me = require_perm('course');
    $in = input();
    $mid = (int)($in['module_id'] ?? 0);
    if (!val('SELECT 1 FROM modules WHERE id = ?', [$mid])) fail('Module not found.', 404);
    $title = s($in['title'] ?? '', 200);
    if ($title === '') fail('Title is required.');
    $id = insert('lessons', [
        'module_id' => $mid, 'sort' => (int)val('SELECT COALESCE(MAX(sort),0)+1 FROM lessons WHERE module_id = ?', [$mid]),
        'title' => $title, 'minutes' => max(1, min(600, (int)($in['minutes'] ?? 10))), 'notes' => s($in['notes'] ?? '', 20000), 'video_url' => '',
    ]);
    update('lessons', ['video_url' => save_videos($id, $in['videos'] ?? null, clean_video_url($in['video_url'] ?? ''))], 'id = ?', [$id]);
    save_resources($id, $in['resources'] ?? []);
    log_activity($me['id'], 'course.lesson_created', $title);
    json_out(['ok' => true, 'id' => $id], 201);
});

route('PUT', '/admin/lessons/:id', function ($p) {
    $me = require_perm('course');
    $in = input();
    $id = (int)$p['id'];
    if (!val('SELECT 1 FROM lessons WHERE id = ?', [$id])) fail('Lesson not found.', 404);
    $title = s($in['title'] ?? '', 200);
    if ($title === '') fail('Title is required.');
    $first = save_videos($id, $in['videos'] ?? null, clean_video_url($in['video_url'] ?? ''));
    update('lessons', ['title' => $title, 'minutes' => max(1, min(600, (int)($in['minutes'] ?? 10))), 'notes' => s($in['notes'] ?? '', 20000), 'video_url' => $first], 'id = ?', [$id]);
    save_resources($id, $in['resources'] ?? []);
    log_activity($me['id'], 'course.lesson_updated', "#$id $title");
    json_out(['ok' => true]);
});

route('DELETE', '/admin/lessons/:id', function ($p) {
    $me = require_perm('course');
    $id = (int)$p['id'];
    $t = val('SELECT title FROM lessons WHERE id = ?', [$id]);
    q('DELETE FROM lessons WHERE id = ?', [$id]); // cascades progress + resources
    log_activity($me['id'], 'course.lesson_deleted', "#$id $t");
    json_out(['ok' => true]);
});

route('POST', '/admin/upload', function () {
    $me = require_perm('course', 'products');
    if (!rate_limit('upload:' . $me['id'], 60, 3600)) fail('Upload limit reached. Try again later.', 429);
    $f = $_FILES['file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail('Upload failed. Files must be under 20 MB.');
    if ($f['size'] > 20 * 1024 * 1024) fail('File too large (max 20 MB).');
    $allowed = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!isset($allowed[$mime])) fail('Only PDF, PNG, JPG and WEBP files are allowed.');
    if ($mime !== 'application/pdf' && !@getimagesize($f['tmp_name'])) fail('That image could not be read.');
    $sub = date('Y/m');
    $dir = dirname(__DIR__, 2) . '/uploads/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) fail('Upload folder is not writable.', 500);
    $name = bin2hex(random_bytes(12)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) fail('Could not save the file.', 500);
    @chmod("$dir/$name", 0644);
    log_activity($me['id'], 'admin.upload', "$sub/$name ($mime)");
    json_out(['url' => "/uploads/$sub/$name"]);
});

/* ------------------------------ Orders ------------------------------ */
route('GET', '/admin/orders', function () {
    require_perm('orders');
    $where = ['1=1'];
    $params = [];
    if (($st = s($_GET['status'] ?? '', 30)) !== '') { $where[] = 'o.status = ?'; $params[] = $st; }
    if (($qq = s($_GET['q'] ?? '', 100)) !== '') {
        $where[] = '(o.number LIKE ? OR o.email LIKE ? OR CONCAT(o.first_name, " ", o.last_name) LIKE ?)';
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $qq) . '%';
        array_push($params, $like, $like, $like);
    }
    $list = rows('SELECT o.id, o.number, CONCAT(o.first_name, " ", o.last_name) AS customer_name, o.email, o.total, o.status, o.delivery_method, o.created_at,
        (SELECT SUM(qty) FROM order_items oi WHERE oi.order_id = o.id) AS item_count FROM orders o WHERE ' . implode(' AND ', $where) . ' ORDER BY o.id DESC LIMIT 500', $params);
    json_out(['orders' => $list]);
});

route('GET', '/admin/orders/:id', function ($p) {
    require_perm('orders');
    $o = row('SELECT *, CONCAT(first_name, " ", last_name) AS customer_name FROM orders WHERE id = ?', [(int)$p['id']]);
    if (!$o) fail('Order not found.', 404);
    json_out([
        'order' => $o,
        'items' => rows('SELECT * FROM order_items WHERE order_id = ?', [$o['id']]),
        'payments' => rows('SELECT p.*, ? AS order_number FROM payments p WHERE p.order_id = ? ORDER BY p.id DESC', [$o['number'], $o['id']]),
    ]);
});

route('PUT', '/admin/orders/:id', function ($p) {
    $me = require_perm('orders');
    $in = input();
    $o = row('SELECT * FROM orders WHERE id = ?', [(int)$p['id']]);
    if (!$o) fail('Order not found.', 404);
    $statuses = ['awaiting_payment', 'paid', 'processing', 'shipped', 'delivered', 'cancelled', 'refunded'];
    $status = in_array($in['status'] ?? '', $statuses, true) ? $in['status'] : $o['status'];
    if ($status === 'paid' && !$o['paid_at'] && !can($me, 'payments')) fail('Only finance can mark an order as paid. Record the payment under Payments.', 403);
    update('orders', ['status' => $status, 'tracking' => s($in['tracking'] ?? '', 120), 'admin_notes' => s($in['admin_notes'] ?? '', 2000)], 'id = ?', [$o['id']]);
    if ($status === 'paid' && !$o['paid_at']) {
        insert('payments', ['order_id' => $o['id'], 'provider' => 'manual', 'reference' => 'status-change', 'amount' => $o['total'], 'status' => 'success', 'created_at' => now(), 'recorded_by' => $me['id']]);
        mark_order_paid((int)$o['id'], $me['id'], 'status set by admin');
    } elseif ($status !== $o['status']) {
        $msg = ['processing' => 'Your order is being prepared.', 'shipped' => 'Your order is on its way.' . (!empty($in['tracking']) ? ' Tracking number: ' . s($in['tracking'], 120) . '.' : ''), 'delivered' => 'Your order has been delivered. Enjoy!', 'cancelled' => 'Your order has been cancelled. Please contact us if this is unexpected.', 'refunded' => 'Your order has been refunded.'][$status] ?? null;
        if ($msg) send_mail($o['email'], "Order update · {$o['number']}", email_html('Order update', '<p>Hi ' . e($o['first_name']) . ',</p><p>' . e($msg) . '</p><p>Order <b>' . e($o['number']) . '</b></p>'));
        if (in_array($status, ['cancelled', 'refunded'], true)) q('UPDATE enrolments SET status = "revoked" WHERE order_id = ? AND status <> "revoked"', [$o['id']]);
    }
    log_activity($me['id'], 'order.updated', "{$o['number']} {$o['status']} → $status");
    json_out(['ok' => true]);
});

/* ------------------------------ Payments ------------------------------ */
route('GET', '/admin/payments', function () {
    require_perm('payments');
    json_out([
        'paystack' => ['enabled' => paystack_enabled(), 'mode' => paystack_enabled() ? paystack_mode() : null],
        'payments' => rows('SELECT p.id, p.provider, p.reference, p.amount, p.status, p.created_at, o.number AS order_number FROM payments p JOIN orders o ON o.id = p.order_id ORDER BY p.id DESC LIMIT 500'),
    ]);
});

route('POST', '/admin/payments', function () {
    $me = require_perm('payments');
    $in = input();
    $o = row('SELECT * FROM orders WHERE number = ?', [s($in['order_number'] ?? '', 40)]);
    if (!$o) fail('No order with that number.');
    $amount = round((float)($in['amount'] ?? 0), 2);
    if ($amount <= 0) fail('Enter the amount received.');
    $method = in_array($in['method'] ?? '', ['eft', 'cash', 'card_machine'], true) ? $in['method'] : 'eft';
    insert('payments', ['order_id' => $o['id'], 'provider' => $method, 'reference' => s($in['reference'] ?? '', 100) ?: 'manual', 'amount' => $amount, 'status' => 'success', 'created_at' => now(), 'recorded_by' => $me['id']]);
    $paid = (float)val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE order_id = ? AND status = "success"', [$o['id']]);
    log_activity($me['id'], 'payment.recorded', "{$o['number']} R$amount ($method)");
    if ($paid + 0.001 >= (float)$o['total']) {
        mark_order_paid((int)$o['id'], $me['id'], "manual $method");
        json_out(['ok' => true, 'message' => "Payment recorded. Order {$o['number']} is paid and any course access is now active."]);
    }
    json_out(['ok' => true, 'message' => 'Part-payment recorded. R' . number_format((float)$o['total'] - $paid, 2) . ' still outstanding.']);
});

/* ------------------------------ Products ------------------------------ */
route('GET', '/admin/products', function () {
    require_perm('products');
    json_out(['products' => array_map('product_out', rows('SELECT * FROM products ORDER BY sort, id'))]);
});

function product_input(): array
{
    $in = input();
    $name = s($in['name'] ?? '', 160);
    if ($name === '') fail('Name is required.');
    $type = in_array($in['type'] ?? '', ['physical', 'course', 'external'], true) ? $in['type'] : 'physical';
    $price = ($in['price'] ?? '') === '' || $type === 'external' ? null : round((float)$in['price'], 2);
    if ($type !== 'external' && ($price === null || $price < 0)) fail('Enter a price.');
    $url = s($in['url'] ?? '', 500);
    if ($type === 'external' && !preg_match('#^https://#', $url)) fail('External products need an https:// link.');
    $image = s($in['image'] ?? '', 500);
    if ($image !== '' && !preg_match('#^(/images/|/uploads/|https://)#', $image)) fail('Invalid image path.');
    $features = array_slice(array_values(array_filter(array_map(fn($f) => s($f, 120), (array)($in['features'] ?? [])))), 0, 12);
    return [
        'name' => $name, 'category' => s($in['category'] ?? 'Accessories', 60), 'type' => $type, 'price' => $price,
        'stock' => ($in['stock'] ?? '') === '' || $in['stock'] === null ? null : max(0, (int)$in['stock']),
        'short' => s($in['short'] ?? '', 220), 'description' => s($in['description'] ?? '', 5000), 'features' => json_encode($features, JSON_UNESCAPED_UNICODE),
        'image' => $image ?: '/images/products/programme.webp', 'badge' => s($in['badge'] ?? '', 30), 'url' => $type === 'external' ? $url : '',
        'active' => empty($in['active']) ? 0 : 1, 'sample' => empty($in['sample']) ? 0 : 1,
    ];
}

route('POST', '/admin/products', function () {
    $me = require_perm('products');
    $d = product_input();
    $base = trim(preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($d['name'])), '-') ?: 'product';
    $slug = $base;
    for ($i = 2; val('SELECT 1 FROM products WHERE slug = ?', [$slug]); $i++) $slug = "$base-$i";
    $d['slug'] = $slug;
    $d['sort'] = (int)val('SELECT COALESCE(MAX(sort),0)+1 FROM products');
    insert('products', $d);
    log_activity($me['id'], 'product.created', $d['name']);
    json_out(['ok' => true], 201);
});

route('PUT', '/admin/products/:id', function ($p) {
    $me = require_perm('products');
    $id = (int)$p['id'];
    $old = row('SELECT * FROM products WHERE id = ?', [$id]);
    if (!$old) fail('Product not found.', 404);
    $d = product_input();
    if ($old['course_id']) $d['type'] = 'course'; // course products stay linked to their course
    update('products', $d, 'id = ?', [$id]);
    log_activity($me['id'], 'product.updated', $d['name'] . ($old['price'] != $d['price'] ? " price {$old['price']} → {$d['price']}" : ''));
    json_out(['ok' => true]);
});

/* ------------------------------ Messages ------------------------------ */
route('GET', '/admin/messages', function () {
    require_perm('messages');
    json_out(['messages' => rows('SELECT id, name, email, phone, topic, message, created_at, read_at FROM messages ORDER BY id DESC LIMIT 300')]);
});

route('POST', '/admin/messages/:id/read', function ($p) {
    $me = require_perm('messages');
    q('UPDATE messages SET read_at = ? WHERE id = ?', [now(), (int)$p['id']]);
    log_activity($me['id'], 'message.read', "#{$p['id']}");
    json_out(['ok' => true]);
});

/* ------------------------------ Staff ------------------------------ */
route('GET', '/admin/users', function () {
    require_perm('users');
    json_out(['users' => array_map(fn($u) => $u + ['id' => (int)$u['id']], rows('SELECT id, first_name, last_name, email, role, status, last_login_at FROM users WHERE role <> "student" ORDER BY id'))]);
});

function staff_role(array $me, string $role): string
{
    if (!array_key_exists($role, ROLES) || $role === 'student') fail('Choose a valid role.');
    if ($role === 'super_admin' && $me['role'] !== 'super_admin') fail('Only a super admin can create super admins.', 403);
    return $role;
}

route('POST', '/admin/users', function () {
    $me = require_perm('users');
    $in = input();
    $email = mb_strtolower(s($in['email'] ?? '', 190));
    if (!valid_email($email)) fail('Enter a valid email.');
    if (val('SELECT 1 FROM users WHERE email = ?', [$email])) fail('A user with that email already exists.');
    if ($err = password_ok((string)($in['password'] ?? ''))) fail($err);
    $role = staff_role($me, (string)($in['role'] ?? ''));
    $id = insert('users', ['role' => $role, 'first_name' => s($in['first_name'] ?? '', 80), 'last_name' => s($in['last_name'] ?? '', 80), 'email' => $email, 'phone' => '', 'password_hash' => hash_password((string)$in['password']), 'status' => 'active', 'nudges' => 0, 'created_at' => now()]);
    log_activity($me['id'], 'staff.created', "$email as $role");
    send_mail($email, 'Your TCA admin account', email_html('Your admin account is ready', '<p>Hi ' . e($in['first_name'] ?? '') . ',</p><p>An admin account (' . e($role) . ') has been created for you. Your temporary password will be shared with you separately. Please change it after your first login.</p>', 'Log in', app_url('/login?next=/admin')));
    json_out(['ok' => true, 'id' => $id], 201);
});

route('PUT', '/admin/users/:id', function ($p) {
    $me = require_perm('users');
    $id = (int)$p['id'];
    if ($id === $me['id']) fail('You cannot change your own role or status.');
    $u = row('SELECT * FROM users WHERE id = ? AND role <> "student"', [$id]);
    if (!$u) fail('Staff member not found.', 404);
    if ($u['role'] === 'super_admin' && $me['role'] !== 'super_admin') fail('Only a super admin can edit a super admin.', 403);
    $in = input();
    $d = ['first_name' => s($in['first_name'] ?? $u['first_name'], 80), 'last_name' => s($in['last_name'] ?? $u['last_name'], 80), 'role' => staff_role($me, (string)($in['role'] ?? $u['role'])), 'status' => ($in['status'] ?? 'active') === 'suspended' ? 'suspended' : 'active'];
    if (!empty($in['password'])) {
        if ($err = password_ok((string)$in['password'])) fail($err);
        $d['password_hash'] = hash_password((string)$in['password']);
    }
    update('users', $d, 'id = ?', [$id]);
    log_activity($me['id'], 'staff.updated', "{$u['email']} role {$u['role']} → {$d['role']}, {$d['status']}" . (!empty($in['password']) ? ', password reset' : ''));
    json_out(['ok' => true]);
});

/* ------------------------------ Activity ------------------------------ */
route('GET', '/admin/activity', function () {
    require_perm('activity');
    $qq = s($_GET['q'] ?? '', 100);
    $params = [];
    $where = '1=1';
    if ($qq !== '') {
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $qq) . '%';
        $where = '(a.action LIKE ? OR a.details LIKE ? OR CONCAT(u.first_name, " ", u.last_name) LIKE ?)';
        $params = [$like, $like, $like];
    }
    json_out(['activity' => rows("SELECT a.id, a.action, a.details, a.ip, a.created_at, CONCAT(u.first_name, ' ', u.last_name) AS user_name FROM activity_log a LEFT JOIN users u ON u.id = a.user_id WHERE $where ORDER BY a.id DESC LIMIT 300", $params)]);
});

/* ------------------------------ Settings ------------------------------ */
const SETTING_KEYS = ['shipping_flat', 'free_shipping_over', 'collection_enabled', 'nudge_days_1', 'nudge_days_2', 'nudge_days_3', 'unpaid_reminder_days', 'pass_mark'];

route('GET', '/admin/settings', function () {
    require_perm('settings');
    $out = [];
    foreach (SETTING_KEYS as $k) $out[$k] = setting($k);
    json_out([
        'settings' => $out,
        'status' => [
            'paystack' => paystack_enabled(),
            'mail' => (bool)config('mail.from_email'),
            'mail_from' => (string)config('mail.from_email'),
            'cron' => (bool)setting('cron_last_run'),
            'cron_last_run' => setting('cron_last_run'),
        ],
    ]);
});

route('PUT', '/admin/settings', function () {
    $me = require_perm('settings');
    $in = input();
    foreach (SETTING_KEYS as $k) {
        if (!array_key_exists($k, $in)) continue;
        $v = $k === 'collection_enabled' ? (empty($in[$k]) ? '0' : '1') : (string)max(0, (int)$in[$k]);
        if ($k === 'pass_mark') $v = (string)max(1, min(100, (int)$v));
        q('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
    }
    log_activity($me['id'], 'settings.updated');
    json_out(['ok' => true]);
});

route('POST', '/admin/nudges/run', function () {
    $me = require_perm('settings');
    require_once dirname(__DIR__) . '/cron/nudges_lib.php';
    $n = run_nudges();
    log_activity($me['id'], 'nudges.run_manual', "$n sent");
    json_out(['ok' => true, 'message' => "Nudge run complete: $n email(s) sent."]);
});
