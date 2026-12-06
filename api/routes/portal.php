<?php
declare(strict_types=1);

function main_course(): array
{
    $c = row('SELECT * FROM courses WHERE active = 1 ORDER BY id LIMIT 1');
    if (!$c) fail('No course is configured.', 500);
    return $c;
}

function require_student_access(array $u, int $courseId): array
{
    $enr = enrolment_for($u['id'], $courseId);
    if (!has_access($enr) && $u['role'] === 'student') fail('Your enrolment is not active yet.', 403);
    return $enr ?: ['status' => 'active', 'id' => 0]; // staff can preview
}

function lesson_with_module(int $lessonId): ?array
{
    return row('SELECT l.*, m.course_id, m.num AS module_num, m.title AS module_title FROM lessons l JOIN modules m ON m.id = l.module_id WHERE l.id = ?', [$lessonId]);
}

function module_unlocked(array $state, int $moduleId): bool
{
    foreach ($state['modules'] as $m) if ($m['id'] === $moduleId) return $m['unlocked'];
    return false;
}

route('GET', '/portal/dashboard', function () {
    $u = require_user();
    $course = main_course();
    $enr = enrolment_for($u['id'], (int)$course['id']);
    $out = ['enrolments' => [], 'modules' => [], 'notifications' => rows('SELECT id, type, title, body, read_at, created_at FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 10', [$u['id']])];
    if ($enr) {
        $st = course_state($u['id'], (int)$course['id']);
        $sum = $st['summary'];
        $paymentUrl = null;
        if ($enr['status'] === 'pending_payment' && paystack_enabled() && $enr['order_id']) {
            $order = row('SELECT * FROM orders WHERE id = ?', [$enr['order_id']]);
            try { $paymentUrl = paystack_init_order($order); } catch (Throwable $ex) { error_log($ex->getMessage()); }
        }
        $out['enrolments'][] = [
            'id' => (int)$enr['id'], 'status' => $enr['status'], 'order_number' => $enr['order_number'], 'payment_url' => $paymentUrl,
            'course' => $course['title'], 'progress' => $sum['progress'], 'completed_lessons' => $sum['completed_lessons'], 'total_lessons' => $sum['total_lessons'],
            'completed_modules' => $sum['completed_modules'], 'avg_score' => $sum['avg_score'], 'minutes_done' => $sum['minutes_done'],
            'next' => $sum['next'], 'streak_days' => streak_days($u['id']),
        ];
        $out['modules'] = array_map(fn($m) => array_diff_key($m, ['lessons' => 1]), $st['modules']);
        if (exam_question_count((int)$course['id'])) {
            $ea = exam_attempts_for($u['id'], (int)$course['id']);
            $best = null; foreach ($ea as $a) if ($a['percent'] !== null && ($best === null || $a['percent'] > $best)) $best = (int)$a['percent'];
            $out['exam'] = ['unlocked' => $sum['complete'] || unlock_all_user($u['id']) || $u['role'] !== 'student', 'attempts' => count($ea),
                'passed' => (bool)exam_passed($u['id'], (int)$course['id']), 'best' => $best,
                'in_progress' => (bool)array_filter($ea, fn($a) => $a['status'] === 'in_progress')];
        }
    }
    q('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL', [now(), $u['id']]);
    json_out($out);
});

route('POST', '/portal/enrol', function () {
    $u = require_user();
    $slug = s(input()['course'] ?? '', 120);
    $course = $slug ? course_by_slug($slug) : main_course();
    if (!$course) fail('Course not found.', 404);
    $enr = enrol_user($u, $course);
    $paymentUrl = null;
    if ($enr['status'] === 'pending_payment' && $enr['order_id']) {
        try { $paymentUrl = paystack_init_order(row('SELECT * FROM orders WHERE id = ?', [$enr['order_id']])); } catch (Throwable $ex) { error_log($ex->getMessage()); }
    }
    json_out(['enrolment' => ['id' => (int)$enr['id'], 'status' => $enr['status'], 'order_number' => $enr['order_number']], 'payment_url' => $paymentUrl]);
});

route('GET', '/portal/course/:slug', function ($p) {
    $u = require_user();
    $course = course_by_slug($p['slug']);
    if (!$course) fail('Course not found.', 404);
    $enr = enrolment_for($u['id'], (int)$course['id']);
    $status = $enr['status'] ?? null;
    if ($u['role'] !== 'student') $status = 'active';
    $st = course_state($u['id'], (int)$course['id']);
    if ($status !== 'active') {
        foreach ($st['modules'] as &$m) { $m['unlocked'] = false; $m['lessons'] = []; }
        unset($m);
    }
    json_out(['course' => ['id' => (int)$course['id'], 'title' => $course['title'], 'slug' => $course['slug']], 'enrolment' => ['status' => $status], 'modules' => $st['modules'], 'summary' => $st['summary']]);
});

route('GET', '/portal/lesson/:id', function ($p) {
    $u = require_user();
    $l = lesson_with_module((int)$p['id']);
    if (!$l) fail('Lesson not found.', 404);
    require_student_access($u, (int)$l['course_id']);
    $st = course_state($u['id'], (int)$l['course_id']);
    if ($u['role'] === 'student' && !module_unlocked($st, (int)$l['module_id'])) fail('Complete the previous module to unlock this lesson.', 403);
    $done = (bool)val('SELECT 1 FROM lesson_progress WHERE user_id = ? AND lesson_id = ?', [$u['id'], $l['id']]);
    q('INSERT INTO lesson_views (user_id, lesson_id, viewed_at) VALUES (?, ?, ?)', [$u['id'], $l['id'], now()]);
    json_out([
        'lesson' => ['id' => (int)$l['id'], 'title' => $l['title'], 'minutes' => (int)$l['minutes'], 'notes' => $l['notes'], 'video_url' => $l['video_url'], 'completed' => $done, 'module_num' => $l['module_num'], 'module_title' => $l['module_title']],
        'videos' => numbered_videos($l),
        'module_videos' => module_videos($l),
        'resources' => rows('SELECT id, title, url FROM lesson_resources WHERE lesson_id = ? ORDER BY sort, id', [$l['id']]),
    ]);
});

route('POST', '/portal/lesson/:id/complete', function ($p) {
    $u = require_user();
    $l = lesson_with_module((int)$p['id']);
    if (!$l) fail('Lesson not found.', 404);
    require_student_access($u, (int)$l['course_id']);
    $st = course_state($u['id'], (int)$l['course_id']);
    if ($u['role'] === 'student' && !module_unlocked($st, (int)$l['module_id'])) fail('This lesson is locked.', 403);
    q('INSERT IGNORE INTO lesson_progress (user_id, lesson_id, completed_at) VALUES (?, ?, ?)', [$u['id'], $l['id'], now()]);
    q('UPDATE enrolments SET nudge_level = 0 WHERE user_id = ? AND course_id = ?', [$u['id'], $l['course_id']]);
    log_activity($u['id'], 'lesson.completed', "M{$l['module_num']} · {$l['title']}");
    check_milestones($u['id'], (int)$l['course_id'], (int)$l['module_id']);
    json_out(['ok' => true]);
});

route('GET', '/portal/quiz/:id', function ($p) {
    $u = require_user();
    $m = row('SELECT * FROM modules WHERE id = ?', [(int)$p['id']]);
    if (!$m) fail('Quiz not found.', 404);
    require_student_access($u, (int)$m['course_id']);
    if ($u['role'] === 'student' && !module_unlocked(course_state($u['id'], (int)$m['course_id']), (int)$m['id'])) fail('This quiz is locked.', 403);
    $qs = array_map(fn($q) => ['id' => (int)$q['id'], 'q' => $q['question'], 'options' => json_decode($q['options'], true)], rows('SELECT id, question, options FROM quiz_questions WHERE module_id = ? ORDER BY sort, id', [$m['id']]));
    json_out(['module' => ['id' => (int)$m['id'], 'num' => $m['num'], 'title' => $m['title']], 'questions' => $qs, 'pass_mark' => pass_mark()]);
});

// Marks one answer as the student goes, and reveals the right one
route('POST', '/portal/quiz/:id/check', function ($p) {
    $u = require_user();
    $m = row('SELECT * FROM modules WHERE id = ?', [(int)$p['id']]);
    if (!$m) fail('Quiz not found.', 404);
    require_student_access($u, (int)$m['course_id']);
    if ($u['role'] === 'student' && !module_unlocked(course_state($u['id'], (int)$m['course_id']), (int)$m['id'])) fail('This quiz is locked.', 403);
    if (!rate_limit('quizcheck:' . $u['id'], 300, 3600)) fail('Take a short break and try again shortly.', 429);
    $in = input();
    $q = row('SELECT id, answer FROM quiz_questions WHERE id = ? AND module_id = ?', [(int)($in['question_id'] ?? 0), $m['id']]);
    if (!$q) fail('Question not found.', 404);
    json_out(['ok' => (int)($in['answer'] ?? -1) === (int)$q['answer'], 'correct' => (int)$q['answer']]);
});

route('POST', '/portal/quiz/:id', function ($p) {
    $u = require_user();
    $m = row('SELECT * FROM modules WHERE id = ?', [(int)$p['id']]);
    if (!$m) fail('Quiz not found.', 404);
    require_student_access($u, (int)$m['course_id']);
    if ($u['role'] === 'student' && !module_unlocked(course_state($u['id'], (int)$m['course_id']), (int)$m['id'])) fail('This quiz is locked.', 403);
    if (!rate_limit('quiz:' . $u['id'] . ':' . $m['id'], 20, 3600)) fail('Take a short break and review the lessons before trying again.', 429);
    $answers = input()['answers'] ?? [];
    if (!is_array($answers)) fail('Invalid answers.');
    $qs = rows('SELECT id, answer FROM quiz_questions WHERE module_id = ?', [$m['id']]);
    if (!$qs) fail('This quiz has no questions yet.');
    $right = 0;
    $marks = [];
    foreach ($qs as $q) {
        $given = isset($answers[$q['id']]) ? (int)$answers[$q['id']] : -1;
        $ok = $given === (int)$q['answer'];
        if ($ok) $right++;
        $marks[$q['id']] = ['ok' => $ok, 'correct' => (int)$q['answer']];
    }
    $score = (int)round($right / count($qs) * 100);
    $passed = $score >= pass_mark();
    insert('quiz_attempts', ['user_id' => $u['id'], 'module_id' => $m['id'], 'score' => $score, 'passed' => $passed ? 1 : 0, 'answers' => json_encode($answers), 'created_at' => now()]);
    log_activity($u['id'], 'quiz.attempt', "M{$m['num']} · {$score}%" . ($passed ? ' pass' : ''));
    if ($passed) check_milestones($u['id'], (int)$m['course_id'], (int)$m['id']);
    // Only reveal correct answers once passed; otherwise show which ones were wrong
    $review = [];
    foreach ($marks as $id => $mk) $review[$id] = ['ok' => $mk['ok'], 'correct' => $passed ? $mk['correct'] : null];
    json_out(['score' => $score, 'passed' => $passed, 'review' => $review]);
});

route('GET', '/portal/results', function () {
    $u = require_user();
    $course = main_course();
    $st = course_state($u['id'], (int)$course['id']);
    json_out([
        'modules' => array_map(fn($m) => array_diff_key($m, ['lessons' => 1]), $st['modules']),
        'summary' => $st['summary'],
        'attempts' => rows('SELECT a.id, a.score, a.passed, a.created_at, m.num AS module_num, m.title AS module_title FROM quiz_attempts a JOIN modules m ON m.id = a.module_id WHERE a.user_id = ? ORDER BY a.id DESC LIMIT 30', [$u['id']]),
    ]);
});

route('GET', '/portal/certificate', function () {
    $u = require_user();
    $course = main_course();
    $enr = enrolment_for($u['id'], (int)$course['id']);
    $st = course_state($u['id'], (int)$course['id']);
    $hasExam = exam_question_count((int)$course['id']) > 0;
    $exam = $hasExam ? exam_passed($u['id'], (int)$course['id']) : null;
    if (!$enr || !$st['summary']['complete'] || ($hasExam ? !$exam : !$enr['completed_at'])) {
        json_out(['complete' => false, 'progress' => $st['summary']['progress'], 'modules_complete' => $st['summary']['complete'], 'needs_exam' => $hasExam]);
    }
    if (!$enr['completed_at']) { $enr['completed_at'] = $exam['submitted_at']; update('enrolments', ['completed_at' => $enr['completed_at']], 'id = ?', [$enr['id']]); }
    json_out([
        'complete' => true, 'name' => $u['first_name'] . ' ' . $u['last_name'], 'course' => $course['title'],
        'exam_percent' => $exam ? (int)$exam['percent'] : null, 'exam_date' => $exam['submitted_at'] ?? null,
        'avg_score' => $st['summary']['avg_score'], 'completed_at' => $enr['completed_at'],
        'reference' => 'TCA-' . strtoupper(substr(hash('sha256', $enr['id'] . '|' . $u['id'] . '|' . $enr['completed_at'] . '|' . config('cron_key')), 0, 10)),
    ]);
});

route('PUT', '/portal/profile', function () {
    $u = require_user();
    $in = input();
    $first = s($in['first_name'] ?? '', 80);
    $last = s($in['last_name'] ?? '', 80);
    if ($first === '' || $last === '') fail('Name is required.');
    update('users', ['first_name' => $first, 'last_name' => $last, 'phone' => s($in['phone'] ?? '', 30), 'nudges' => empty($in['nudges']) ? 0 : 1], 'id = ?', [$u['id']]);
    log_activity($u['id'], 'profile.updated');
    json_out(['ok' => true]);
});

route('PUT', '/portal/password', function () {
    $u = require_user();
    $in = input();
    if (!rate_limit('pwchange:' . $u['id'], 6, 900)) fail('Too many attempts.', 429);
    $hash = val('SELECT password_hash FROM users WHERE id = ?', [$u['id']]);
    if (!password_verify((string)($in['current'] ?? ''), (string)$hash)) fail('Your current password is incorrect.');
    if ($err = password_ok((string)($in['password'] ?? ''))) fail($err);
    q('UPDATE users SET password_hash = ? WHERE id = ?', [hash_password((string)$in['password']), $u['id']]);
    session_regenerate_id(true);
    log_activity($u['id'], 'auth.password_changed');
    json_out(['ok' => true]);
});
