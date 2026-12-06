<?php
declare(strict_types=1);

/**
 * Progress nudges (email + in-app):
 *  - inactive students get up to three escalating reminders (days configurable in Admin → Settings)
 *  - enrolments still awaiting payment get one reminder
 * Returns the number of nudges sent.
 */
function run_nudges(): int
{
    $sent = 0;
    $d1 = (int)setting('nudge_days_1', 3);
    $d2 = (int)setting('nudge_days_2', 7);
    $d3 = (int)setting('nudge_days_3', 14);
    $list = rows('SELECT e.id, e.user_id, e.course_id, e.activated_at, e.nudge_level, u.first_name,
        GREATEST(COALESCE(e.activated_at, e.created_at),
                 COALESCE((SELECT MAX(lp.completed_at) FROM lesson_progress lp WHERE lp.user_id = e.user_id), "1970-01-01"),
                 COALESCE((SELECT MAX(a.created_at) FROM quiz_attempts a WHERE a.user_id = e.user_id), "1970-01-01")) AS last_activity
        FROM enrolments e JOIN users u ON u.id = e.user_id
        WHERE e.status = "active" AND e.completed_at IS NULL AND u.status = "active" AND u.nudges = 1');
    foreach ($list as $e) {
        $days = (int)floor((time() - strtotime($e['last_activity'])) / 86400);
        $level = (int)$e['nudge_level'];
        $target = $days >= $d3 ? 3 : ($days >= $d2 ? 2 : ($days >= $d1 ? 1 : 0));
        if ($target <= $level) continue;
        $next = course_state((int)$e['user_id'], (int)$e['course_id'])['summary'];
        $step = $next['next'] ? module_label($next['next']['module_num']) . ": {$next['next']['title']}" : 'your next lesson';
        [$title, $body] = [
            1 => ['Your next lesson is waiting', "You are {$next['progress']}% through the programme. Pick up where you left off with $step. Even 15 minutes today makes a difference."],
            2 => ['Keep your momentum going', "It has been a week since your last lesson. Your progress is saved and $step is ready for you. Small, steady steps build real skill."],
            3 => ['We miss you at The Cupping Academy', "It has been a while! Your place in the programme is still here, and you are {$next['progress']}% of the way. Need help or a study plan? Reply to this email or WhatsApp us on +27 69 049 5505."],
        ][$target];
        notify((int)$e['user_id'], "nudge_l$target", $title, $body, 'Continue learning', '/portal');
        update('enrolments', ['nudge_level' => $target, 'last_nudge_at' => now()], 'id = ?', [$e['id']]);
        $sent++;
    }

    $unpaid = (int)setting('unpaid_reminder_days', 2);
    foreach (rows('SELECT e.id, e.user_id, o.number, o.total FROM enrolments e JOIN orders o ON o.id = e.order_id
        WHERE e.status = "pending_payment" AND e.created_at <= ? AND NOT EXISTS (SELECT 1 FROM notifications n WHERE n.user_id = e.user_id AND n.type = CONCAT("nudge_unpaid_", e.id))',
        [date('Y-m-d H:i:s', time() - $unpaid * 86400)]) as $e) {
        notify((int)$e['user_id'], 'nudge_unpaid_' . $e['id'], 'Your place is reserved',
            "Your enrolment ({$e['number']}, R" . number_format((float)$e['total'], 2) . ") is waiting for payment. Once it is confirmed, your course unlocks immediately. Questions? WhatsApp us on +27 69 049 5505.",
            'Open my portal', '/portal', true);
        $sent++;
    }
    q('INSERT INTO settings (k, v) VALUES ("cron_last_run", ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [now()]);
    return $sent;
}
