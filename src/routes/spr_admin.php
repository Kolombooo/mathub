<?php
// Student progress records (SPR), teacher only. Included from public/index.php
// after the /admin login guard. Data is encrypted, see src/Spr.php.

if (count($decoded) < 2 || $decoded[0] !== 'admin') {
    return;
}

// Overview of all classes: /admin/spr
if ($decoded[1] === 'spr' && count($decoded) === 2 && $method === 'GET') {
    header('Cache-Control: no-store');
    View::render('admin/spr_classes', ['title' => I18n::ui('Student progress records'), 'classes' => Storage::listClasses()]);
    exit;
}

// Recovery code display (one time) and regeneration.
if ($decoded[1] === 'spr' && ($decoded[2] ?? '') === 'recovery' && count($decoded) === 3) {
    header('Cache-Control: no-store');
    if ($method === 'POST') {
        requireCsrf();
        if (($_POST['action'] ?? '') === 'regenerate') {
            try {
                Spr::regenerateRecoveryCode();
            } catch (StorageException $e) {
                flash('error', $e->getMessage());
                redirect('/admin/account');
            }
            redirect('/admin/spr/recovery');
        }
        Spr::clearPendingRecoveryCode();
        redirect('/admin');
    }
    $code = Spr::pendingRecoveryCode();
    if ($code === null) {
        redirect('/admin/account');
    }
    View::render('admin/spr_recovery', ['title' => I18n::ui('Recovery code'), 'code' => $code]);
    exit;
}

// /admin/classes/{class}/spr[/...]
if ($decoded[1] !== 'classes' || ($decoded[3] ?? '') !== 'spr') {
    return;
}

header('Cache-Control: no-store');
$classSlug = $decoded[2];
$classTitle = Storage::getClassTitle($classSlug);
if ($classTitle === null) {
    notFound();
}
$sprBase = '/admin/classes/' . rawurlencode($classSlug) . '/spr';

if (!Spr::isUnlocked()) {
    View::render('admin/spr_locked', ['title' => I18n::ui('Student progress records'), 'classSlug' => $classSlug, 'classTitle' => $classTitle]);
    exit;
}

$n = count($decoded);

try {
    // File submitted exams of this class as records (needs the unlocked key, so it happens here).
    $syncedExams = Spr::syncExams($classSlug);
    if ($syncedExams > 0 && $method === 'GET' && $n === 4) {
        flash('success', I18n::ui('{n} exam submissions added as records.', ['n' => $syncedExams]));
    }
    // Student list
    if ($n === 4 && $method === 'GET') {
        View::render('admin/spr_students', [
            'title' => I18n::ui('Student progress records'),
            'classSlug' => $classSlug,
            'classTitle' => $classTitle,
            'students' => Spr::listStudents($classSlug),
        ]);
        exit;
    }

    // Add students: one per line
    if ($n === 5 && $decoded[4] === 'students' && $method === 'POST') {
        requireCsrf();
        $result = Spr::addStudents($classSlug, (string)($_POST['names'] ?? ''));
        $msg = I18n::ui('{n} students added.', ['n' => $result['added']]);
        if ($result['skipped'] > 0) {
            $msg .= ' ' . I18n::ui('{n} skipped (already in the class or repeated).', ['n' => $result['skipped']]);
        }
        flash($result['added'] > 0 ? 'success' : 'error', $result['added'] > 0 || $result['skipped'] > 0 ? $msg : I18n::ui('No student names entered.'));
        redirect($sprBase);
    }

    if ($n >= 6 && $decoded[4] === 'students') {
        $studentId = $decoded[5];
        $student = Spr::getStudent($classSlug, $studentId);
        if ($student === null) {
            notFound();
        }
        $studentUrl = $sprBase . '/students/' . rawurlencode($studentId);

        // One student: topic picker, or the records of one topic.
        if ($n === 6 && $method === 'GET') {
            $topics = Storage::listTopics($classSlug);
            $topicSlug = (string)($_GET['topic'] ?? '');
            $topic = null;
            foreach ($topics as $t) {
                if ($t['slug'] === $topicSlug) {
                    $topic = $t;
                }
            }
            View::render('admin/spr_student', [
                'title' => $student['name'],
                'classSlug' => $classSlug,
                'classTitle' => $classTitle,
                'student' => $student,
                'studentUrl' => $studentUrl,
                'sprBase' => $sprBase,
                'topics' => $topics,
                'counts' => Spr::recordCounts($classSlug, $studentId),
                'topic' => $topic,
                'records' => $topic === null ? [] : Spr::listRecords($classSlug, $studentId, $topic['slug']),
            ]);
            exit;
        }

        if ($n === 7 && $decoded[6] === 'rename' && $method === 'POST') {
            requireCsrf();
            Spr::renameStudent($classSlug, $studentId, (string)($_POST['name'] ?? ''));
            flash('success', I18n::ui('Student renamed.'));
            redirect($studentUrl);
        }

        if ($n === 7 && $decoded[6] === 'delete' && $method === 'POST') {
            requireCsrf();
            Spr::deleteStudent($classSlug, $studentId);
            flash('success', I18n::ui('Student deleted.'));
            redirect($sprBase);
        }

        // Records
        if ($n >= 7 && $decoded[6] === 'records' && $method === 'POST') {
            requireCsrf();
            $topicSlug = (string)($_POST['topic'] ?? '');
            if (!in_array($topicSlug, array_column(Storage::listTopics($classSlug), 'slug'), true)) {
                notFound();
            }
            $back = $studentUrl . '?topic=' . rawurlencode($topicSlug);
            if ($n === 7) {
                Spr::addRecord($classSlug, $studentId, $topicSlug, (string)($_POST['text'] ?? ''));
                flash('success', I18n::ui('Record added.'));
                redirect($back);
            }
            $recordId = $decoded[7];
            // The record must belong to this student and topic.
            $owned = array_column(Spr::listRecords($classSlug, $studentId, $topicSlug), 'id');
            if (!in_array($recordId, $owned, true)) {
                notFound();
            }
            if ($n === 9 && $decoded[8] === 'edit') {
                Spr::editRecord($classSlug, $recordId, (string)($_POST['text'] ?? ''));
                flash('success', I18n::ui('Record saved.'));
                redirect($back);
            }
            if ($n === 9 && $decoded[8] === 'delete') {
                Spr::deleteRecord($classSlug, $recordId);
                flash('success', I18n::ui('Record deleted.'));
                redirect($back);
            }
        }
    }
} catch (StorageException $e) {
    if ($method !== 'POST') {
        // Never redirect on GET: a data problem would loop.
        http_response_code(500);
        View::render('admin/spr_locked', ['title' => I18n::ui('Student progress records'), 'classSlug' => $classSlug, 'classTitle' => $classTitle, 'error' => $e->getMessage()]);
        exit;
    }
    flash('error', $e->getMessage());
    redirect(isset($studentUrl) ? $studentUrl : $sprBase);
}

notFound();
