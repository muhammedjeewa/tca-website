<?php
declare(strict_types=1);

function product_out(array $p): array
{
    return [
        'id' => (int)$p['id'], 'slug' => $p['slug'], 'name' => $p['name'], 'category' => $p['category'], 'type' => $p['type'],
        'price' => $p['price'] === null ? null : (float)$p['price'], 'stock' => $p['stock'] === null ? null : (int)$p['stock'],
        'short' => $p['short'], 'description' => $p['description'], 'features' => json_decode($p['features'] ?: '[]', true) ?: [],
        'image' => $p['image'], 'badge' => $p['badge'], 'url' => $p['url'], 'active' => (int)$p['active'],
        'sample' => (bool)$p['sample'], 'digital' => $p['type'] !== 'physical',
    ];
}

route('GET', '/health', function () {
    $dbOk = true;
    try { val('SELECT 1'); } catch (Throwable $e) { $dbOk = false; }
    json_out(['ok' => $dbOk, 'db' => $dbOk, 'payments' => paystack_enabled() ? 'paystack' : 'manual']);
});

route('GET', '/products', function () {
    header('Cache-Control: no-cache'); // the launch price can change with any order
    $list = array_map('product_public', rows('SELECT * FROM products WHERE active = 1 AND category <> "exam" ORDER BY sort, id'));
    json_out([
        'products' => $list,
        'settings' => [
            'shipping_flat' => (float)setting('shipping_flat', 120),
            'free_shipping_over' => (float)setting('free_shipping_over', 1500),
            'collection_enabled' => setting('collection_enabled', '1') === '1',
            'online_payments' => paystack_enabled(),
        ],
    ]);
});

route('POST', '/orders', function () {
    $in = input();
    if (!empty($in['website'])) fail('Order could not be placed.');
    if (!rate_limit('order:' . client_ip(), 12, 3600)) fail('Too many orders from your network. Please WhatsApp the academy.', 429);
    $c = $in['customer'] ?? [];
    $d = $in['delivery'] ?? [];
    $customer = [
        'first_name' => s($c['first_name'] ?? '', 80), 'last_name' => s($c['last_name'] ?? '', 80),
        'email' => mb_strtolower(s($c['email'] ?? '', 190)), 'phone' => s($c['phone'] ?? '', 30),
    ];
    if ($customer['first_name'] === '' || $customer['last_name'] === '') fail('Please enter your name.');
    if (!valid_email($customer['email'])) fail('Please enter a valid email address.');
    if (!preg_match('/^(\+27|0)[\d ]{9,12}$/', str_replace(['(', ')', '-'], '', $customer['phone']))) fail('Please enter a valid South African phone number.');
    $delivery = ['method' => s($d['method'] ?? 'courier', 20)];
    foreach (['street' => 160, 'unit' => 120, 'suburb' => 80, 'city' => 80, 'province' => 40, 'postal_code' => 4] as $k => $max) $delivery[$k] = s($d[$k] ?? '', $max);
    $items = [];
    foreach (($in['items'] ?? []) as $it) {
        $slug = s($it['slug'] ?? '', 120);
        if ($slug !== '') $items[$slug] = ($items[$slug] ?? 0) + (int)($it['qty'] ?? 1);
    }
    if (count($items) > 30) fail('Too many items.');
    $u = current_user();
    $order = create_order($items, $customer, $delivery, s($in['notes'] ?? '', 1000), $u['id'] ?? null, is_numeric($in['expected_total'] ?? null) ? (float)$in['expected_total'] : null);

    // A logged-in student buying the programme for themselves gets a pending enrolment linked to this order
    if ($u && $u['role'] === 'student') {
        foreach (rows('SELECT p.course_id FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? AND p.course_id IS NOT NULL', [$order['id']]) as $r) {
            if (!enrolment_for($u['id'], (int)$r['course_id'])) {
                insert('enrolments', ['user_id' => $u['id'], 'course_id' => $r['course_id'], 'order_id' => $order['id'], 'status' => 'pending_payment', 'created_at' => now()]);
            }
        }
    }
    log_activity($u['id'] ?? null, 'order.created', "{$order['number']} R{$order['total']}");
    $paymentUrl = null;
    try {
        $paymentUrl = paystack_init_order($order);
    } catch (Throwable $ex) {
        error_log('paystack init: ' . $ex->getMessage());
    }
    send_mail($customer['email'], "Order received · {$order['number']}", email_html('Thank you for your order',
        order_email($order, 'Hi ' . e($customer['first_name']) . ', we have received your order.') .
        ($paymentUrl ? '' : '<p>Online card payment is being connected. The academy will contact you shortly with secure payment details.</p>')));
    notify_admin("New order · {$order['number']}", order_email($order, 'New order from ' . e($customer['first_name'] . ' ' . $customer['last_name']) . ' (' . e($customer['email']) . ', ' . e($customer['phone']) . ').'));
    json_out(['order' => ['number' => $order['number'], 'total' => (float)$order['total']], 'payment_url' => $paymentUrl], 201);
});

route('POST', '/contact', function () {
    $in = input();
    if (!empty($in['website'])) json_out(['ok' => true]); // silently drop bots
    if (!rate_limit('contact:' . client_ip(), 6, 3600)) fail('Too many messages. Please WhatsApp the academy.', 429);
    $name = s($in['name'] ?? '', 120);
    $email = mb_strtolower(s($in['email'] ?? '', 190));
    $msg = s($in['message'] ?? '', 3000);
    if ($name === '' || !valid_email($email) || mb_strlen($msg) < 10) fail('Please add your name, a valid email and a message.');
    insert('messages', [
        'name' => $name, 'email' => $email, 'phone' => s($in['phone'] ?? '', 30), 'topic' => s($in['topic'] ?? 'General', 80),
        'message' => $msg, 'ip' => client_ip(), 'created_at' => now(),
    ]);
    // Building Your Practice: marketing enquiries also go straight to Jeenius Marketing
    if (str_starts_with(s($in['topic'] ?? '', 80), 'Jeenius Marketing')) {
        $jm = (string)setting('marketing_enquiry_email', 'muhammed@jeeniusmarketing.com');
        if (valid_email($jm)) send_mail($jm, 'TCA student: practice marketing enquiry', email_html('Practice marketing enquiry', '<p><b>' . e($name) . '</b> (' . e($email) . ', ' . e($in['phone'] ?? '') . ')</p><p>' . nl2br(e($msg)) . '</p>'));
    }
    notify_admin('New enquiry: ' . s($in['topic'] ?? 'General', 80), '<p><b>' . e($name) . '</b> (' . e($email) . ', ' . e($in['phone'] ?? '') . ')</p><p>' . nl2br(e($msg)) . '</p>');
    json_out(['ok' => true], 201);
});

/* ---------------- Paystack (webhook + browser callback) ---------------- */
route('POST', '/payments/paystack/webhook', function () {
    if (!paystack_enabled()) fail('Payments not configured.', 503);
    $raw = file_get_contents('php://input', false, null, 0, 512 * 1024) ?: '';
    $sig = $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '';
    if (!$sig || !hash_equals(hash_hmac('sha512', $raw, (string)config('paystack.secret_key')), $sig)) fail('Invalid signature.', 401);
    $evt = json_decode($raw, true);
    if (($evt['event'] ?? '') === 'charge.success' && !empty($evt['data']['reference'])) {
        paystack_settle((string)$evt['data']['reference']); // re-verifies with Paystack API
    }
    json_out(['ok' => true]);
});

route('GET', '/payments/paystack/callback', function () {
    $ref = s($_GET['reference'] ?? $_GET['trxref'] ?? '', 100);
    $order = null;
    if ($ref && paystack_enabled()) {
        try {
            $order = paystack_settle($ref);
        } catch (Throwable $ex) {
            error_log('paystack callback: ' . $ex->getMessage());
        }
    }
    $dest = '/portal';
    if ($order && !val('SELECT 1 FROM enrolments WHERE order_id = ?', [$order['id']])) $dest = '/order/' . rawurlencode($order['number']);
    if ($order && val('SELECT 1 FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? AND p.slug = ?', [$order['id'], EXAM_RETAKE_SLUG])) $dest = '/portal/exam';
    if ($order && $order['paid_at'] && order_has_library((int)$order['id'])) $dest = library_path($order['number']);
    header('Location: ' . app_url($dest), true, 302);
    exit;
});
