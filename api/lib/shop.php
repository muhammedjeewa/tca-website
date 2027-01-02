<?php
declare(strict_types=1);

/*
 * Shop extras: the digital library, the home kit and launch pricing ("first 30 at R599, then R699").
 * Uses its own `shop_rev` setting, separate from `curriculum_rev` in migrate.php.
 */

const LIBRARY_SLUG = 'digital-library';
const KIT_SLUG = 'home-kit';
/** An unpaid order holds its launch-price kits for this many days, then they go back on offer. */
const LAUNCH_HOLD_DAYS = 3;
/** Buyers' files. Blocked from the web in api/.htaccess; only served through a buyer's private link. */
const LIBRARY_DIR = __DIR__ . '/../library-files';

function shop_install(): void
{
    if ((int)setting('shop_rev', 0) >= 1) return;
    if (!val('SELECT GET_LOCK("tca_shop", 10)')) return;
    try {
        if ((int)(val('SELECT v FROM settings WHERE k = "shop_rev"') ?: 0) >= 1) return;
        foreach (['launch_price' => 'DECIMAL(10,2) NULL', 'launch_limit' => 'INT UNSIGNED NULL'] as $col => $def) {
            if (!val('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = "products" AND column_name = ?', [$col])) {
                q("ALTER TABLE products ADD COLUMN $col $def");
            }
        }
        foreach (json_decode((string)file_get_contents(__DIR__ . '/../install/shop.json'), true) as $p) {
            if (val('SELECT 1 FROM products WHERE slug = ?', [$p['slug']])) continue;
            $p['features'] = json_encode($p['features'], JSON_UNESCAPED_UNICODE);
            insert('products', $p);
        }
        q('INSERT IGNORE INTO settings (k, v) VALUES ("library_key", ?)', [bin2hex(random_bytes(32))]);
        q('INSERT INTO settings (k, v) VALUES ("shop_rev", "1") ON DUPLICATE KEY UPDATE v = VALUES(v)');
    } finally {
        val('SELECT RELEASE_LOCK("tca_shop")');
    }
}

/** How many more units can go at the launch price, or null when the product has no launch price. */
function launch_left(array $p): ?int
{
    if (($p['launch_price'] ?? null) === null || ($p['launch_limit'] ?? null) === null) return null;
    $sold = (int)val('SELECT COALESCE(SUM(oi.qty), 0) FROM order_items oi JOIN orders o ON o.id = oi.order_id
        WHERE oi.product_id = ? AND o.status NOT IN ("cancelled", "refunded")
        AND (o.paid_at IS NOT NULL OR o.created_at >= ?)', [$p['id'], date('Y-m-d H:i:s', time() - LAUNCH_HOLD_DAYS * 86400)]);
    return max(0, (int)$p['launch_limit'] - $sold);
}

/** Splits a quantity into [qty, unit price] parts: launch-price units first, the rest at full price. */
function price_parts(array $p, int $qty): array
{
    $cheap = min($qty, launch_left($p) ?? 0);
    $parts = [];
    if ($cheap > 0) $parts[] = [$cheap, (float)$p['launch_price']];
    if ($qty > $cheap) $parts[] = [$qty - $cheap, (float)$p['price']];
    return $parts;
}

/** What shoppers see: the price right now, plus the full price and what is left while the launch price runs. */
function product_public(array $p): array
{
    $out = product_out($p);
    $left = launch_left($p);
    if ($left) {
        $full = 'R' . number_format((float)$p['price'], 0);
        $out['full_price'] = $out['price'];
        $out['price'] = (float)$p['launch_price'];
        $out['launch_left'] = $left;
        $out['launch_note'] = "Launch price: $left of {$p['launch_limit']} left, then $full.";
    }
    return $out;
}

/* ---------------- Digital library delivery ---------------- */

function order_has_library(int $orderId): bool
{
    return (bool)val('SELECT 1 FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? AND p.slug = ?', [$orderId, LIBRARY_SLUG]);
}

function library_token(string $orderNumber): string
{
    $key = (string)val('SELECT v FROM settings WHERE k = "library_key"');
    if ($key === '') throw new RuntimeException('library_key is missing');
    return substr(hash_hmac('sha256', $orderNumber, $key), 0, 40);
}

/** The buyer's private download page. */
function library_path(string $orderNumber): string
{
    return '/api/library/' . rawurlencode($orderNumber) . '/' . library_token($orderNumber);
}

/** The paid order behind a download link, or a 404. Refunding or cancelling the order closes the link. */
function library_order(string $number, string $token): array
{
    $o = row('SELECT * FROM orders WHERE number = ?', [$number]);
    if (!$o || !hash_equals(library_token($o['number']), $token) || !$o['paid_at']
        || in_array($o['status'], ['cancelled', 'refunded'], true) || !order_has_library((int)$o['id'])) fail('This download link is not valid.', 404);
    return $o;
}

/** @return string[] full paths, in name order */
function library_files(): array
{
    $files = array_values(array_filter(glob(LIBRARY_DIR . '/*') ?: [], 'is_file'));
    natcasesort($files);
    return array_values($files);
}
