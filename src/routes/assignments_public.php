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

function assignmentsUnlocked(string $assignmentId): bool
{
    return !empty($_SESSION['assignments_unlocked'][$assignmentId]);
}

/**
 * Account check for an assignment of a login-only class (see Accounts::gates). Returns the roster entry
 * of the logged-in student, or null when the assignment does not require a login. Not logged in, or not
 * a member: `$problem` says why and the caller refuses.
 */
function accountAccess(array $assignment, ?string &$problem): ?array
{
    $problem = null;
    if (!Accounts::gates($assignment)) {
        return null;
    }
    $account = Accounts::current();
    if ($account === null) {
        $problem = 'login';
        return null;
    }
    $member = Accounts::memberOf($account, $assignment);
    if ($member === null) {
        $problem = 'member';
    }
    return $member;
}

/**
 * Brake on code guessing. Only WRONG codes count, and per address with a high ceiling: a whole classroom shares
 * one public address and a few typos each must never lock the room out.
 */
function codeGuessingBlocked(): bool
{
    if (!Throttle::exceeded('code-ip', ClientIp::get(), 150, 600)) {
        return false;
    }
    $_SESSION['assignments_code_notice'] = I18n::ui('Too many wrong codes from this network. Wait a few minutes and try again.');
    redirect('/');
}

function codeGuessFailed(): never
{
    Throttle::record('code-ip', ClientIp::get(), 600);
    usleep(500000);
    $_SESSION['assignments_code_error'] = true;
    redirect('/');
}

/** Attempts this browser session started or resumed: only these may be opened again once handed in. */
function ownsAttempt(string $assignmentId, string $sid): bool
{
    return !empty($_SESSION['assignments_own'][$assignmentId][$sid]);
}

function rememberAttempt(string $assignmentId, string $sid): void
{
    $own = $_SESSION['assignments_own'][$assignmentId] ?? [];
    $own[$sid] = true;
    $_SESSION['assignments_own'][$assignmentId] = array_slice($own, -20, null, true);
}

function unlockedVariant(string $assignmentId): ?string
{
    $v = $_SESSION['assignments_unlocked'][$assignmentId] ?? null;
    return is_string($v) ? $v : null; // older sessions stored `true`
}

// Free editor: a code typed with a leading "#" ("#ABC123") opens the code editor with that assignment's
// tasks, a lone "#" opens it empty. No attempt, no submission, no time limit, no guard: nothing is stored
// on the server (the student's code stays in their browser).
if ($method === 'POST' && $decoded === ['assignments', 'enter'] && str_starts_with(ltrim((string)($_POST['code'] ?? '')), '#')) {
    requireCsrf();
    codeGuessingBlocked();
    $freeCode = Assignments::normalizeCode(substr(ltrim((string)$_POST['code']), 1));
    if ($freeCode === '') {
        redirect('/assignments/free');
    }
    $freeAssignment = Assignments::findByCode($freeCode);
    if ($freeAssignment !== null && Assignments::isOpen($freeAssignment) && ($freeAssignment['kind'] ?? 'written') === 'code' && !Accounts::gates($freeAssignment)) {
        $_SESSION['assignments_free'][$freeAssignment['id']] = $freeAssignment['variant'];
        redirect('/assignments/free/' . rawurlencode($freeAssignment['id']));
    }
    codeGuessFailed();
}

// The free editor page (see above). /assignments/free = no tasks, /assignments/free/{id} = tasks of an assignment.
if ($method === 'GET' && ($decoded[0] ?? '') === 'assignments' && ($decoded[1] ?? '') === 'free' && count($decoded) <= 3) {
    $freeAssignment = null;
    if (count($decoded) === 3) {
        $freeAssignment = Assignments::getAssignment($decoded[2], $_SESSION['assignments_free'][$decoded[2]] ?? null);
        if ($freeAssignment === null || !Assignments::isOpen($freeAssignment) || ($freeAssignment['kind'] ?? 'written') !== 'code' || empty($_SESSION['assignments_free'][$decoded[2]])) {
            redirect('/');
        }
    }
    $lang = $freeAssignment !== null ? $freeAssignment['lang'] : I18n::defaultLang();
    $public = $freeAssignment !== null ? Assignments::publicAssignment($freeAssignment) : null;
    session_write_close();
    if (liveInputEnabled()) {
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Embedder-Policy: require-corp');
    }
    View::render('free', [
        'title' => $public !== null ? $public['title'] : I18n::t($lang, 'free.title'),
        'bodyClass' => 'page-exam page-free',
        'lang' => $lang,
        'free' => $public,
        'i18n' => I18n::group($lang, 'exam.') + I18n::group($lang, 'free.'),
    ]);
    exit;
}

// Enter an exam code (from the home page).
if ($method === 'POST' && $decoded === ['assignments', 'enter']) {
    requireCsrf();
    codeGuessingBlocked();
    $assignment = Assignments::findByCode((string)($_POST['code'] ?? ''));
    if ($assignment !== null && !empty($assignment['published']) && !Assignments::isOpen($assignment)) {
        // Right code, but outside its schedule: say so instead of "wrong code".
        $sched = Assignments::scheduleOf($assignment);
        $_SESSION['assignments_code_info'] = Assignments::scheduleState($assignment) === 'before'
            ? I18n::ui('This assignment opens on {when}.', ['when' => date('j. n. Y H:i', (int)$sched['opensAt'])])
            : I18n::ui('This assignment is closed.');
        redirect('/');
    }
    if ($assignment !== null && !empty($assignment['published'])) {
        accountAccess($assignment, $problem);
        if ($problem === 'login') {
            $_SESSION['assignments_code_notice'] = I18n::ui('This class needs an account. Log in to continue.');
            redirect('/');
        }
        if ($problem !== null) {
            codeGuessFailed();
        }
        // The unlocked value is the variant letter the code belongs to.
        $_SESSION['assignments_unlocked'][$assignment['id']] = $assignment['variant'];
        redirect('/assignments/' . rawurlencode($assignment['id']));
    }
    codeGuessFailed();
}

// Fresh CSRF token for an already-open exam page. After a server rebuild/restart that lost the PHP
// session, the token baked into the page no longer matches; exam.js asks here and retries once.
// Reveals nothing but the caller's own session token.
if ($method === 'GET' && $decoded === ['assignments', 'csrf']) {
    $token = Csrf::token();
    session_write_close();
    header('Cache-Control: no-store');
    jsonResponse(['ok' => true, 'token' => $token]);
}

// The sandboxed code runner page. Served by PHP rather than as a static file so its
// cross-origin isolation header can never go missing (a missing header makes the browser
// block the iframe, and Python would "load" forever). See public/assets/exam_code.js.
if ($method === 'GET' && $decoded === ['assignments', 'code-runner']) {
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
if ($method === 'GET' && count($decoded) === 2 && $decoded[0] === 'assignments') {
    $assignmentId = $decoded[1];
    $assignment = Assignments::getAssignment($assignmentId);
    if ($assignment === null || !Assignments::isOpen($assignment)) {
        notFound();
    }
    // A logged-in student who is on the roster opens the assignment without typing its code.
    $account = Accounts::current();
    $member = $account !== null ? Accounts::memberOf($account, $assignment) : null;
    if ($member !== null && !assignmentsUnlocked($assignmentId)) {
        $_SESSION['assignments_unlocked'][$assignmentId] = array_key_first($assignment['codes']) ?? 'A';
    }
    accountAccess($assignment, $problem);
    if ($problem !== null || !assignmentsUnlocked($assignmentId)) {
        redirect('/');
    }
    $assignment = Assignments::getAssignment($assignmentId, unlockedVariant($assignmentId));
    $lang = $assignment['lang'];
    if (($assignment['kind'] ?? 'written') === 'code' && liveInputEnabled()) {
        // Cross-origin isolation gives the code runner SharedArrayBuffer, which lets input() /
        // prompt() wait for a line typed in the live console. The exam page only loads same-origin
        // resources, so this is safe; images in assignment text must therefore be uploaded files.
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Embedder-Policy: require-corp');
    }
    View::render('assignment', [
        'title' => $assignment['title'],
        'bodyClass' => 'page-exam',
        'lang' => $lang,
        'assignment' => $assignment,
        'accountMember' => $member,
        'accountName' => $account !== null && Assignments::rosterOf($assignment) === null ? trim((string)($account['link']['name'] ?? '')) : '',
        'i18n' => I18n::group($lang, 'exam.'),
    ]);
    exit;
}

// Start (or resume) an attempt. Returns the exam WITHOUT correct answers.
if ($method === 'POST' && count($decoded) === 3 && $decoded[0] === 'assignments' && $decoded[2] === 'start') {
    [, $assignmentId] = $decoded;
    if (!Csrf::verify($_POST['csrf_token'] ?? null)) {
        jsonResponse(['ok' => false, 'error' => 'csrf'], 400);
    }
    $assignment = Assignments::getAssignment($assignmentId);
    if ($assignment === null || !Assignments::isOpen($assignment)) {
        jsonResponse(['ok' => false, 'error' => 'unavailable'], 403);
    }
    // Login-only class: the student is whoever the account is linked to, never someone chosen in the form.
    accountAccess($assignment, $problem);
    $account = Accounts::current();
    // A logged-in student who is on the roster (or, for a free-name assignment, has a known name) is never asked who they are.
    $member = $account !== null ? Accounts::memberOf($account, $assignment) : null;
    $accountName = $account !== null && Assignments::rosterOf($assignment) === null ? trim((string)($account['link']['name'] ?? '')) : '';
    if ($problem !== null) {
        jsonResponse(['ok' => false, 'error' => 'unavailable'], 403);
    }
    $resume = (string)($_POST['resume'] ?? '');
    $sub = $resume !== '' ? Assignments::getSubmission($assignmentId, $resume) : null;
    $isExam = Assignments::typeOf($assignment) === 'exam';
    // An exam attempt can only be resumed while it is unfinished. Classwork and homework can be reopened
    // any time (a finished one just shows read-only).
    if ($sub !== null && $member !== null && ($sub['studentId'] ?? null) !== $member['id']) {
        jsonResponse(['ok' => false, 'error' => 'unavailable'], 403);
    }
    if ($sub !== null && ($sub['status'] === 'working' || !$isExam)) {
        // Resuming: the attempt's random id is the credential.
        $sid = $sub['id'];
        rememberAttempt($assignmentId, $sid);
        $assignment = Assignments::getAssignment($assignmentId, $sub['variant'] ?? null);
    } else {
        $sub = null;
        if (!assignmentsUnlocked($assignmentId)) {
            jsonResponse(['ok' => false, 'error' => 'unavailable'], 403);
        }
        try {
            $student = null;
            $roster = Assignments::rosterOf($assignment);
            if ($roster !== null) {
                foreach ($roster['students'] as $rosterStudent) {
                    if ($rosterStudent['id'] === (string)($_POST['student_id'] ?? '')) {
                        $student = $rosterStudent + ['class' => $roster['class']];
                    }
                }
                if ($member !== null) {
                    $student = $member; // {id, name, class}
                }
                if ($student === null) {
                    throw new StorageException(I18n::ui('Choose your name from the list.'));
                }
            }
            $first = (string)($_POST['first_name'] ?? '');
            $last = (string)($_POST['last_name'] ?? '');
            if ($student !== null) {
                [$first, $last] = Assignments::splitName((string)$student['name']);
            } elseif ($accountName !== '') {
                [$first, $last] = Assignments::splitName($accountName);
            }
            // Someone coming back (new browser, cleared storage): find their attempt by name.
            $sub = Assignments::findSubmissionFor($assignment, $first, $last, $student);
            if ($sub !== null && ($sub['status'] ?? 'working') !== 'working' && $member === null && !ownsAttempt($assignmentId, $sub['id'])) {
                // Anyone who knows the code and a classmate's name could otherwise read that classmate's handed-in
                // work. A finished attempt only comes back to the browser that started it (or a logged-in member).
                throw new StorageException(I18n::ui('This work was already handed in. Ask your teacher if you need to see or change it.'));
            }
            if ($sub !== null) {
                $sid = $sub['id'];
            } else {
                // Every attempt is a file: bound how many one browser, one network and one assignment can create.
                // The network ceiling is far above a class (everybody starts within minutes of the same address).
                $made = $_SESSION['assignments_made'][$assignmentId] ?? 0;
                if ($made >= 10 || !Throttle::allow('start-ip', ClientIp::get(), 300, 600) || Assignments::attemptCount($assignmentId) >= 3000) {
                    throw new StorageException(I18n::ui('Too many attempts were started. Wait a moment and try again, or tell your teacher.'));
                }
                $_SESSION['assignments_made'][$assignmentId] = $made + 1;
                $sid = Assignments::createSubmission($assignmentId, $first, $last, unlockedVariant($assignmentId), $student);
                $sub = Assignments::getSubmission($assignmentId, $sid);
            }
            rememberAttempt($assignmentId, $sid);
        } catch (StorageException $e) {
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        $assignment = Assignments::getAssignment($assignmentId, $sub['variant'] ?? null);
    }
    $readOnly = ($sub['status'] ?? 'working') !== 'working';
    $deadline = $readOnly ? null : Assignments::deadlineAt($assignment, $sub);
    $out = [
        'ok' => true,
        'submissionId' => $sid,
        'startedAt' => $sub['startedAt'],
        'serverTime' => time(),
        'deadlineAt' => $deadline,
        'readOnly' => $readOnly,
        'assignment' => Assignments::publicAssignment($assignment),
        // Code autosaved on the server (code exams): {questionId: {code, at}}.
        'drafts' => (object)((Assignments::readDraft($assignmentId, $sid)['answers'] ?? [])),
    ];
    if (!$isExam || (!$readOnly && !empty($sub['unlockedAt']))) {
        // Classwork/homework, or an exam the teacher reopened: the saved answers come back so the work can
        // be continued (or looked at again). An ordinary exam never gets its answers back.
        $out['answers'] = (object)Assignments::answersForStudent($assignment, $sub);
        $out['drafts'] = (object)[];
    }
    jsonResponse($out);
}

// Time check (exams): the browser asks once a minute and when its timer reaches zero, so extra time the
// teacher granted meanwhile shows up. Returns the absolute deadline on the server's clock.
if ($method === 'POST' && count($decoded) === 4 && $decoded[0] === 'assignments' && $decoded[2] === 'time') {
    [, $assignmentId, , $sid] = $decoded;
    $csrfOk = Csrf::verify($_POST['csrf_token'] ?? null);
    session_write_close();
    $sub = $csrfOk ? Assignments::getSubmission($assignmentId, $sid) : null;
    $assignment = $sub !== null ? Assignments::getAssignment($assignmentId, $sub['variant'] ?? null) : null;
    if ($assignment === null || ($sub['status'] ?? '') !== 'working') {
        jsonResponse(['ok' => false], 404);
    }
    jsonResponse(['ok' => true, 'serverTime' => time(), 'deadlineAt' => Assignments::deadlineAt($assignment, $sub)]);
}

// A drawing the student saved earlier (classwork/homework only; exam answers are never shown back).
if ($method === 'GET' && count($decoded) === 5 && $decoded[0] === 'assignments' && $decoded[2] === 'file') {
    [, $assignmentId, , $sid, $name] = $decoded;
    session_write_close();
    $assignment = Assignments::getAssignment($assignmentId);
    $fileSub = $assignment !== null ? Assignments::getSubmission($assignmentId, $sid) : null;
    $mayView = $assignment !== null && (Assignments::typeOf($assignment) !== 'exam' || (($fileSub['status'] ?? '') === 'working' && !empty($fileSub['unlockedAt'])));
    $file = $mayView && preg_match('/^[A-Za-z0-9_-]+\.png$/', $name)
        ? Assignments::submissionFile($assignmentId, $sid, $name) : null;
    if ($file === null) {
        notFound();
    }
    header('Content-Type: image/png');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($file['path']);
    exit;
}

// Browser telemetry: `heartbeat` pings while the exam is open, and sendBeacon events while the page is closing.
if ($method === 'POST' && count($decoded) === 4 && $decoded[0] === 'assignments' && $decoded[2] === 'event') {
    [, $assignmentId, , $sid] = $decoded;
    $csrfOk = Csrf::verify($_POST['csrf_token'] ?? null);
    session_write_close(); // release the session lock: nothing below needs it
    if ($csrfOk && ($_POST['type'] ?? '') === 'heartbeat') {
        Assignments::addHeartbeat($assignmentId, $sid, ($_POST['guard'] ?? '') === '1');
    } elseif ($csrfOk) {
        Assignments::addBeaconEvent($assignmentId, $sid, (string)($_POST['type'] ?? ''), json_decode((string)($_POST['detail'] ?? 'null'), true));
    }
    http_response_code(204);
    exit;
}

// Code autosave: POST {payload: JSON {questionId: code}} for the assignments changed since the last save.
// Hot path with ~50 students typing at once: it touches only the student's own draft file (no shared
// lock, no session lock) and answers 204-sized JSON. See Assignments::saveDraft().
if ($method === 'POST' && count($decoded) === 4 && $decoded[0] === 'assignments' && $decoded[2] === 'save') {
    [, $assignmentId, , $sid] = $decoded;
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
        $at = Assignments::saveDraft($assignmentId, $sid, $codes);
    } catch (StorageException $e) {
        jsonResponse(['ok' => false, 'error' => 'storage'], 500);
    }
    // null = refused (too frequent, submitted, unknown): the browser just tries again later.
    jsonResponse($at === null ? ['ok' => false, 'error' => 'retry'] : ['ok' => true, 'at' => $at], $at === null ? 429 : 200);
}

// Final submission: one multipart POST with all answers and files.
if ($method === 'POST' && count($decoded) === 4 && $decoded[0] === 'assignments' && $decoded[2] === 'submit') {
    [, $assignmentId, , $sid] = $decoded;
    if (!Csrf::verify($_POST['csrf_token'] ?? null)) {
        jsonResponse(['ok' => false, 'error' => 'csrf'], 400);
    }
    $payload = json_decode((string)($_POST['payload'] ?? ''), true);
    if (!is_array($payload)) {
        jsonResponse(['ok' => false, 'error' => I18n::ui('Bad request.')], 400);
    }
    try {
        Assignments::submit($assignmentId, $sid, $payload, $_FILES);
    } catch (StorageException $e) {
        jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
    }
    // Deliberately no score in the response.
    jsonResponse(['ok' => true]);
}
