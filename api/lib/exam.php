<?php
declare(strict_types=1);

/* Final exam: timed, marked on submit, retakes paid for through Paystack. */

const EXAM_RETAKE_SLUG = 'exam-retake';

function exam_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $j = json_decode((string)file_get_contents(__DIR__ . '/../install/exam.json'), true) ?: [];
        $cfg = [
            'title' => $j['title'] ?? 'Final Exam',
            'minutes' => (int)setting('exam_minutes', (string)($j['minutes'] ?? 60)),
            'pass_mark' => (int)setting('exam_pass_mark', (string)($j['pass_mark'] ?? 70)),
            'retake_price' => (float)(val('SELECT price FROM products WHERE slug = ?', [EXAM_RETAKE_SLUG]) ?? ($j['retake_price'] ?? 100)),
        ];
    }
    return $cfg;
}

/** Creates the exam tables, loads the questions and the hidden retake product. Safe to run again. */
function exam_install(): void
{
    $sql = (string)file_get_contents(__DIR__ . '/../install/schema.sql');
    foreach (['exam_questions', 'exam_attempts'] as $t) {
        if (preg_match('/CREATE TABLE IF NOT EXISTS ' . $t . ' \(.*?\) ENGINE=[^;]+;/s', $sql, $m)) q($m[0]);
    }
    $course = row('SELECT id FROM courses ORDER BY id LIMIT 1');
    if (!$course) return;
    $cid = (int)$course['id'];
    if (!val('SELECT COUNT(*) FROM exam_questions WHERE course_id = ?', [$cid])) {
        $j = json_decode((string)file_get_contents(__DIR__ . '/../install/exam.json'), true);
        $sort = 0;
        foreach ($j['sections'] as $s) {
            foreach ($s['questions'] as $qq) {
                insert('exam_questions', [
                    'course_id' => $cid, 'section' => (int)$s['num'], 'section_title' => $s['title'], 'sort' => $sort++,
                    'question' => $qq['q'], 'options' => json_encode($qq['options'], JSON_UNESCAPED_UNICODE),
                    'answer' => (int)$qq['answer'], 'marks' => (int)$s['marks'],
                    'shuffle' => count($qq['options']) > 2 ? 1 : 0,
                ]);
            }
        }
    }
    if (!val('SELECT 1 FROM products WHERE slug = ?', [EXAM_RETAKE_SLUG])) {
        insert('products', [
            'slug' => EXAM_RETAKE_SLUG, 'name' => 'Final exam retake', 'category' => 'exam', 'type' => 'course', 'course_id' => null,
            'price' => 100, 'stock' => null, 'short' => 'One new attempt at the final exam.', 'description' => 'Unlocks one new version of the final exam.',
            'features' => '[]', 'image' => '/images/tca-logo.webp', 'badge' => '', 'url' => '', 'active' => 1, 'sample' => 0, 'sort' => 999,
        ]);
    }
}

function exam_question_count(int $courseId): int
{
    return (int)val('SELECT COUNT(*) FROM exam_questions WHERE course_id = ?', [$courseId]);
}

/** Paid retake orders for this user. */
function exam_paid_retakes(int $userId): int
{
    return (int)val('SELECT COUNT(DISTINCT o.id) FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN products p ON p.id = oi.product_id
        WHERE o.user_id = ? AND p.slug = ? AND o.paid_at IS NOT NULL', [$userId, EXAM_RETAKE_SLUG]);
}

function exam_attempts_for(int $userId, int $courseId): array
{
    return rows('SELECT * FROM exam_attempts WHERE user_id = ? AND course_id = ? ORDER BY id', [$userId, $courseId]);
}

/** Builds a new version of the paper: questions shuffled within each section, options shuffled for multiple choice. */
function exam_build_paper(int $courseId): array
{
    $bySection = [];
    foreach (rows('SELECT id, section, options, shuffle FROM exam_questions WHERE course_id = ? ORDER BY section, sort, id', [$courseId]) as $r) {
        $n = count(json_decode($r['options'], true));
        $perm = range(0, $n - 1);
        if ((int)$r['shuffle']) shuffle($perm);
        $bySection[(int)$r['section']][] = ['id' => (int)$r['id'], 'o' => $perm];
    }
    ksort($bySection);
    $paper = [];
    foreach ($bySection as $items) {
        shuffle($items);
        foreach ($items as $it) $paper[] = $it;
    }
    return $paper;
}

function exam_questions_by_id(int $courseId): array
{
    $out = [];
    foreach (rows('SELECT * FROM exam_questions WHERE course_id = ?', [$courseId]) as $r) {
        $r['options'] = json_decode($r['options'], true);
        $out[(int)$r['id']] = $r;
    }
    return $out;
}

/** The paper as the student sees it (no answers). */
function exam_paper_out(array $attempt, array $qs): array
{
    $out = [];
    foreach (json_decode($attempt['paper'], true) as $i => $p) {
        $qq = $qs[$p['id']] ?? null;
        if (!$qq) continue;
        $out[] = [
            'id' => $p['id'], 'n' => $i + 1, 'section' => (int)$qq['section'], 'section_title' => $qq['section_title'],
            'q' => $qq['question'], 'marks' => (int)$qq['marks'],
            'options' => array_map(fn($oi) => $qq['options'][$oi], $p['o']),
        ];
    }
    return $out;
}

/** Marks an attempt. Answers are indexes into the shuffled options. */
function exam_finalize(array $attempt, ?array $answers = null, bool $timedOut = false): array
{
    if ($attempt['status'] === 'submitted') return $attempt;
    $answers = $answers ?? (json_decode((string)$attempt['answers'], true) ?: []);
    $qs = exam_questions_by_id((int)$attempt['course_id']);
    $score = 0; $total = 0;
    foreach (json_decode($attempt['paper'], true) as $p) {
        $qq = $qs[$p['id']] ?? null;
        if (!$qq) continue;
        $total += (int)$qq['marks'];
        $a = $answers[(string)$p['id']] ?? null;
        if ($a !== null && isset($p['o'][(int)$a]) && $p['o'][(int)$a] === (int)$qq['answer']) $score += (int)$qq['marks'];
    }
    $percent = $total ? (int)floor($score / $total * 100) : 0;
    $passed = $percent >= exam_config()['pass_mark'];
    update('exam_attempts', [
        'status' => 'submitted', 'submitted_at' => now(), 'answers' => json_encode($answers),
        'score' => $score, 'total' => $total, 'percent' => $percent, 'passed' => $passed ? 1 : 0, 'timed_out' => $timedOut ? 1 : 0,
    ], 'id = ?', [$attempt['id']]);
    log_activity((int)$attempt['user_id'], 'exam.submitted', "attempt {$attempt['attempt_no']} · {$percent}%" . ($passed ? ' · passed' : ''));
    if ($passed) {
        $enr = enrolment_for((int)$attempt['user_id'], (int)$attempt['course_id']);
        if ($enr && !$enr['completed_at']) update('enrolments', ['completed_at' => now()], 'id = ?', [$enr['id']]);
        notify((int)$attempt['user_id'], 'exam_passed', 'You passed the final exam!',
            "Congratulations, you scored {$percent}% on the final exam. Your certificate is ready in your student portal.", 'View my certificate', '/portal/certificate', true);
    }
    return row('SELECT * FROM exam_attempts WHERE id = ?', [$attempt['id']]);
}

/** Closes any attempt whose time ran out. */
function exam_expire(array $attempt): array
{
    if ($attempt['status'] === 'in_progress' && strtotime($attempt['expires_at']) + 30 < time()) {
        return exam_finalize($attempt, null, true);
    }
    return $attempt;
}

/** Full right-and-wrong breakdown for a submitted attempt. */
function exam_review(array $attempt): array
{
    $qs = exam_questions_by_id((int)$attempt['course_id']);
    $answers = json_decode((string)$attempt['answers'], true) ?: [];
    $out = [];
    foreach (json_decode($attempt['paper'], true) as $i => $p) {
        $qq = $qs[$p['id']] ?? null;
        if (!$qq) continue;
        $a = $answers[(string)$p['id']] ?? null;
        $correct = array_search((int)$qq['answer'], $p['o'], true);
        $out[] = [
            'n' => $i + 1, 'section' => (int)$qq['section'], 'section_title' => $qq['section_title'], 'q' => $qq['question'],
            'options' => array_map(fn($oi) => $qq['options'][$oi], $p['o']),
            'chosen' => $a === null ? null : (int)$a, 'correct' => $correct === false ? null : (int)$correct,
            'ok' => $a !== null && (int)$a === $correct, 'marks' => (int)$qq['marks'],
        ];
    }
    return $out;
}

function exam_attempt_summary(array $a): array
{
    return [
        'id' => (int)$a['id'], 'attempt_no' => (int)$a['attempt_no'], 'status' => $a['status'],
        'started_at' => $a['started_at'], 'submitted_at' => $a['submitted_at'],
        'score' => $a['score'] === null ? null : (int)$a['score'], 'total' => $a['total'] === null ? null : (int)$a['total'],
        'percent' => $a['percent'] === null ? null : (int)$a['percent'], 'passed' => (bool)$a['passed'], 'timed_out' => (bool)$a['timed_out'],
    ];
}

function exam_passed(int $userId, int $courseId): ?array
{
    return row('SELECT * FROM exam_attempts WHERE user_id = ? AND course_id = ? AND passed = 1 ORDER BY id LIMIT 1', [$userId, $courseId]);
}
