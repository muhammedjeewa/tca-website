<?php
declare(strict_types=1);

/** "Introduction" for module 00, otherwise "Module 3". */
function module_label($num): string
{
    return (int)$num === 0 ? 'Introduction' : 'Module ' . (int)$num;
}

function pass_mark(): int
{
    return max(1, min(100, (int)setting('pass_mark', 70)));
}

function course_by_slug(string $slug): ?array
{
    return row('SELECT * FROM courses WHERE slug = ? AND active = 1', [$slug]);
}

function enrolment_for(int $userId, int $courseId): ?array
{
    $sql = 'SELECT e.*, o.number AS order_number FROM enrolments e LEFT JOIN orders o ON o.id = e.order_id WHERE e.user_id = ? AND e.course_id = ? ORDER BY e.id DESC LIMIT 1';
    $e = row($sql, [$userId, $courseId]);
    // Preview accounts get an active enrolment automatically (no payment needed).
    if ((!$e || $e['status'] !== 'active') && unlock_all_user($userId)) {
        if ($e) q('UPDATE enrolments SET status = "active", activated_at = COALESCE(activated_at, ?) WHERE id = ?', [now(), $e['id']]);
        else insert('enrolments', ['user_id' => $userId, 'course_id' => $courseId, 'order_id' => null, 'status' => 'active', 'created_at' => now(), 'activated_at' => now()]);
        $e = row($sql, [$userId, $courseId]);
    }
    return $e;
}

function has_access(?array $enr): bool
{
    return $enr && $enr['status'] === 'active';
}

/**
 * Preview logins the academy asked for. Each is created on its first login with the password
 * the academy chose (stored only as a hash) and gets the whole course unlocked.
 * They can change the password under Profile.
 */
const PREVIEW_ACCOUNTS = [
    'mvlavour@gmail.com' => ['Preview', 'Student', '$2y$10$61.a4j8ArctBCfkq0zWl8unL4UpZdYaGvIjPB7G7g.YU.znRMGomO'],
    'mohamedloonat@gmail.com' => ['Preview', 'Student', '$2y$10$61.a4j8ArctBCfkq0zWl8unL4UpZdYaGvIjPB7G7g.YU.znRMGomO'],
];

function ensure_preview_account(string $email): void
{
    $acc = PREVIEW_ACCOUNTS[$email] ?? null;
    if (!$acc || val('SELECT id FROM users WHERE email = ?', [$email])) return;
    insert('users', ['role' => 'student', 'first_name' => $acc[0], 'last_name' => $acc[1], 'email' => $email, 'phone' => '', 'password_hash' => $acc[2], 'status' => 'active', 'nudges' => 0, 'created_at' => now()]);
}

/**
 * Preview accounts see every module unlocked (for the academy to review the whole course).
 * Listed by email in the `unlock_all_emails` setting (comma separated); the demo student is included by default.
 */
function unlock_all_user(int $userId): bool
{
    static $cache = [];
    if (isset($cache[$userId])) return $cache[$userId];
    $list = array_filter(array_map(fn($e) => mb_strtolower(trim($e)), explode(',', (string)setting('unlock_all_emails', 'demo.student@thecuppingacademy.co.za,muhammed@jeeniusmarketing.com,mvlavour@gmail.com,mohamedloonat@gmail.com'))));
    $email = mb_strtolower((string)val('SELECT email FROM users WHERE id = ?', [$userId]));
    return $cache[$userId] = $email !== '' && in_array($email, $list, true);
}

/**
 * Full progress picture for one student in one course.
 * A module unlocks when every lesson of the previous module is complete AND its quiz is passed.
 */
function course_state(int $userId, int $courseId): array
{
    $mods = rows('SELECT id, num, title, tag, icon, summary FROM modules WHERE course_id = ? ORDER BY sort, id', [$courseId]);
    $lessons = rows('SELECT l.id, l.module_id, l.title, l.minutes, (l.video_url <> "") AS has_video FROM lessons l JOIN modules m ON m.id = l.module_id WHERE m.course_id = ? ORDER BY l.sort, l.id', [$courseId]);
    $done = [];
    foreach (rows('SELECT lp.lesson_id FROM lesson_progress lp JOIN lessons l ON l.id = lp.lesson_id JOIN modules m ON m.id = l.module_id WHERE lp.user_id = ? AND m.course_id = ?', [$userId, $courseId]) as $r) $done[(int)$r['lesson_id']] = true;
    $best = [];
    foreach (rows('SELECT module_id, MAX(score) AS best, MAX(passed) AS passed, COUNT(*) AS attempts FROM quiz_attempts WHERE user_id = ? GROUP BY module_id', [$userId]) as $r) $best[(int)$r['module_id']] = $r;
    $qcount = [];
    foreach (rows('SELECT q.module_id, COUNT(*) n FROM quiz_questions q JOIN modules m ON m.id = q.module_id WHERE m.course_id = ? GROUP BY q.module_id', [$courseId]) as $r) $qcount[(int)$r['module_id']] = (int)$r['n'];

    $byMod = [];
    foreach ($lessons as $l) {
        $l['id'] = (int)$l['id'];
        $l['minutes'] = (int)$l['minutes'];
        $l['completed'] = isset($done[$l['id']]);
        $l['has_video'] = (bool)$l['has_video'];
        $byMod[(int)$l['module_id']][] = $l;
    }

    $out = [];
    $prevComplete = true;
    $openAll = unlock_all_user($userId);
    $totalL = 0; $doneL = 0; $minutesDone = 0; $modsDone = 0; $scores = [];
    $next = null;
    foreach ($mods as $m) {
        $id = (int)$m['id'];
        $ls = $byMod[$id] ?? [];
        $ld = count(array_filter($ls, fn($l) => $l['completed']));
        $hasQuiz = ($qcount[$id] ?? 0) > 0;
        $passed = $hasQuiz ? !empty($best[$id]['passed']) : true;
        $unlocked = $prevComplete || $openAll;
        $complete = $ld === count($ls) && $passed;
        $bestScore = isset($best[$id]) ? (int)$best[$id]['best'] : null;
        if ($bestScore !== null) $scores[] = $bestScore;
        $units = count($ls) + ($hasQuiz ? 1 : 0);
        $unitsDone = $ld + ($hasQuiz && $passed ? 1 : 0);
        $out[] = [
            'id' => $id, 'num' => $m['num'], 'title' => $m['title'], 'tag' => $m['tag'], 'icon' => $m['icon'], 'summary' => $m['summary'],
            'lessons' => $ls, 'lesson_count' => count($ls), 'lessons_done' => $ld,
            'first_lesson_id' => $ls[0]['id'] ?? null,
            'has_quiz' => $hasQuiz, 'quiz_passed' => $hasQuiz && $passed, 'best_score' => $bestScore,
            'attempts' => (int)($best[$id]['attempts'] ?? 0),
            'unlocked' => $unlocked, 'completed' => $complete,
            'progress' => $units ? (int)round($unitsDone / $units * 100) : 0,
        ];
        if ($unlocked && !$complete && $next === null) {
            $firstOpen = null;
            foreach ($ls as $l) if (!$l['completed']) { $firstOpen = $l; break; }
            $next = $firstOpen
                ? ['module_num' => $m['num'], 'module_id' => $id, 'lesson_id' => $firstOpen['id'], 'title' => $firstOpen['title']]
                : ['module_num' => $m['num'], 'module_id' => $id, 'lesson_id' => null, 'title' => 'Knowledge check'];
        }
        $totalL += $units; $doneL += $unitsDone;
        foreach ($ls as $l) if ($l['completed']) $minutesDone += $l['minutes'];
        if ($complete) $modsDone++;
        $prevComplete = $complete;
    }
    return [
        'modules' => $out,
        'summary' => [
            'progress' => $totalL ? (int)round($doneL / $totalL * 100) : 0,
            'total_lessons' => count($lessons),
            'completed_lessons' => count(array_filter($lessons, fn($l) => isset($done[(int)$l['id']]))),
            'completed_modules' => $modsDone,
            'module_count' => count($mods),
            'minutes_done' => $minutesDone,
            'avg_score' => $scores ? (int)round(array_sum($scores) / count($scores)) : null,
            'next' => $next,
            'complete' => $modsDone === count($mods) && count($mods) > 0,
        ],
    ];
}

function streak_days(int $userId): int
{
    $days = array_column(rows('SELECT DISTINCT DATE(completed_at) d FROM lesson_progress WHERE user_id = ? ORDER BY d DESC LIMIT 60', [$userId]), 'd');
    $streak = 0;
    $cursor = new DateTime('today');
    if ($days && $days[0] !== $cursor->format('Y-m-d')) $cursor->modify('-1 day');
    foreach ($days as $d) {
        if ($d === $cursor->format('Y-m-d')) { $streak++; $cursor->modify('-1 day'); } else break;
    }
    return $streak;
}

/** After a lesson or quiz: send module / course milestones once. */
function check_milestones(int $userId, int $courseId, int $moduleId): void
{
    $st = course_state($userId, $courseId);
    foreach ($st['modules'] as $m) {
        if ($m['id'] !== $moduleId || !$m['completed']) continue;
        $type = 'milestone_module_' . $moduleId;
        if (!val('SELECT 1 FROM notifications WHERE user_id = ? AND type = ?', [$userId, $type])) {
            $next = $st['summary']['next'];
            notify($userId, $type, module_label($m['num']) . " complete!",
                "Brilliant work. You have completed " . module_label($m['num']) . ": {$m['title']}" . ($m['best_score'] !== null ? " with a best quiz score of {$m['best_score']}%." : '.') .
                ($next ? " Next up: " . module_label($next['module_num']) . ". Keep the momentum going." : ''),
                'Continue learning', '/portal');
            log_activity($userId, 'module.completed', module_label($m['num']));
        }
    }
    if ($st['summary']['complete']) {
        $enr = enrolment_for($userId, $courseId);
        if ($enr && !$enr['completed_at']) {
            update('enrolments', ['completed_at' => now()], 'id = ?', [$enr['id']]);
            notify($userId, 'milestone_course', 'You did it! Programme complete',
                'Congratulations on completing every module of the Cupping Therapy Practitioner Programme. Your record of completion is ready in the portal. Remember to confirm any practical assessment, insurance and registration requirements before offering client services.',
                'View my record', '/portal/certificate');
            log_activity($userId, 'course.completed', (string)$courseId);
        }
    }
}

function order_number(): string
{
    do {
        $n = 'TCA-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
    } while (val('SELECT 1 FROM orders WHERE number = ?', [$n]));
    return $n;
}

/**
 * Creates an order from [slug => qty]. Prices always come from the database.
 * $expectedTotal is what the shopper saw; if the launch price ran out meanwhile, they are asked to check first.
 * $customer: first_name,last_name,email,phone · $delivery: method,street,unit,suburb,city,province,postal_code
 */
function create_order(array $items, array $customer, array $delivery, string $notes = '', ?int $userId = null, ?float $expectedTotal = null): array
{
    if (!$items) fail('Your cart is empty.');
    $lines = [];
    $subtotal = 0.0;
    $physical = false;
    ksort($items); // same lock order for every order
    db()->beginTransaction();
    try {
        foreach ($items as $slug => $qty) {
            // Locked until the order is saved, so two people can't both get the last launch-price unit
            $p = row('SELECT * FROM products WHERE slug = ? AND active = 1 FOR UPDATE', [$slug]);
            if (!$p || $p['type'] === 'external' || $p['price'] === null) fail('One of the items in your cart is no longer available.');
            $qty = max(1, min(99, (int)$qty));
            if ($p['stock'] !== null && (int)$p['stock'] < $qty) fail("Only {$p['stock']} of {$p['name']} left in stock.");
            foreach (price_parts($p, $qty) as [$n, $unit]) {
                $lines[] = ['p' => $p, 'qty' => $n, 'unit' => $unit];
                $subtotal += $unit * $n;
            }
            if ($p['type'] === 'physical') $physical = true;
        }
        $method = $physical ? (($delivery['method'] ?? 'courier') === 'collect' && setting('collection_enabled', '1') === '1' ? 'collect' : 'courier') : 'digital';
        if ($method === 'courier') {
            foreach (['street', 'suburb', 'city', 'province', 'postal_code'] as $k) if (($delivery[$k] ?? '') === '') fail('Please complete your delivery address.');
            if (!preg_match('/^\d{4}$/', $delivery['postal_code'])) fail('Postal code must be 4 digits.');
        }
        $shipping = $method === 'courier' ? ($subtotal >= (float)setting('free_shipping_over', 1500) ? 0.0 : (float)setting('shipping_flat', 120)) : 0.0;
        $total = round($subtotal + $shipping, 2);
        if ($expectedTotal !== null && abs($expectedTotal - $total) > 0.01) {
            fail('The price has just changed: your total is now R' . number_format($total, 2) . '. Refresh the page to see the new price, then place your order.', 409);
        }

        $number = order_number();
        $id = insert('orders', [
            'number' => $number, 'user_id' => $userId,
            'first_name' => $customer['first_name'], 'last_name' => $customer['last_name'],
            'email' => $customer['email'], 'phone' => $customer['phone'] ?? '',
            'delivery_method' => $method,
            'street' => $method === 'courier' ? $delivery['street'] : '', 'unit' => $method === 'courier' ? ($delivery['unit'] ?? '') : '',
            'suburb' => $method === 'courier' ? $delivery['suburb'] : '', 'city' => $method === 'courier' ? $delivery['city'] : '',
            'province' => $method === 'courier' ? $delivery['province'] : '', 'postal_code' => $method === 'courier' ? $delivery['postal_code'] : '',
            'notes' => $notes, 'subtotal' => $subtotal, 'shipping' => $shipping, 'total' => $total,
            'status' => 'awaiting_payment', 'created_at' => now(),
        ]);
        foreach ($lines as $l) {
            insert('order_items', ['order_id' => $id, 'product_id' => $l['p']['id'], 'name' => $l['p']['name'], 'unit_price' => $l['unit'], 'qty' => $l['qty']]);
            if ($l['p']['stock'] !== null) q('UPDATE products SET stock = stock - ? WHERE id = ?', [$l['qty'], $l['p']['id']]);
        }
        db()->commit();
    } catch (Throwable $ex) {
        db()->rollBack();
        throw $ex;
    }
    return row('SELECT * FROM orders WHERE id = ?', [$id]);
}

function order_email(array $order, string $intro): string
{
    $items = rows('SELECT name, qty, unit_price FROM order_items WHERE order_id = ?', [$order['id']]);
    $rowsHtml = '';
    foreach ($items as $i) $rowsHtml .= '<tr><td style="padding:6px 0">' . (int)$i['qty'] . ' × ' . e($i['name']) . '</td><td align="right">R' . number_format($i['unit_price'] * $i['qty'], 2) . '</td></tr>';
    $rowsHtml .= '<tr><td style="padding:6px 0">Delivery</td><td align="right">R' . number_format((float)$order['shipping'], 2) . '</td></tr>';
    $rowsHtml .= '<tr><td style="padding:10px 0;border-top:1px solid #e3e8f2"><b>Total</b></td><td align="right" style="border-top:1px solid #e3e8f2"><b>R' . number_format((float)$order['total'], 2) . '</b></td></tr>';
    return '<p>' . $intro . '</p><p><b>Order ' . e($order['number']) . '</b></p><table width="100%" style="font-size:14px">' . $rowsHtml . '</table>';
}

/** Marks an order paid, activates linked enrolments and notifies everyone. Idempotent. */
function mark_order_paid(int $orderId, ?int $byUserId, string $note = ''): void
{
    $o = row('SELECT * FROM orders WHERE id = ?', [$orderId]);
    if (!$o) return;
    // The admin order screen sets the status to paid just before calling this, so check paid_at too
    if (!$o['paid_at'] || in_array($o['status'], ['awaiting_payment', 'cancelled'], true)) {
        $hasPhysical = (bool)val('SELECT 1 FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? AND p.type = "physical"', [$orderId]);
        update('orders', ['status' => $hasPhysical ? 'paid' : 'delivered', 'paid_at' => now()], 'id = ?', [$orderId]);
        log_activity($byUserId, 'order.paid', $o['number'] . ($note ? " · $note" : ''));
        $library = order_has_library($orderId) ? app_url(library_path($o['number'])) : null;
        // Kept on the order so staff can resend it from the admin
        if ($library) update('orders', ['admin_notes' => trim($o['admin_notes'] . "\nDigital library link: $library")], 'id = ?', [$orderId]);
        send_mail($o['email'], "Payment received · {$o['number']}", email_html('Payment received',
            order_email($o, 'Hi ' . e($o['first_name']) . ', thank you! We have received your payment.') . ($library ? '<p>Your digital library is ready. Use the button below to download it, and keep this email so you can come back to it.</p>' : ''),
            $library ? 'Open my digital library' : 'Visit The Cupping Academy', $library ?? app_url('/')));
    }
    foreach (rows('SELECT id FROM enrolments WHERE order_id = ? AND status = "pending_payment"', [$orderId]) as $en) {
        activate_enrolment((int)$en['id'], $byUserId);
    }
}

function activate_enrolment(int $enrolmentId, ?int $byUserId): void
{
    $en = row('SELECT * FROM enrolments WHERE id = ?', [$enrolmentId]);
    if (!$en || $en['status'] === 'active') return;
    update('enrolments', ['status' => 'active', 'activated_at' => $en['activated_at'] ?: now()], 'id = ?', [$enrolmentId]);
    log_activity($byUserId, 'enrolment.activated', "enrolment #{$enrolmentId} user #{$en['user_id']}");
    if (!$en['activated_at']) {
        notify((int)$en['user_id'], 'enrolment_active', 'Your access is unlocked. Welcome to the programme!',
            "Payment confirmed. Module 01 is now open in your student portal. Work through the lessons, pass the knowledge check, and each new module will unlock. Tip: 20 focused minutes a day is a great rhythm.",
            'Start Module 01', '/portal', true);
    }
}

/** Creates (or returns) the student's enrolment with its order. */
function enrol_user(array $u, array $course, bool $markPaid = false, ?int $byUserId = null): array
{
    $existing = enrolment_for($u['id'], (int)$course['id']);
    if ($existing && in_array($existing['status'], ['active', 'pending_payment'], true)) return $existing;
    $product = row('SELECT slug FROM products WHERE course_id = ? AND active = 1 ORDER BY id LIMIT 1', [$course['id']]);
    if (!$product) fail('This course is not available for enrolment right now.');
    $order = create_order([$product['slug'] => 1], ['first_name' => $u['first_name'], 'last_name' => $u['last_name'], 'email' => $u['email'], 'phone' => $u['phone'] ?? ''], ['method' => 'digital'], '', $u['id']);
    $eid = insert('enrolments', ['user_id' => $u['id'], 'course_id' => $course['id'], 'order_id' => $order['id'], 'status' => 'pending_payment', 'created_at' => now()]);
    log_activity($byUserId ?? $u['id'], 'enrolment.created', "{$course['title']} · {$order['number']}");
    if ($markPaid) {
        insert('payments', ['order_id' => $order['id'], 'provider' => 'manual', 'reference' => 'admin-enrol', 'amount' => $order['total'], 'status' => 'success', 'created_at' => now(), 'recorded_by' => $byUserId]);
        mark_order_paid((int)$order['id'], $byUserId, 'manual enrolment');
    } else {
        notify($u['id'], 'enrolment_pending', 'Your enrolment is reserved',
            "Thank you for enrolling in the {$course['title']}. Your order number is {$order['number']} (R" . number_format((float)$order['total'], 2) . "). " .
            (paystack_enabled() ? 'Complete your payment to unlock your course.' : 'The academy will contact you with secure payment details and unlock your course as soon as payment is confirmed.'),
            'Open my portal', '/portal', true);
        notify_admin("New enrolment · {$order['number']}", '<p>' . e($u['first_name'] . ' ' . $u['last_name']) . ' (' . e($u['email']) . ') enrolled in ' . e($course['title']) . '. Awaiting payment.</p>');
    }
    return enrolment_for($u['id'], (int)$course['id']);
}

/**
 * Every video in a lesson's module, in order, labelled "Module 1 - Video 3" and tagged with its lesson,
 * so a student can see and play the whole module's videos from any lesson.
 */
function module_videos(array $l): array
{
    $label = module_label($l['module_num']);
    $out = [];
    $n = 0;
    foreach (rows('SELECT id, title, video_url FROM lessons WHERE module_id = ? ORDER BY sort, id', [$l['module_id']]) as $les) {
        foreach (lesson_videos((int)$les['id'], (string)$les['video_url']) as $v) {
            $n++;
            $out[] = ['id' => (int)$v['id'], 'title' => $label . ' - Video ' . $n, 'url' => $v['url'], 'lesson_id' => (int)$les['id'], 'lesson_title' => $les['title']];
        }
    }
    return $out;
}

/** The lesson's own videos, with their module-wide labels. */
function numbered_videos(array $l): array
{
    return array_values(array_filter(module_videos($l), fn($v) => $v['lesson_id'] === (int)$l['id']));
}

/** All video parts of a lesson; falls back to the single legacy video_url. */
function lesson_videos(int $lessonId, string $legacy = ''): array
{
    $v = rows('SELECT id, title, url FROM lesson_videos WHERE lesson_id = ? ORDER BY sort, id', [$lessonId]);
    if (!$v && $legacy !== '') $v = [['id' => 0, 'title' => 'Video', 'url' => $legacy]];
    return $v;
}
