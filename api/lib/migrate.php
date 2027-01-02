<?php
declare(strict_types=1);

/*
 * One-off content updates for a live database, applied once on the first API request after a deploy.
 * They change course content in place, so student progress and quiz results are kept.
 */
function run_migrations(): void
{
    $rev = (int)(val('SELECT v FROM settings WHERE k = "curriculum_rev"') ?: 1);
    if ($rev >= 13) return;
    if (!val('SELECT GET_LOCK("tca_migrate", 10)')) return;
    try {
        $rev = (int)(val('SELECT v FROM settings WHERE k = "curriculum_rev"') ?: 1);
        if ($rev < 2) { migrate_curriculum_v2(); $rev = 2; }
        if ($rev < 3) { migrate_curriculum_v3(); $rev = 3; }
        if ($rev < 4) { migrate_curriculum_v4(); $rev = 4; }
        if ($rev < 5) { migrate_curriculum_v5(); $rev = 5; }
        if ($rev < 6) { migrate_curriculum_v6(); $rev = 6; }
        if ($rev < 7) { migrate_curriculum_v7(); $rev = 7; }
        if ($rev < 8) { migrate_curriculum_v8(); $rev = 8; }
        if ($rev < 9) { migrate_curriculum_v9(); $rev = 9; }
        if ($rev < 10) { exam_install(); $rev = 10; }
        if ($rev < 11) { sync_lesson_videos(); $rev = 11; }
        if ($rev < 12) { migrate_product_copy_v12(); $rev = 12; }
        if ($rev < 13) { migrate_module8_names_v13(); $rev = 13; }
        q('INSERT INTO settings (k, v) VALUES ("curriculum_rev", ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [(string)$rev]);
    } finally {
        val('SELECT RELEASE_LOCK("tca_migrate")');
    }
}

/** Introduction + Modules 1 to 8: renames and renumbers the existing modules and adds Building Your Practice. */
function migrate_curriculum_v2(): void
{
    $cur = json_decode((string)file_get_contents(__DIR__ . '/../install/curriculum.json'), true);
    $cid = (int)val('SELECT id FROM courses WHERE slug = ?', [$cur['course']['slug']]);
    if (!$cid) return;
    $mods = rows('SELECT id, title, sort FROM modules WHERE course_id = ? ORDER BY sort, id', [$cid]);
    // Only the original eight-module layout is converted
    if (count($mods) !== 8 || $mods[0]['title'] !== 'System Initialise') return;
    db()->beginTransaction();
    try {
        foreach ($cur['modules'] as $i => $m) {
            $db = $mods[$i] ?? null;
            if ($db) {
                update('modules', ['num' => $m['num'], 'title' => $m['title'], 'tag' => $m['tag'], 'icon' => $m['icon'], 'summary' => $m['summary']], 'id = ?', [$db['id']]);
                // Only targeted text fixes, so anything edited in the admin is kept
                q('UPDATE lessons SET notes = REPLACE(notes, "Module 7", "Module 6") WHERE module_id = ?', [$db['id']]);
                q('UPDATE lesson_videos v JOIN lessons l ON l.id = v.lesson_id SET v.title = REPLACE(REPLACE(v.title, "Module 7", "Module 6"), "Protocol 04 narrated presentation", "Narrated presentation") WHERE l.module_id = ?', [$db['id']]);
                $first = (int)val('SELECT id FROM lessons WHERE module_id = ? ORDER BY sort, id LIMIT 1', [$db['id']]);
                foreach ($m['lessons'][0]['resources'] ?? [] as $k => $r) {
                    if ($first && str_starts_with($r['url'], '/') && !val('SELECT COUNT(*) FROM lesson_resources WHERE lesson_id = ? AND url = ?', [$first, $r['url']])) {
                        q('UPDATE lesson_resources SET sort = sort + 1 WHERE lesson_id = ?', [$first]);
                        insert('lesson_resources', ['lesson_id' => $first, 'title' => $r['title'], 'url' => $r['url'], 'sort' => 0]);
                    }
                }
            } else {
                $mid = insert('modules', ['course_id' => $cid, 'num' => $m['num'], 'sort' => $i, 'title' => $m['title'], 'tag' => $m['tag'], 'icon' => $m['icon'], 'summary' => $m['summary']]);
                foreach ($m['lessons'] as $li => $l) {
                    $vids = $l['videos'] ?? [];
                    $lid = insert('lessons', ['module_id' => $mid, 'sort' => $li, 'title' => $l['title'], 'minutes' => $l['minutes'], 'notes' => $l['notes'], 'video_url' => $vids[0]['url'] ?? '']);
                    foreach ($vids as $vi => $v) insert('lesson_videos', ['lesson_id' => $lid, 'title' => $v['title'], 'url' => $v['url'], 'sort' => $vi]);
                    foreach ($l['resources'] ?? [] as $ri => $r) insert('lesson_resources', ['lesson_id' => $lid, 'title' => $r['title'], 'url' => $r['url'], 'sort' => $ri]);
                }
                foreach ($m['quiz'] as $qi => $qq) insert('quiz_questions', ['module_id' => $mid, 'sort' => $qi, 'question' => $qq['q'], 'options' => json_encode($qq['options'], JSON_UNESCAPED_UNICODE), 'answer' => $qq['answer']]);
            }
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

/** Module 1's videos were recorded as "Protocol 2": a note on its first two lessons says so. */
function migrate_curriculum_v3(): void
{
    $note = 'Please note: excuse the error in the videos for this module. The video says "Protocol 2", but this is Protocol 1.';
    $mid = (int)val('SELECT id FROM modules WHERE title = "Your Professional Arsenal" ORDER BY id LIMIT 1');
    if (!$mid) return;
    foreach (rows('SELECT id, notes FROM lessons WHERE module_id = ? ORDER BY sort, id LIMIT 2', [$mid]) as $l) {
        if (!str_starts_with((string)$l['notes'], 'Please note:')) update('lessons', ['notes' => $note . "\n\n" . $l['notes']], 'id = ?', [$l['id']]);
    }
}

/** The Introduction becomes Module 1 and every module moves up one; the Protocol 2 note comes off. */
function migrate_curriculum_v4(): void
{
    foreach (rows('SELECT DISTINCT course_id FROM modules WHERE num = "00"') as $c) {
        $mods = rows('SELECT id FROM modules WHERE course_id = ? ORDER BY sort, id', [$c['course_id']]);
        foreach ($mods as $i => $m) update('modules', ['num' => sprintf('%02d', $i + 1)], 'id = ?', [$m['id']]);
        foreach ($mods as $m) {
            q('UPDATE lessons SET notes = REPLACE(notes, "of Module 6.", "of Module 7.") WHERE module_id = ?', [$m['id']]);
            q('UPDATE lesson_videos v JOIN lessons l ON l.id = v.lesson_id SET v.title = REPLACE(v.title, "Module 6 slides", "Module 7 slides") WHERE l.module_id = ?', [$m['id']]);
        }
    }
    $note = 'Please note: excuse the error in the videos for this module. The video says "Protocol 2", but this is Protocol 1.' . "\n\n";
    q('UPDATE lessons SET notes = SUBSTRING(notes, ?) WHERE notes LIKE ?', [mb_strlen($note) + 1, 'Please note: excuse the error in the videos%']);
}

/** New 10-question knowledge checks for Modules 2 and 3, and the Protocol Integrity manual. */
function migrate_curriculum_v5(): void
{
    sync_module_content(['Your Professional Arsenal', 'Protocol Integrity']);
}

/** Replaces the named modules' quizzes and adds any missing first-lesson downloads from curriculum.json. */
function sync_module_content(array $titles): void
{
    $cur = json_decode((string)file_get_contents(__DIR__ . '/../install/curriculum.json'), true);
    foreach ($cur['modules'] as $m) {
        if (!in_array($m['title'], $titles, true)) continue;
        $mid = (int)val('SELECT id FROM modules WHERE title = ? ORDER BY id LIMIT 1', [$m['title']]);
        if (!$mid) continue;
        db()->beginTransaction();
        try {
            q('DELETE FROM quiz_questions WHERE module_id = ?', [$mid]);
            foreach ($m['quiz'] as $qi => $qq) insert('quiz_questions', ['module_id' => $mid, 'sort' => $qi, 'question' => $qq['q'], 'options' => json_encode($qq['options'], JSON_UNESCAPED_UNICODE), 'answer' => $qq['answer']]);
            $first = (int)val('SELECT id FROM lessons WHERE module_id = ? ORDER BY sort, id LIMIT 1', [$mid]);
            foreach ($m['lessons'][0]['resources'] ?? [] as $r) {
                if ($first && str_starts_with($r['url'], '/') && !val('SELECT COUNT(*) FROM lesson_resources WHERE lesson_id = ? AND url = ?', [$first, $r['url']])) {
                    q('UPDATE lesson_resources SET sort = sort + 1 WHERE lesson_id = ?', [$first]);
                    insert('lesson_resources', ['lesson_id' => $first, 'title' => $r['title'], 'url' => $r['url'], 'sort' => 0]);
                }
            }
            db()->commit();
        } catch (Throwable $e) {
            db()->rollBack();
            throw $e;
        }
    }
}

/** Module 1 keeps only its six intro videos: the shared slide presentation comes off its lessons. */
function migrate_curriculum_v6(): void
{
    $mid = (int)val('SELECT id FROM modules WHERE title = "Welcome to the TCA Course" ORDER BY id LIMIT 1');
    if (!$mid) return;
    $slides = '%1a7bH7voN4MV8ly3LD0D3ThIhiqkyU50s%';
    q('DELETE v FROM lesson_videos v JOIN lessons l ON l.id = v.lesson_id WHERE l.module_id = ? AND v.url LIKE ?', [$mid, $slides]);
    q('UPDATE lessons SET video_url = "" WHERE module_id = ? AND video_url LIKE ?', [$mid, $slides]);
}

/** Adds Module 9, TCA 11 Step Process, and moves Building Your Practice to Module 10. */
function migrate_curriculum_v7(): void
{
    sync_module_order();
    q('UPDATE products SET short = REPLACE(short, "eight-module", "ten-module"), features = REPLACE(features, "8 modules, 40+ lessons", "10 modules, 50+ lessons")');
}

/**
 * Matches the live modules to curriculum.json by title: adds any module that is missing (with its
 * lessons and quiz) and sets every module's number and order. Existing lessons and progress are kept.
 */
function migrate_curriculum_v8(): void
{
    sync_module_content(['Inside the Operating System', 'The Ancient Grid', 'Hardware Architecture', 'The Full Hijama Protocol', 'Precision Targeting & the Precision Incision', 'TCA 11 Step Process']);
}

function migrate_curriculum_v9(): void
{
    // Keep only the module manual PDFs; remove the older Drive-hosted PDFs.
    q("DELETE FROM lesson_resources WHERE url LIKE 'https://drive.google.com/%' AND title LIKE '%(PDF)%'");
}

/** The programme is described as 8 modules + 2 bonus modules. Only these phrases change, so admin edits are kept. */
function migrate_product_copy_v12(): void
{
    q('UPDATE products SET
        short = REPLACE(short, "The complete ten-module academy programme with", "The complete academy programme: 8 modules + 2 bonus modules, with"),
        description = REPLACE(description, "Eight structured modules", "8 structured modules + 2 bonus modules"),
        features = REPLACE(features, "10 modules, 50+ lessons", "8 modules + 2 bonus modules, 50+ lessons")
        WHERE slug = "cupping-practitioner-programme"');
    q('UPDATE modules SET tag = "Bonus module" WHERE title IN ("TCA 11 Step Process", "Building Your Practice")');
}

/** Module 8's lessons, notes and summary still carried its old name, New Patient Checklist. */
function migrate_module8_names_v13(): void
{
    $cur = json_decode((string)file_get_contents(__DIR__ . '/../install/curriculum.json'), true);
    $title = 'Precision Targeting & the Precision Incision';
    $mid = (int)val('SELECT id FROM modules WHERE title = ? ORDER BY id LIMIT 1', [$title]);
    if (!$mid) return;
    foreach ($cur['modules'] as $m) {
        if ($m['title'] !== $title) continue;
        // Only the old wording is replaced, so anything edited in the admin area is left alone.
        q('UPDATE modules SET summary = ? WHERE id = ? AND summary LIKE "%new-patient checklist%"', [$m['summary'], $mid]);
        foreach ($m['lessons'] as $i => $l) {
            $n = $i + 1;
            q('UPDATE lessons SET notes = ? WHERE module_id = ? AND notes LIKE ?', [$l['notes'], $mid, "Watch part $n of the New Patient Checklist module. Written notes for this part will be added%"]);
            q('UPDATE lessons SET title = ? WHERE module_id = ? AND title = ?', [$l['title'], $mid, "New patient checklist · Part $n"]);
        }
    }
}

/** Replaces every lesson's videos with the ones in curriculum.json (matched by module title and lesson order). */
function sync_lesson_videos(): void
{
    $cur = json_decode((string)file_get_contents(__DIR__ . '/../install/curriculum.json'), true);
    foreach ($cur['modules'] as $jm) {
        $mid = val('SELECT id FROM modules WHERE title = ? ORDER BY id LIMIT 1', [$jm['title']]);
        if (!$mid) continue;
        $lessons = rows('SELECT id FROM lessons WHERE module_id = ? ORDER BY sort, id', [$mid]);
        foreach ($jm['lessons'] as $li => $jl) {
            if (!isset($lessons[$li])) continue;
            $lid = (int)$lessons[$li]['id'];
            $vids = $jl['videos'] ?? [];
            q('DELETE FROM lesson_videos WHERE lesson_id = ?', [$lid]);
            foreach ($vids as $vi => $v) insert('lesson_videos', ['lesson_id' => $lid, 'title' => $v['title'], 'url' => $v['url'], 'sort' => $vi]);
            q('UPDATE lessons SET video_url = ? WHERE id = ?', [$vids[0]['url'] ?? '', $lid]);
            foreach (($jl['resources'] ?? []) as $ri => $r) {
                if (!val('SELECT 1 FROM lesson_resources WHERE lesson_id = ? AND url = ?', [$lid, $r['url']])) {
                    insert('lesson_resources', ['lesson_id' => $lid, 'title' => $r['title'], 'url' => $r['url'], 'sort' => 10 + $ri]);
                }
            }
        }
    }
}

function sync_module_order(): void
{
    $cur = json_decode((string)file_get_contents(__DIR__ . '/../install/curriculum.json'), true);
    $cid = (int)val('SELECT id FROM courses WHERE slug = ?', [$cur['course']['slug']]);
    if (!$cid) return;
    db()->beginTransaction();
    try {
        foreach ($cur['modules'] as $i => $m) {
            $mid = (int)val('SELECT id FROM modules WHERE course_id = ? AND title = ? ORDER BY id LIMIT 1', [$cid, $m['title']]);
            if ($mid) {
                update('modules', ['num' => $m['num'], 'sort' => $i], 'id = ?', [$mid]);
                continue;
            }
            $mid = insert('modules', ['course_id' => $cid, 'num' => $m['num'], 'sort' => $i, 'title' => $m['title'], 'tag' => $m['tag'], 'icon' => $m['icon'], 'summary' => $m['summary']]);
            foreach ($m['lessons'] as $li => $l) {
                $vids = $l['videos'] ?? [];
                $lid = insert('lessons', ['module_id' => $mid, 'sort' => $li, 'title' => $l['title'], 'minutes' => $l['minutes'], 'notes' => $l['notes'], 'video_url' => $vids[0]['url'] ?? '']);
                foreach ($vids as $vi => $v) insert('lesson_videos', ['lesson_id' => $lid, 'title' => $v['title'], 'url' => $v['url'], 'sort' => $vi]);
                foreach ($l['resources'] ?? [] as $ri => $r) insert('lesson_resources', ['lesson_id' => $lid, 'title' => $r['title'], 'url' => $r['url'], 'sort' => $ri]);
            }
            foreach ($m['quiz'] as $qi => $qq) insert('quiz_questions', ['module_id' => $mid, 'sort' => $qi, 'question' => $qq['q'], 'options' => json_encode($qq['options'], JSON_UNESCAPED_UNICODE), 'answer' => $qq['answer']]);
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}
