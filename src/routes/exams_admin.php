<?php
// Teacher-facing exam routes. Included from public/index.php after the
// /admin login guard, so every route here already requires a logged-in teacher.

// Old per-class URLs (/admin/classes/<class>/exams/<exam>/...) now live at /admin/exams/<exam>/...
if (count($decoded) >= 4 && $decoded[0] === 'admin' && $decoded[1] === 'classes' && $decoded[3] === 'exams' && $method === 'GET') {
    redirect(($decoded[4] ?? '') === '' ? '/admin/exams' : '/admin/exams/' . implode('/', array_map('rawurlencode', array_slice($decoded, 4))));
}

if (count($decoded) < 2 || $decoded[0] !== 'admin' || $decoded[1] !== 'exams') {
    return;
}

/**
 * Reads the "who takes the exam" selector. Returns false when the form did not offer it (student
 * records locked: keep the exam's roster as it is), null for free choice, or the roster snapshot.
 */
function rosterFromPost()
{
    $mode = (string)($_POST['roster_mode'] ?? '');
    if ($mode === 'free') {
        return null;
    }
    if ($mode !== 'class') {
        return false;
    }
    $class = (string)($_POST['roster_class'] ?? '');
    $topic = (string)(($_POST['roster_topic'] ?? [])[$class] ?? '');
    $ids = (array)(($_POST['roster_students'] ?? [])[$class] ?? []);
    $known = Storage::classExists($class) && in_array($topic, array_column(Storage::listTopics($class), 'slug'), true);
    $students = $known ? array_values(array_filter(Spr::listStudents($class), fn($s) => in_array($s['id'], $ids, true))) : [];
    if (!$students) {
        throw new StorageException(I18n::ui('Choose a class, a topic and at least one student.'));
    }
    return ['class' => $class, 'topic' => $topic, 'students' => $students];
}

// All exams: /admin/exams --------------------------------------------------
if (count($decoded) === 2) {
    if ($method === 'POST') {
        requireCsrf();
        try {
            $roster = rosterFromPost();
            $id = Exams::createExam(
                (string)($_POST['title'] ?? ''),
                (string)($_POST['content_id'] ?? ''),
                (string)($_POST['lang'] ?? '')
            );
            if ($roster) {
                Exams::setRoster($id, $roster);
            }
            redirect('/admin/exams/' . rawurlencode($id));
        } catch (StorageException $e) {
            flash('error', $e->getMessage());
            redirect('/admin/exams?new=1');
        }
    }

    $rows = [];
    foreach (Exams::listExams() as $e) {
        $e['stats'] = Exams::submissionStats($e['id']);
        $rows[] = $e;
    }
    View::render('admin/exams_all', [
        'title' => I18n::ui('Exams'),
        'rows' => $rows,
        'contents' => Exams::listContents(),
        'languages' => I18n::available(),
        'openNew' => isset($_GET['new']),
        'rosterOptions' => Spr::isUnlocked() ? Spr::rosterOptions() : null,
    ]);
    exit;
}

// Everything below is about one exam.
$examId = $decoded[2];
$exam = Exams::getExam($examId);
if ($exam === null) {
    notFound();
}
$examBase = '/admin/exams/' . rawurlencode($examId);

if (count($decoded) === 3 && $method === 'GET') {
    View::render('admin/exam_edit', [
        'title' => $exam['title'],
        'exam' => $exam,
        'languages' => I18n::available(),
        'contents' => Exams::listContents(),
        'submissionCount' => Exams::submissionCount($examId),
        'rosterOptions' => Spr::isUnlocked() ? Spr::rosterOptions() : null,
    ]);
    exit;
}

if (count($decoded) >= 4 && $decoded[3] === 'questions') {
    $content = !empty($exam['contentId']) ? Exams::getContent($exam['contentId']) : null;

    if (count($decoded) === 4 && $method === 'GET') {
        if ($content === null) {
            View::render('admin/exam_questions_empty', [
                'title' => $exam['title'],
                'exam' => $exam,
                'contents' => Exams::listContents(),
                'tab' => 'questions',
            ]);
            exit;
        }
        $variant = Exams::resolveVariant($content, (string)($_GET['v'] ?? ''));
        View::render('admin/exam_content_edit', [
            'title' => $exam['title'],
            'content' => $content,
            'variant' => $variant,
            'questions' => Exams::variantQuestions($content, $variant),
            'usedBy' => Exams::contentUsage($content['id']),
            'types' => Exams::typesForKind($content['kind']),
            'examCtx' => ['exam' => $exam, 'url' => $examBase . '/questions'],
        ]);
        exit;
    }

    if (count($decoded) === 5 && $decoded[4] === 'create' && $method === 'POST') {
        requireCsrf();
        try {
            $kind = (string)($_POST['kind'] ?? 'written');
            $cid = Exams::createContent((string)($_POST['title'] ?? $exam['title']) ?: $exam['title'], [], $kind);
            Exams::attachContent($examId, $cid);
        } catch (StorageException $e) {
            flash('error', $e->getMessage());
        }
        redirect($examBase . '/questions');
    }
    if (count($decoded) === 5 && $decoded[4] === 'attach' && $method === 'POST') {
        requireCsrf();
        try {
            Exams::attachContent($examId, (string)($_POST['content_id'] ?? ''));
        } catch (StorageException $e) {
            flash('error', $e->getMessage());
        }
        redirect($examBase . '/questions');
    }
    notFound();
}

if (count($decoded) === 4 && $decoded[3] === 'save' && $method === 'POST') {
    requireCsrf();
    try {
        $roster = rosterFromPost();
        $codes = isset($_POST['generate']) || !is_array($_POST['codes'] ?? null) ? [] : array_map('strval', $_POST['codes']);
        Exams::saveExam(
            $examId,
            (string)($_POST['title'] ?? ''),
            !empty($_POST['published']),
            ['monitor' => !empty($_POST['monitor']), 'fullscreen' => !empty($_POST['fullscreen']), 'timeLimitMin' => (int)($_POST['time_limit'] ?? 0)],
            (string)($_POST['lang'] ?? ''),
            (string)($_POST['content_id'] ?? ''),
            $codes
        );
        if ($roster !== false) {
            Exams::setRoster($examId, $roster);
        }
        flash('success', I18n::ui('Exam saved.'));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
    }
    redirect($examBase);
}

if (count($decoded) === 4 && $decoded[3] === 'delete' && $method === 'POST') {
    requireCsrf();
    Exams::deleteExam($examId);
    flash('success', I18n::ui('Exam deleted.'));
    redirect('/admin/exams');
}

if (count($decoded) === 4 && $decoded[3] === 'submissions' && $method === 'GET') {
    View::render('admin/submissions', [
        'title' => $exam['title'] . ' · ' . I18n::ui('Submissions'),
        'exam' => $exam,
        'maxScores' => array_map(fn($k) => Exams::maxScore(Exams::getExam($examId, $k)), array_combine($exam['variantKeys'], $exam['variantKeys'])),
        'submissions' => Exams::listSubmissions($examId),
        'tab' => 'results',
    ]);
    exit;
}

// Export selected submissions as a ZIP, streamed to the client (nothing is kept on the server).
if (count($decoded) === 5 && $decoded[3] === 'submissions' && $decoded[4] === 'export' && $method === 'POST') {
    requireCsrf();
    $ids = array_values(array_filter((array)($_POST['sids'] ?? []), 'is_string'));
    try {
        @set_time_limit(0);
        SubmissionExport::stream($examId, $ids);
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
        redirect($examBase . '/submissions');
    }
    exit;
}

// One submission ---------------------------------------------------------
if (count($decoded) >= 5 && $decoded[3] === 'submissions') {
    $sid = $decoded[4];
    $sub = Exams::getSubmission($examId, $sid);
    if ($sub === null) {
        notFound();
    }
    $subBase = $examBase . '/submissions/' . rawurlencode($sid);
    $exam = Exams::getExam($examId, $sub['variant'] ?? null); // the variant this student sat

    if (count($decoded) === 5 && $method === 'GET') {
        View::render('admin/submission', [
            'title' => $sub['lastName'] . ' ' . $sub['firstName'],
            'exam' => $exam,
            'sub' => $sub,
            'liveDraft' => $sub['status'] === 'working' ? (Exams::readDraft($examId, $sid) ?? ['answers' => []]) : ['answers' => []],
            'maxScore' => Exams::maxScore($exam),
            'rosterOptions' => Spr::isUnlocked() ? Spr::rosterOptions() : null,
        ]);
        exit;
    }

    // Attach the submission to a class student (any exam), move it to another student, or detach it.
    if (count($decoded) === 6 && $decoded[5] === 'assign' && $method === 'POST') {
        requireCsrf();
        try {
            if (!Spr::isUnlocked()) {
                throw new StorageException(I18n::ui('Student records are locked. Log out and log in again to unlock them.'));
            }
            if (($_POST['student'] ?? '') === '') {
                Spr::assignSubmission($examId, $sid, null, null, null);
                flash('success', I18n::ui('Submission detached from the student.'));
            } else {
                $class = (string)($_POST['class'] ?? '');
                Spr::assignSubmission($examId, $sid, $class, (string)$_POST['student'], (string)(($_POST['topic'] ?? [])[$class] ?? ''));
                flash('success', I18n::ui('Submission assigned to the student.'));
            }
        } catch (StorageException $e) {
            flash('error', $e->getMessage());
        }
        redirect($subBase);
    }

    if (count($decoded) === 6 && $decoded[5] === 'save' && $method === 'POST') {
        requireCsrf();
        $scores = [];
        $given = is_array($_POST['score'] ?? null) ? $_POST['score'] : [];
        foreach ($exam['questions'] as $q) {
            $v = trim((string)($given[$q['id']] ?? ''));
            $v = str_replace(',', '.', $v);
            // Blank = not scored yet. Scores are not capped at the question's
            // points so teachers can award bonus points.
            $scores[$q['id']] = $v !== '' && is_numeric($v) ? round((float)$v, 2) : null;
        }
        $action = (string)($_POST['action'] ?? 'save');
        $comment = mb_substr((string)($_POST['comment'] ?? ''), 0, 5000);
        // Locked read-modify-write: a late beacon/heartbeat cannot be lost or overwrite the marks.
        Exams::mutateSubmission($examId, $sid, function (array $sub) use ($scores, $comment, $action): array {
            $sub['scores'] = $scores;
            $sub['comment'] = $comment;
            if ($sub['status'] !== 'working') {
                if ($action === 'mark') {
                    $sub['status'] = 'marked';
                    $sub['markedAt'] = time();
                } elseif ($action === 'unmark') {
                    $sub['status'] = 'submitted';
                }
            }
            return $sub;
        });
        flash('success', $action === 'mark' ? I18n::ui('Saved and marked.') : I18n::ui('Saved.'));
        $target = $subBase;
        if ($action === 'mark') {
            $target = $examBase . '/submissions';
            $queue = array_values(array_filter(Exams::listSubmissions($examId), fn($x) => ($x['status'] ?? '') === 'submitted' && $x['id'] !== $sid));
            usort($queue, fn($x, $y) => (int)$x['submittedAt'] <=> (int)$y['submittedAt']);
            if ($queue) {
                $target = $examBase . '/submissions/' . $queue[0]['id'];
            }
        }
        redirect($target);
    }

    if (count($decoded) === 6 && $decoded[5] === 'delete' && $method === 'POST') {
        requireCsrf();
        Exams::deleteSubmission($examId, $sid);
        flash('success', I18n::ui('Submission deleted.'));
        redirect($examBase . '/submissions');
    }

    if (count($decoded) === 7 && $decoded[5] === 'files' && $method === 'GET') {
        $file = Exams::submissionFile($examId, $sid, $decoded[6]);
        if ($file === null) {
            notFound();
        }
        $name = basename($decoded[6]);
        // Student uploads are untrusted: never let the browser sniff or render
        // anything but known-safe image types.
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'");
        if ($file['inline']) {
            header('Content-Type: ' . ($file['ext'] === 'jpg' ? 'image/jpeg' : 'image/' . $file['ext']));
            header('Content-Disposition: inline; filename="' . $name . '"');
        } else {
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $name . '"');
        }
        header('Content-Length: ' . filesize($file['path']));
        readfile($file['path']);
        exit;
    }
}
