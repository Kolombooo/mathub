<?php
// Teacher-facing exam routes. Included from public/index.php after the
// /admin login guard, so every route here already requires a logged-in teacher.

// Exams across all classes: /admin/exams -------------------------------
if (count($decoded) === 2 && $decoded[0] === 'admin' && $decoded[1] === 'exams') {
    $lessonsOf = function (string $slug): array {
        $out = [];
        foreach (Storage::listTopics($slug) as $t) {
            foreach (Storage::listMaterials($slug, $t['slug']) as $m) {
                $out[] = ['value' => $t['slug'] . '/' . $m['slug'], 'topic' => $t['title'], 'title' => $m['title']];
            }
        }
        return $out;
    };

    if ($method === 'POST') {
        requireCsrf();
        $cs = (string)($_POST['class'] ?? '');
        try {
            if (Storage::getClassTitle($cs) === null) {
                throw new StorageException(I18n::ui('Choose a class.'));
            }
            $id = Exams::createExam(
                $cs,
                (string)($_POST['title'] ?? ''),
                Exams::parseLesson($cs, (string)($_POST['lesson'] ?? '')),
                (string)($_POST['content_id'] ?? '')
            );
            redirect('/admin/classes/' . rawurlencode($cs) . '/exams/' . rawurlencode($id));
        } catch (StorageException $e) {
            flash('error', $e->getMessage());
            redirect('/admin/exams?class=' . rawurlencode($cs) . '&new=1');
        }
    }

    $classes = Storage::listClasses();
    $filter = (string)($_GET['class'] ?? '');
    if (!in_array($filter, array_column($classes, 'slug'), true)) {
        $filter = '';
    }
    $rows = [];
    $lessons = [];
    foreach ($classes as $c) {
        $lessons[$c['slug']] = $lessonsOf($c['slug']);
        foreach (Exams::listExams($c['slug']) as $e) {
            $e['classTitle'] = $c['title'];
            $e['stats'] = Exams::submissionStats($c['slug'], $e['id']);
            $rows[] = $e;
        }
    }
    View::render('admin/exams_all', [
        'title' => I18n::ui('Exams'),
        'classes' => $classes,
        'filter' => $filter,
        'rows' => $rows,
        'lessons' => $lessons,
        'contents' => Exams::listContents(),
        'preselect' => (string)($_GET['lesson'] ?? ''),
        'openNew' => isset($_GET['new']) || isset($_GET['lesson']),
    ]);
    exit;
}

if (count($decoded) < 4 || $decoded[0] !== 'admin' || $decoded[1] !== 'classes') {
    return;
}

$classSlug = $decoded[2];
$classTitle = Storage::getClassTitle($classSlug);
$base = '/admin/classes/' . rawurlencode($classSlug);

// Class-level settings (language) -------------------------------------
if ($method === 'POST' && count($decoded) === 4 && $decoded[3] === 'language') {
    requireCsrf();
    try {
        Storage::setClassLang($classSlug, (string)($_POST['lang'] ?? ''));
        flash('success', I18n::ui('Language updated.'));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
    }
    redirect($base);
}

if ($decoded[3] !== 'exams') {
    return;
}
if ($classTitle === null) {
    notFound();
}

// The per-class list now lives in the cross-class Exams list.
if (count($decoded) === 4 && $method === 'GET') {
    $q = '?class=' . rawurlencode($classSlug);
    if (isset($_GET['lesson'])) {
        $q .= '&lesson=' . rawurlencode((string)$_GET['lesson']);
    }
    redirect('/admin/exams' . $q);
}

// Create (kept for old forms) ---------------------------------------------
if (count($decoded) === 4 && $method === 'POST') {
    requireCsrf();
    try {
        $id = Exams::createExam(
            $classSlug,
            (string)($_POST['title'] ?? ''),
            Exams::parseLesson($classSlug, (string)($_POST['lesson'] ?? '')),
            (string)($_POST['content_id'] ?? '')
        );
        redirect($base . '/exams/' . rawurlencode($id));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
        redirect('/admin/exams?class=' . rawurlencode($classSlug) . '&new=1');
    }
}

// Everything below is about one exam.
$examId = $decoded[4] ?? '';
$exam = $examId === '' ? null : Exams::getExam($classSlug, $examId);
if ($exam === null) {
    notFound();
}
$examBase = $base . '/exams/' . rawurlencode($examId);

$lessons = [];
foreach (Storage::listTopics($classSlug) as $t) {
    foreach (Storage::listMaterials($classSlug, $t['slug']) as $m) {
        $lessons[] = ['value' => $t['slug'] . '/' . $m['slug'], 'topic' => $t['title'], 'title' => $m['title']];
    }
}

if (count($decoded) === 5 && $method === 'GET') {
    View::render('admin/exam_edit', [
        'title' => $exam['title'],
        'classSlug' => $classSlug,
        'classTitle' => $classTitle,
        'exam' => $exam,
        'lessons' => $lessons,
        'contents' => Exams::listContents(),
        'submissionCount' => Exams::submissionCount($classSlug, $examId),
    ]);
    exit;
}

if (count($decoded) >= 6 && $decoded[5] === 'questions') {
    $content = !empty($exam['contentId']) ? Exams::getContent($exam['contentId']) : null;

    if (count($decoded) === 6 && $method === 'GET') {
        if ($content === null) {
            View::render('admin/exam_questions_empty', [
                'title' => $exam['title'],
                'classSlug' => $classSlug,
                'classTitle' => $classTitle,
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
            'examCtx' => ['classSlug' => $classSlug, 'classTitle' => $classTitle, 'exam' => $exam, 'url' => $examBase . '/questions'],
        ]);
        exit;
    }

    if (count($decoded) === 7 && $decoded[6] === 'create' && $method === 'POST') {
        requireCsrf();
        try {
            $kind = (string)($_POST['kind'] ?? 'written');
            $cid = Exams::createContent((string)($_POST['title'] ?? $exam['title']) ?: $exam['title'], [], $kind);
            Exams::attachContent($classSlug, $examId, $cid);
        } catch (StorageException $e) {
            flash('error', $e->getMessage());
        }
        redirect($examBase . '/questions');
    }
    if (count($decoded) === 7 && $decoded[6] === 'attach' && $method === 'POST') {
        requireCsrf();
        try {
            Exams::attachContent($classSlug, $examId, (string)($_POST['content_id'] ?? ''));
        } catch (StorageException $e) {
            flash('error', $e->getMessage());
        }
        redirect($examBase . '/questions');
    }
    notFound();
}

if (count($decoded) === 6 && $decoded[5] === 'save' && $method === 'POST') {
    requireCsrf();
    try {
        $codes = isset($_POST['generate']) || !is_array($_POST['codes'] ?? null) ? [] : array_map('strval', $_POST['codes']);
        Exams::saveExam(
            $classSlug,
            $examId,
            (string)($_POST['title'] ?? ''),
            !empty($_POST['published']),
            ['monitor' => !empty($_POST['monitor']), 'fullscreen' => !empty($_POST['fullscreen']), 'timeLimitMin' => (int)($_POST['time_limit'] ?? 0)],
            Exams::parseLesson($classSlug, (string)($_POST['lesson'] ?? '')),
            (string)($_POST['content_id'] ?? ''),
            $codes
        );
        flash('success', I18n::ui('Exam saved.'));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
    }
    redirect($examBase);
}

if (count($decoded) === 6 && $decoded[5] === 'delete' && $method === 'POST') {
    requireCsrf();
    Exams::deleteExam($classSlug, $examId);
    flash('success', I18n::ui('Exam deleted.'));
    redirect('/admin/exams?class=' . rawurlencode($classSlug));
}

if (count($decoded) === 6 && $decoded[5] === 'submissions' && $method === 'GET') {
    View::render('admin/submissions', [
        'title' => $exam['title'] . ' · ' . I18n::ui('Submissions'),
        'classSlug' => $classSlug,
        'classTitle' => $classTitle,
        'exam' => $exam,
        'maxScores' => array_map(fn($k) => Exams::maxScore(Exams::getExam($classSlug, $examId, $k)), array_combine($exam['variantKeys'], $exam['variantKeys'])),
        'submissions' => Exams::listSubmissions($classSlug, $examId),
        'tab' => 'results',
    ]);
    exit;
}

// One submission ---------------------------------------------------------
if (count($decoded) >= 7 && $decoded[5] === 'submissions') {
    $sid = $decoded[6];
    $sub = Exams::getSubmission($classSlug, $examId, $sid);
    if ($sub === null) {
        notFound();
    }
    $subBase = $examBase . '/submissions/' . rawurlencode($sid);
    $exam = Exams::getExam($classSlug, $examId, $sub['variant'] ?? null); // the variant this student sat

    if (count($decoded) === 7 && $method === 'GET') {
        View::render('admin/submission', [
            'title' => $sub['lastName'] . ' ' . $sub['firstName'],
            'classSlug' => $classSlug,
            'classTitle' => $classTitle,
            'exam' => $exam,
            'sub' => $sub,
            'liveDraft' => $sub['status'] === 'working' ? (Exams::readDraft($classSlug, $examId, $sid) ?? ['answers' => []]) : ['answers' => []],
            'maxScore' => Exams::maxScore($exam),
        ]);
        exit;
    }

    if (count($decoded) === 8 && $decoded[7] === 'save' && $method === 'POST') {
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
        Exams::mutateSubmission($classSlug, $examId, $sid, function (array $sub) use ($scores, $comment, $action): array {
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
            $queue = array_values(array_filter(Exams::listSubmissions($classSlug, $examId), fn($x) => ($x['status'] ?? '') === 'submitted' && $x['id'] !== $sid));
            usort($queue, fn($x, $y) => (int)$x['submittedAt'] <=> (int)$y['submittedAt']);
            if ($queue) {
                $target = $examBase . '/submissions/' . $queue[0]['id'];
            }
        }
        redirect($target);
    }

    if (count($decoded) === 8 && $decoded[7] === 'delete' && $method === 'POST') {
        requireCsrf();
        Exams::deleteSubmission($classSlug, $examId, $sid);
        flash('success', I18n::ui('Submission deleted.'));
        redirect($examBase . '/submissions');
    }

    if (count($decoded) === 9 && $decoded[7] === 'files' && $method === 'GET') {
        $file = Exams::submissionFile($classSlug, $examId, $sid, $decoded[8]);
        if ($file === null) {
            notFound();
        }
        $name = basename($decoded[8]);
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
