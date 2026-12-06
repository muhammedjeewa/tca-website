<?php
declare(strict_types=1);

/** Who may sit the exam, and what they can do next. */
function exam_state(array $u, array $course): array
{
    $cid = (int)$course['id'];
    $enr = require_student_access($u, $cid);
    $st = course_state($u['id'], $cid);
    $staff = $u['role'] !== 'student';
    $eligible = $st['summary']['complete'] || $staff || unlock_all_user($u['id']);
    $attempts = array_map('exam_expire', exam_attempts_for($u['id'], $cid));
    $current = null;
    foreach ($attempts as $a) if ($a['status'] === 'in_progress') $current = $a;
    $passed = null;
    foreach ($attempts as $a) if ($a['passed']) { $passed = $a; break; }
    $allowed = 1 + exam_paid_retakes($u['id']);
    $used = count($attempts);
    $cfg = exam_config();
    return [
        'enrolment' => $enr, 'eligible' => $eligible, 'attempts' => $attempts, 'current' => $current, 'passed' => $passed,
        'can_start' => $eligible && !$passed && !$current && $used < $allowed,
        'needs_payment' => $eligible && !$passed && !$current && $used >= $allowed && $used > 0,
        'cfg' => $cfg, 'progress' => $st['summary']['progress'],
    ];
}

route('GET', '/portal/exam', function () {
    $u = require_user();
    $course = main_course();
    $s = exam_state($u, $course);
    $out = [
        'title' => $s['cfg']['title'], 'minutes' => $s['cfg']['minutes'], 'pass_mark' => $s['cfg']['pass_mark'],
        'retake_price' => $s['cfg']['retake_price'], 'question_count' => exam_question_count((int)$course['id']),
        'total_marks' => (int)val('SELECT COALESCE(SUM(marks),0) FROM exam_questions WHERE course_id = ?', [$course['id']]),
        'eligible' => $s['eligible'], 'progress' => $s['progress'],
        'can_start' => $s['can_start'], 'needs_payment' => $s['needs_payment'], 'passed' => (bool)$s['passed'],
        'attempts' => array_map('exam_attempt_summary', array_reverse($s['attempts'])),
        'current' => null,
    ];
    if ($s['current']) {
        $a = $s['current'];
        $out['current'] = [
            'id' => (int)$a['id'], 'attempt_no' => (int)$a['attempt_no'],
            'seconds_left' => max(0, strtotime($a['expires_at']) - time()),
            'questions' => exam_paper_out($a, exam_questions_by_id((int)$course['id'])),
            'answers' => (object)(json_decode((string)$a['answers'], true) ?: []),
        ];
    }
    json_out($out);
});

route('POST', '/portal/exam/start', function () {
    $u = require_user();
    $course = main_course();
    $s = exam_state($u, $course);
    if ($s['current']) json_out(['ok' => true]);
    if (!$s['eligible']) fail('Complete every module to unlock the final exam.', 403);
    if ($s['passed']) fail('You have already passed the final exam.');
    if (!$s['can_start']) fail('Pay for a retake to start a new attempt.', 402);
    if (!exam_question_count((int)$course['id'])) fail('The final exam is not available yet.');
    $mins = max(5, $s['cfg']['minutes']);
    insert('exam_attempts', [
        'user_id' => $u['id'], 'course_id' => $course['id'], 'attempt_no' => count($s['attempts']) + 1, 'status' => 'in_progress',
        'started_at' => now(), 'expires_at' => date('Y-m-d H:i:s', time() + $mins * 60),
        'paper' => json_encode(exam_build_paper((int)$course['id'])), 'answers' => '{}',
    ]);
    log_activity($u['id'], 'exam.started', 'attempt ' . (count($s['attempts']) + 1));
    json_out(['ok' => true], 201);
});

function exam_current_or_fail(array $u, int $attemptId): array
{
    $a = row('SELECT * FROM exam_attempts WHERE id = ? AND user_id = ?', [$attemptId, $u['id']]);
    if (!$a) fail('Exam attempt not found.', 404);
    return $a;
}

route('PUT', '/portal/exam/:id/answer', function ($p) {
    $u = require_user();
    if (!rate_limit('examans:' . $u['id'], 1500, 3600)) fail('Too many requests.', 429);
    $a = exam_current_or_fail($u, (int)$p['id']);
    if ($a['status'] !== 'in_progress' || strtotime($a['expires_at']) + 30 < time()) fail('This exam has ended.', 409);
    $in = input();
    $qid = (string)(int)($in['question_id'] ?? 0);
    $ans = json_decode((string)$a['answers'], true) ?: [];
    $paper = array_column(json_decode($a['paper'], true), 'o', 'id');
    if (!isset($paper[(int)$qid])) fail('Unknown question.');
    $v = $in['answer'] ?? null;
    if ($v === null) unset($ans[$qid]);
    else {
        $v = (int)$v;
        if (!isset($paper[(int)$qid][$v])) fail('Invalid answer.');
        $ans[$qid] = $v;
    }
    update('exam_attempts', ['answers' => json_encode((object)$ans)], 'id = ?', [$a['id']]);
    json_out(['ok' => true, 'answered' => count($ans)]);
});

route('POST', '/portal/exam/:id/submit', function ($p) {
    $u = require_user();
    $a = exam_current_or_fail($u, (int)$p['id']);
    if ($a['status'] === 'in_progress') {
        $late = strtotime($a['expires_at']) + 30 < time();
        $answers = null;
        if (!$late && is_array(input()['answers'] ?? null)) {
            $paper = array_column(json_decode($a['paper'], true), 'o', 'id');
            $answers = [];
            foreach (input()['answers'] as $qid => $v) {
                if ($v !== null && isset($paper[(int)$qid][(int)$v])) $answers[(string)(int)$qid] = (int)$v;
            }
        }
        $a = exam_finalize($a, $answers, $late || !empty(input()['timed_out']));
    }
    json_out(['attempt' => exam_attempt_summary($a)]);
});

route('GET', '/portal/exam/:id/review', function ($p) {
    $u = require_user();
    $a = exam_expire(exam_current_or_fail($u, (int)$p['id']));
    if ($a['status'] !== 'submitted') fail('This exam is still in progress.', 409);
    json_out(['attempt' => exam_attempt_summary($a), 'pass_mark' => exam_config()['pass_mark'], 'questions' => exam_review($a)]);
});

route('POST', '/portal/exam/retake', function () {
    $u = require_user();
    $course = main_course();
    $s = exam_state($u, $course);
    if (!$s['needs_payment']) fail($s['can_start'] ? 'You can start the exam now.' : 'A retake is not available.');
    // Reuse an unpaid retake order if there is one
    $o = row('SELECT o.* FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN products p ON p.id = oi.product_id
        WHERE o.user_id = ? AND p.slug = ? AND o.paid_at IS NULL AND o.status = "awaiting_payment" ORDER BY o.id DESC LIMIT 1', [$u['id'], EXAM_RETAKE_SLUG]);
    if (!$o) {
        $o = create_order([EXAM_RETAKE_SLUG => 1], ['first_name' => $u['first_name'], 'last_name' => $u['last_name'], 'email' => $u['email'], 'phone' => $u['phone'] ?? ''], ['method' => 'digital'], 'Final exam retake', $u['id']);
        log_activity($u['id'], 'exam.retake_order', $o['number']);
    }
    $url = null;
    try { $url = paystack_init_order($o); } catch (Throwable $ex) { error_log('paystack retake: ' . $ex->getMessage()); }
    json_out(['order_number' => $o['number'], 'payment_url' => $url]);
});
