<?php
declare(strict_types=1);
/**
 * One-time installer (command line only).
 *   php api/install/install.php --email=you@example.com --name="Mo Example"
 * Creates the tables, seeds the course + products + settings, and creates the first super admin.
 * Safe to re-run: existing data is kept; seeding only happens on an empty database.
 * If your plan has no SSH, see DEPLOYMENT.md for the phpMyAdmin route.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/db.php';

$opts = getopt('', ['email:', 'name:', 'password:', 'test-student', 'test-email:', 'test-password:', 'refresh-curriculum']);

function seed_modules(int $cid, array $modules): void
{
    foreach ($modules as $mi => $m) {
        $mid = insert('modules', ['course_id' => $cid, 'num' => $m['num'], 'sort' => $mi, 'title' => $m['title'], 'tag' => $m['tag'], 'icon' => $m['icon'], 'summary' => $m['summary']]);
        foreach ($m['lessons'] as $li => $l) {
            $vids = $l['videos'] ?? [];
            $lid = insert('lessons', ['module_id' => $mid, 'sort' => $li, 'title' => $l['title'], 'minutes' => $l['minutes'], 'notes' => $l['notes'], 'video_url' => $vids[0]['url'] ?? '']);
            foreach ($vids as $vi => $v) insert('lesson_videos', ['lesson_id' => $lid, 'title' => $v['title'], 'url' => $v['url'], 'sort' => $vi]);
            foreach ($l['resources'] ?? [] as $ri => $r) insert('lesson_resources', ['lesson_id' => $lid, 'title' => $r['title'], 'url' => $r['url'], 'sort' => $ri]);
        }
        foreach ($m['quiz'] as $qi => $qq) insert('quiz_questions', ['module_id' => $mid, 'sort' => $qi, 'question' => $qq['q'], 'options' => json_encode($qq['options'], JSON_UNESCAPED_UNICODE), 'answer' => $qq['answer']]);
    }
}

$sql = file_get_contents(__DIR__ . '/schema.sql');
$sql = preg_replace('/^--.*$/m', '', $sql);
foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) db()->exec($stmt);
echo "✓ Tables ready\n";

$defaults = ['shipping_flat' => '120', 'free_shipping_over' => '1500', 'collection_enabled' => '1', 'nudge_days_1' => '3', 'nudge_days_2' => '7', 'nudge_days_3' => '14', 'unpaid_reminder_days' => '2', 'pass_mark' => '70'];
foreach ($defaults as $k => $v) q('INSERT IGNORE INTO settings (k, v) VALUES (?, ?)', [$k, $v]);
echo "✓ Settings\n";

if (!val('SELECT COUNT(*) FROM courses')) {
    $cur = json_decode(file_get_contents(__DIR__ . '/curriculum.json'), true);
    $c = $cur['course'];
    $cid = insert('courses', ['slug' => $c['slug'], 'title' => $c['title'], 'price' => $c['price'], 'active' => 1]);
    seed_modules($cid, $cur['modules']);
    q('INSERT INTO settings (k, v) VALUES ("curriculum_rev", "8") ON DUPLICATE KEY UPDATE v = VALUES(v)');
    echo "✓ Course seeded: {$c['title']}\n";

    $products = json_decode(file_get_contents(__DIR__ . '/products.json'), true);
    foreach ($products as $i => $p) {
        insert('products', [
            'slug' => $p['slug'], 'name' => $p['name'], 'category' => $p['category'], 'type' => $p['type'],
            'course_id' => $p['type'] === 'course' ? $cid : null, 'price' => $p['price'], 'stock' => null,
            'short' => $p['short'], 'description' => $p['description'], 'features' => json_encode($p['features'] ?? [], JSON_UNESCAPED_UNICODE),
            'image' => $p['image'], 'badge' => $p['badge'] ?? '', 'url' => $p['url'] ?? '', 'active' => 1, 'sample' => 0, 'sort' => $i,
        ]);
    }
    echo "✓ Products seeded (" . count($products) . ")\n";
}

// Replace the course content (modules, lessons, videos, quizzes) with curriculum.json.
//   php api/install/install.php --refresh-curriculum
// Warning: this also clears lesson progress and quiz attempts for the replaced modules.
if (isset($opts['refresh-curriculum'])) {
    $cur = json_decode(file_get_contents(__DIR__ . '/curriculum.json'), true);
    $cid = (int)val('SELECT id FROM courses WHERE slug = ?', [$cur['course']['slug']]);
    if (!$cid) exit("✗ Course {$cur['course']['slug']} not found.\n");
    db()->beginTransaction();
    q('DELETE FROM modules WHERE course_id = ?', [$cid]);
    seed_modules($cid, $cur['modules']);
    db()->commit();
    q('INSERT INTO settings (k, v) VALUES ("curriculum_rev", "8") ON DUPLICATE KEY UPDATE v = VALUES(v)');
    echo "✓ Curriculum refreshed (" . count($cur['modules']) . " modules)\n";
}

if (!val('SELECT COUNT(*) FROM users WHERE role = "super_admin"')) {
    $email = mb_strtolower($opts['email'] ?? '');
    if (!valid_email($email)) exit("✗ Pass --email=you@domain to create the first super admin.\n");
    $name = explode(' ', trim($opts['name'] ?? 'Academy Admin'), 2);
    $pass = $opts['password'] ?? (substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(18))), 0, 14) . random_int(10, 99));
    insert('users', ['role' => 'super_admin', 'first_name' => $name[0], 'last_name' => $name[1] ?? '', 'email' => $email, 'phone' => '', 'password_hash' => hash_password($pass), 'status' => 'active', 'nudges' => 0, 'created_at' => now()]);
    echo "✓ Super admin created: $email\n  Temporary password: $pass\n  Log in at /login and change it under Profile.\n";
} else {
    echo "• Super admin already exists\n";
}
// Optional: an already-enrolled test student for reviewing the learning portal.
//   php api/install/install.php --test-student [--test-email=...] [--test-password=...]
if (isset($opts['test-student'])) {
    $tEmail = mb_strtolower($opts['test-email'] ?? 'demo.student@thecuppingacademy.co.za');
    if (!valid_email($tEmail)) exit("✗ --test-email is not a valid email address.\n");
    $tPass = $opts['test-password'] ?? (substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(12))), 0, 10) . random_int(10, 99));
    if ($err = password_ok($tPass)) exit("✗ Test password: $err\n");
    $uid = (int)val('SELECT id FROM users WHERE email = ?', [$tEmail]);
    if (!$uid) {
        $uid = insert('users', ['role' => 'student', 'first_name' => 'Demo', 'last_name' => 'Student', 'email' => $tEmail, 'phone' => '', 'password_hash' => hash_password($tPass), 'status' => 'active', 'nudges' => 0, 'created_at' => now()]);
    } else {
        q('UPDATE users SET password_hash = ?, status = "active" WHERE id = ?', [hash_password($tPass), $uid]);
    }
    $courseId = (int)val('SELECT id FROM courses WHERE active = 1 ORDER BY id LIMIT 1');
    $enr = row('SELECT id, status FROM enrolments WHERE user_id = ? AND course_id = ?', [$uid, $courseId]);
    if (!$enr) {
        insert('enrolments', ['user_id' => $uid, 'course_id' => $courseId, 'order_id' => null, 'status' => 'active', 'created_at' => now(), 'activated_at' => now()]);
    } elseif ($enr['status'] !== 'active') {
        q('UPDATE enrolments SET status = "active", activated_at = COALESCE(activated_at, ?) WHERE id = ?', [now(), $enr['id']]);
    }
    echo "✓ Test student ready (enrolled, no payment recorded): $tEmail\n  Password: $tPass\n  Remove it later in Admin → Students.\n";
}
echo "Done.\n";
