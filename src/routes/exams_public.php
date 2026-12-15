<?php
// Student-facing exam routes. Included from public/index.php (shares its scope:
// $method, $decoded, redirect(), jsonResponse(), requireCsrf(), notFound()).
//
// Students have no accounts. Each exam has its own code: entering it unlocks
// that one exam for the PHP session and leads to the name form. A randomly
// generated submission id (created when the student enters their name) is the
// only credential needed to submit.

/**
 * Live console input needs cross-origin isolation (COOP/COEP headers). It is on unless the
 * server sets MATHUB_LIVE_INPUT=0, or this browser could not start the runner while isolated
 * (exam_code.js then sets the mathub_nolive cookie and reloads: input falls back to the input box).
 */
function liveInputEnabled(): bool
{
    return getenv('MATHUB_LIVE_INPUT') !== '0' && empty($_COOKIE['mathub_nolive']);
}

function examsUnlocked(string $examId): bool
{
    return !empty($_SESSION['exams_unlocked'][$examId]);
}

function unlockedVariant(string $examId): ?string
{
    $v = $_SESSION['exams_unlocked'][$examId] ?? null;
    return is_string($v) ? $v : null; // older sessions stored `true`
}

// Enter an exam code (from the home page).
if ($method === 'POST' && $decoded === ['exams', 'enter']) {
    requireCsrf();
    $exam = Exams::findByCode((string)($_POST['code'] ?? ''));
    if ($exam !== null && !empty($exam['published'])) {
        // The unlocked value is the variant letter the code belongs to.
        $_SESSION['exams_unlocked'][$exam['id']] = $exam['variant'];
        redirect('/exams/' . rawurlencode($exam['id']));
    }
    usleep(500000); // cheap brake on code guessing
    $_SESSION['exams_code_error'] = true;
    redirect('/');
}

// The sandboxed code runner page. Served by PHP rather than as a static file so its
// cross-origin isolation header can never go missing (a missing header makes the browser
// block the iframe, and Python would "load" forever). See public/assets/exam_code.js.
if ($method === 'GET' && $decoded === ['exams', 'code-runner']) {
    session_write_close();
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header_remove('Pragma');
    header_remove('Expires');
    // The sandboxed iframe has an opaque origin, i.e. it is "cross-origin" to the exam page, so the
    // page may only embed it if it is explicitly allowed to (CORP cross-origin) and, when the page
    // is isolated, carries COEP itself.
    header('Cross-Origin-Resource-Policy: cross-origin');
    if (liveInputEnabled()) {
        header('Cross-Origin-Embedder-Policy: require-corp');
    }
    readfile(dirname(__DIR__) . '/runner/code_runner.html');
    exit;
}

// The exam page itself (questions are loaded by exam.js after the student enters a name).
if ($method === 'GET' && count($decoded) === 2 && $decoded[0] === 'exams') {
    $examId = $decoded[1];
    $exam = Exams::getExam($examId);
    if ($exam === null || empty($exam['published'])) {
        notFound();
    }
    if (!examsUnlocked($examId)) {
        redirect('/');
    }
    $exam = Exams::getExam($examId, unlockedVariant($examId));
    $lang = $exam['lang'];
    if (($exam['kind'] ?? 'written') === 'code' && liveInputEnabled()) {
        // Cross-origin isolation gives the code runner SharedArrayBuffer, which lets input() /
        // prompt() wait for a line typed in the live console. The exam page only loads same-origin
        // resources, so this is safe; images in assignment text must therefore be uploaded files.
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Embedder-Policy: require-corp');
    }
    View::render('exam', [
        'title' => $exam['title'],
        'bodyClass' => 'page-exam',
        'lang' => $lang,
        'exam' => $exam,
        'i18n' => I18n::group($lang, 'exam.'),
    ]);
    exit;
}

// Start (or resume) an attempt. Returns the exam WITHOUT correct answers.
if ($method === 'POST' && count($decoded) === 3 && $decoded[0] === 'exams' && $decoded[2] === 'start') {
    [, $examId] = $decoded;
    if (!Csrf::verify($_POST['csrf_token'] ?? null)) {
        jsonResponse(['ok' => false, 'error' => 'csrf'], 400);
    }
    $exam = Exams::getExam($examId);
    if ($exam === null || empty($exam['published'])) {
        jsonResponse(['ok' => false, 'error' => 'unavailable'], 403);
    }
    $resume = (string)($_POST['resume'] ?? '');
    $sub = $resume !== '' ? Exams::getSubmission($examId, $resume) : null;
    if ($sub !== null && $sub['status'] === 'working') {
        // Resuming an unfinished attempt: its random id is the credential.
        $sid = $sub['id'];
        $exam = Exams::getExam($examId, $sub['variant'] ?? null);
    } else {
        if (!examsUnlocked($examId)) {
            jsonResponse(['ok' => false, 'error' => 'unavailable'], 403);
        }
        try {
            $student = null;
            $roster = Exams::rosterOf($exam);
            if ($roster !== null) {
                foreach ($roster['students'] as $member) {
                    if ($member['id'] === (string)($_POST['student_id'] ?? '')) {
                        $student = $member + ['class' => $roster['class'], 'topic' => $roster['topic']];
                    }
                }
                if ($student === null) {
                    throw new StorageException(I18n::ui('Choose your name from the list.'));
                }
            }
            $sid = Exams::createSubmission($examId, (string)($_POST['first_name'] ?? ''), (string)($_POST['last_name'] ?? ''), unlockedVariant($examId), $student);
        } catch (StorageException $e) {
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        $sub = Exams::getSubmission($examId, $sid);
        $exam = Exams::getExam($examId, $sub['variant'] ?? null);
    }
    jsonResponse([
        'ok' => true,
        'submissionId' => $sid,
        'startedAt' => $sub['startedAt'],
        'serverTime' => time(),
        'exam' => Exams::publicExam($exam),
        // Code autosaved on the server (code exams): {questionId: {code, at}}.
        'drafts' => (object)((Exams::readDraft($examId, $sid)['answers'] ?? [])),
    ]);
}

// Browser telemetry: `heartbeat` pings while the exam is open, and sendBeacon events while the page is closing.
if ($method === 'POST' && count($decoded) === 4 && $decoded[0] === 'exams' && $decoded[2] === 'event') {
    [, $examId, , $sid] = $decoded;
    $csrfOk = Csrf::verify($_POST['csrf_token'] ?? null);
    session_write_close(); // release the session lock: nothing below needs it
    if ($csrfOk && ($_POST['type'] ?? '') === 'heartbeat') {
        Exams::addHeartbeat($examId, $sid, ($_POST['guard'] ?? '') === '1');
    } elseif ($csrfOk) {
        Exams::addBeaconEvent($examId, $sid, (string)($_POST['type'] ?? ''), json_decode((string)($_POST['detail'] ?? 'null'), true));
    }
    http_response_code(204);
    exit;
}

// Code autosave: POST {payload: JSON {questionId: code}} for the assignments changed since the last save.
// Hot path with ~50 students typing at once: it touches only the student's own draft file (no shared
// lock, no session lock) and answers 204-sized JSON. See Exams::saveDraft().
if ($method === 'POST' && count($decoded) === 4 && $decoded[0] === 'exams' && $decoded[2] === 'save') {
    [, $examId, , $sid] = $decoded;
    $csrfOk = Csrf::verify($_POST['csrf_token'] ?? null);
    session_write_close();
    if (!$csrfOk) {
        jsonResponse(['ok' => false, 'error' => 'csrf'], 400);
    }
    $codes = json_decode((string)($_POST['payload'] ?? ''), true);
    if (!is_array($codes) || strlen((string)$_POST['payload']) > 2 * 1024 * 1024) {
        jsonResponse(['ok' => false, 'error' => 'bad_request'], 400);
    }
    try {
        $at = Exams::saveDraft($examId, $sid, $codes);
    } catch (StorageException $e) {
        jsonResponse(['ok' => false, 'error' => 'storage'], 500);
    }
    // null = refused (too frequent, submitted, unknown): the browser just tries again later.
    jsonResponse($at === null ? ['ok' => false, 'error' => 'retry'] : ['ok' => true, 'at' => $at], $at === null ? 429 : 200);
}

// Final submission: one multipart POST with all answers and files.
if ($method === 'POST' && count($decoded) === 4 && $decoded[0] === 'exams' && $decoded[2] === 'submit') {
    [, $examId, , $sid] = $decoded;
    if (!Csrf::verify($_POST['csrf_token'] ?? null)) {
        jsonResponse(['ok' => false, 'error' => 'csrf'], 400);
    }
    $payload = json_decode((string)($_POST['payload'] ?? ''), true);
    if (!is_array($payload)) {
        jsonResponse(['ok' => false, 'error' => I18n::ui('Bad request.')], 400);
    }
    try {
        Exams::submit($examId, $sid, $payload, $_FILES);
    } catch (StorageException $e) {
        jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
    }
    // Deliberately no score in the response.
    jsonResponse(['ok' => true]);
}
