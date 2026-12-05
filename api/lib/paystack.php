<?php
declare(strict_types=1);

/* ==================================================================
 * PAYSTACK INTEGRATION (stub until keys are configured)
 * ------------------------------------------------------------------
 * Switched OFF while config('paystack.secret_key') is empty.
 * When keys are added:
 *   1. checkout & enrolment return a Paystack payment_url
 *   2. the customer pays on Paystack and returns to /api/payments/paystack/callback
 *   3. Paystack also calls /api/payments/paystack/webhook (signed, HMAC-SHA512)
 *   4. both verify the transaction server-side, then mark_order_paid()
 * Test with Paystack TEST keys first (sk_test_...).
 * ================================================================== */

function paystack_enabled(): bool
{
    return (string)config('paystack.secret_key', '') !== '' && (string)config('paystack.public_key', '') !== '';
}

function paystack_mode(): string
{
    return str_starts_with((string)config('paystack.secret_key', ''), 'sk_live_') ? 'live' : 'test';
}

function paystack_request(string $method, string $path, ?array $body = null): array
{
    $ch = curl_init('https://api.paystack.co' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . config('paystack.secret_key'),
            'Content-Type: application/json',
            'Cache-Control: no-cache',
        ],
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) throw new RuntimeException('Paystack unreachable: ' . $err);
    $j = json_decode($res, true);
    if (!is_array($j)) throw new RuntimeException('Paystack returned an invalid response.');
    return $j;
}

/** Returns a hosted payment URL for an order, or null when Paystack is not configured. */
function paystack_init_order(array $order): ?string
{
    if (!paystack_enabled()) return null;
    $reference = $order['number'] . '-' . bin2hex(random_bytes(3));
    $j = paystack_request('POST', '/transaction/initialize', [
        'email' => $order['email'],
        'amount' => (int)round(((float)$order['total']) * 100), // ZAR cents
        'currency' => 'ZAR',
        'reference' => $reference,
        'callback_url' => app_url('/api/payments/paystack/callback'),
        'metadata' => ['order_number' => $order['number'], 'order_id' => (int)$order['id']],
    ]);
    if (empty($j['status']) || empty($j['data']['authorization_url'])) {
        error_log('Paystack init failed: ' . json_encode($j));
        return null;
    }
    insert('payments', [
        'order_id' => $order['id'], 'provider' => 'paystack', 'reference' => $reference,
        'amount' => $order['total'], 'status' => 'pending', 'raw' => null, 'created_at' => now(),
    ]);
    return $j['data']['authorization_url'];
}

/** Verify a reference with Paystack and settle the order. Returns the order row or null. */
function paystack_settle(string $reference): ?array
{
    $pay = row('SELECT * FROM payments WHERE provider = "paystack" AND reference = ?', [$reference]);
    if (!$pay) return null;
    $order = row('SELECT * FROM orders WHERE id = ?', [$pay['order_id']]);
    if ($pay['status'] === 'success') return $order;
    $j = paystack_request('GET', '/transaction/verify/' . rawurlencode($reference));
    $d = $j['data'] ?? [];
    $ok = !empty($j['status']) && ($d['status'] ?? '') === 'success'
        && (int)($d['amount'] ?? 0) === (int)round(((float)$order['total']) * 100)
        && strtoupper($d['currency'] ?? '') === 'ZAR';
    update('payments', ['status' => $ok ? 'success' : ($d['status'] ?? 'failed'), 'raw' => mb_substr(json_encode($d), 0, 60000)], 'id = ?', [$pay['id']]);
    if ($ok) mark_order_paid((int)$order['id'], null, 'paystack ' . $reference);
    return row('SELECT * FROM orders WHERE id = ?', [$order['id']]);
}
