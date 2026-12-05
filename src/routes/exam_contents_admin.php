<?php
// Teacher's exam content library: /admin/exam-contents. Included from
// public/index.php after the /admin login guard.

if (count($decoded) < 2 || $decoded[0] !== 'admin' || $decoded[1] !== 'exam-contents') {
    return;
}

if (count($decoded) === 2 && $method === 'GET') {
    $usage = [];
    foreach (Exams::allExams() as $e) {
        if (!empty($e['contentId'])) {
            $usage[$e['contentId']] = ($usage[$e['contentId']] ?? 0) + 1;
        }
    }
    View::render('admin/exam_contents', ['title' => I18n::ui('Exam content library'), 'contents' => Exams::listContents(), 'usage' => $usage]);
    exit;
}

if (count($decoded) === 2 && $method === 'POST') {
    requireCsrf();
    try {
        $id = Exams::createContent((string)($_POST['title'] ?? ''), [], (string)($_POST['kind'] ?? 'written'));
        redirect('/admin/exam-contents/' . rawurlencode($id));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
        redirect('/admin/exam-contents');
    }
}

$contentId = $decoded[2] ?? '';
$content = $contentId === '' ? null : Exams::getContent($contentId);
if ($content === null) {
    notFound();
}
$contentBase = '/admin/exam-contents/' . rawurlencode($contentId);
$variant = Exams::resolveVariant($content, (string)($_GET['v'] ?? $_POST['variant'] ?? ''));
// When the editor is opened from an exam's Questions tab, stay on that tab after every action.
$ret = (string)($_POST['return'] ?? $_GET['return'] ?? '');
if (!preg_match('#^/admin/classes/[^/?\#]+/exams/[^/?\#]+/questions$#', $ret)) {
    $ret = '';
}
$editBase = $ret !== '' ? $ret : $contentBase;
$variantBase = $editBase . '?v=' . $variant;

if (count($decoded) === 3 && $method === 'GET') {
    View::render('admin/exam_content_edit', [
        'title' => $content['title'],
        'content' => $content,
        'variant' => $variant,
        'questions' => Exams::variantQuestions($content, $variant),
        'usedBy' => Exams::contentUsage($contentId),
        'types' => Exams::typesForKind($content['kind']),
    ]);
    exit;
}

if (count($decoded) === 4 && $decoded[3] === 'save' && $method === 'POST') {
    requireCsrf();
    $questions = json_decode((string)($_POST['questions'] ?? '[]'), true);
    try {
        Exams::saveContent($contentId, (string)($_POST['title'] ?? ''), is_array($questions) ? $questions : [], $variant);
        flash('success', I18n::ui('Exam content saved.'));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
    }
    redirect($variantBase);
}

// Variants: add (blank or a copy of one), delete, JSON export / import.
if (count($decoded) === 5 && $decoded[3] === 'variants' && $decoded[4] === 'add' && $method === 'POST') {
    requireCsrf();
    $from = (string)($_POST['copy_from'] ?? '');
    try {
        $new = Exams::addVariant($contentId, $from === '' ? null : $from);
        flash('success', I18n::ui('Variant {v} added.', ['v' => $new]));
        redirect($editBase . '?v=' . $new);
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
        redirect($variantBase);
    }
}

if (count($decoded) === 5 && $decoded[3] === 'variants' && $decoded[4] === 'delete' && $method === 'POST') {
    requireCsrf();
    try {
        Exams::deleteVariant($contentId, $variant);
        flash('success', I18n::ui('Variant {v} deleted.', ['v' => $variant]));
        redirect($editBase);
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
        redirect($variantBase);
    }
}

if (count($decoded) === 5 && $decoded[3] === 'variants' && $decoded[4] === 'export' && $method === 'GET') {
    $json = json_encode(Exams::exportVariant($content, $variant), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $contentId) . '-variant-' . $variant . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    echo $json;
    exit;
}

if (count($decoded) === 5 && $decoded[3] === 'variants' && $decoded[4] === 'import' && $method === 'POST') {
    requireCsrf();
    try {
        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ($f['size'] ?? 0) > 5 * 1024 * 1024) {
            throw new StorageException(I18n::ui('Choose a JSON file (up to 5 MB).'));
        }
        $n = Exams::importVariant($contentId, $variant, (string)file_get_contents($f['tmp_name']), ($_POST['mode'] ?? 'replace') !== 'append');
        flash('success', I18n::ui('{n} question(s) imported into variant {v}.', ['n' => $n, 'v' => $variant]));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
    }
    redirect($variantBase);
}

if (count($decoded) === 4 && $decoded[3] === 'duplicate' && $method === 'POST') {
    requireCsrf();
    $newTitle = trim((string)($_POST['title'] ?? ''));
    if ($newTitle === '') {
        $newTitle = $content['title'] . ' (copy)';
    }
    try {
        $copy = Exams::duplicateContent($content, mb_substr($newTitle, 0, 200));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
        redirect($contentBase);
    }
    flash('success', I18n::ui('Exam content duplicated.'));
    redirect('/admin/exam-contents/' . rawurlencode($copy));
}

if (count($decoded) === 4 && $decoded[3] === 'delete' && $method === 'POST') {
    requireCsrf();
    try {
        Exams::deleteContent($contentId);
        flash('success', I18n::ui('Exam content deleted.'));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
        redirect($contentBase);
    }
    redirect('/admin/exam-contents');
}

notFound();
