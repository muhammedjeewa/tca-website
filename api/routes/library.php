<?php
declare(strict_types=1);

/* Private download page for people who bought the digital library. No login needed: the link is the key. */
route('GET', '/library/:number/:token', function ($p) {
    $o = library_order($p['number'], $p['token']);
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; frame-ancestors 'none'");
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    $list = '';
    foreach (library_files() as $i => $f) {
        $list .= '<li><a href="' . e(library_path($o['number']) . '/' . $i) . '"><span>' . e(pathinfo($f, PATHINFO_FILENAME)) . '</span><small>'
            . e(strtoupper(pathinfo($f, PATHINFO_EXTENSION))) . ' · ' . max(0.1, round(filesize($f) / 1048576, 1)) . ' MB</small></a></li>';
    }
    $body = $list !== '' ? "<p>Tap a file to download it. Keep this link: you can come back to it any time.</p><ul>$list</ul>"
        : '<p>Your payment is in. Your files are being loaded and will appear on this page. WhatsApp us on +27 69 049 5505 if you need them sooner.</p>';
    echo '<!doctype html><html lang="en-ZA"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Your digital library | The Cupping Academy</title><style>
body{margin:0;background:#f3f6fb;color:#46506a;font:16px/1.6 Poppins,Arial,sans-serif}header{background:#050f2b;color:#fff;padding:18px 24px;border-bottom:3px solid #22deff;display:flex;gap:12px;align-items:center}
main{max-width:640px;margin:32px auto;padding:0 20px}h1{color:#0a1f4a;font-size:30px;line-height:1.2;margin:0 0 8px}ul{list-style:none;margin:24px 0;padding:0}
li a{display:flex;justify-content:space-between;gap:16px;align-items:center;background:#fff;border-radius:16px;padding:18px 20px;margin-bottom:10px;color:#0a1f4a;text-decoration:none}li a:hover,li a:focus{outline:2px solid #1849b0}small{white-space:nowrap;color:#5b6682}
</style></head><body><header><img src="/images/tca-logo.png" width="40" alt=""> The Cupping Academy</header><main><h1>Your digital library</h1><p>Hi ' . e($o['first_name']) . ', thank you for your order ' . e($o['number']) . '.</p>' . $body . '</main></body></html>';
});

route('GET', '/library/:number/:token/:file', function ($p) {
    library_order($p['number'], $p['token']);
    $f = ctype_digit($p['file']) ? (library_files()[(int)$p['file']] ?? null) : null;
    if (!$f) fail('File not found.', 404);
    session_write_close();
    while (ob_get_level()) ob_end_clean();
    set_time_limit(0);
    header('Content-Type: ' . (mime_content_type($f) ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($f));
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(basename($f)));
    header('X-Robots-Tag: noindex, nofollow');
    readfile($f);
});
