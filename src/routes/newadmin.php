<?php
// /newadmin: the Ant Design teacher dashboard (single-page app, source in frontend/).
//
// Included from public/index.php before the other routes. It serves the SPA shell for every
// /newadmin/... page and a JSON API under /newadmin/api/....
//
// DATA SAFETY: this file never touches files in content/ or data/ itself. Every read and every
// write goes through the Storage / Exams / Spr / Auth classes, so the on-disk formats are the
// ones already hosted (the classic /admin panel that used them too has been removed). Read endpoints (GET) are
// read-only: the students list files new roster-exam submissions as records, but only when some are waiting (Spr::syncAssignmentsIfPending).
// Destructive calls validate that their target exists and that slugs cannot escape their folder.

if ($decoded === [] || $decoded[0] !== 'newadmin') {
    return;
}

// ---------------------------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------------------------

function na_out($data, int $status = 200): void
{
    // Audit log: every successful teacher change (see src/Audit.php). $na_audit is set once the request is a logged-in mutation.
    global $na_audit, $method, $api, $in;
    if (is_array($na_audit ?? null) && $status < 400 && is_array($api ?? null)) {
        Audit::after((string)$method, $api, is_array($in) ? $in : [], $data, $na_audit);
        $na_audit = null;
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function na_err(string $message, int $status = 400, array $extra = []): void
{
    na_out(['error' => $message] + $extra, $status);
}

function na_body(): array
{
    static $body = null;
    if ($body === null) {
        $ctype = (string)($_SERVER['CONTENT_TYPE'] ?? '');
        if (stripos($ctype, 'application/json') !== false) {
            $data = json_decode((string)file_get_contents('php://input'), true);
            $body = is_array($data) ? $data : [];
        } else {
            $body = $_POST;
        }
    }
    return $body;
}

function na_str(array $in, string $key, string $default = ''): string
{
    return isset($in[$key]) && (is_string($in[$key]) || is_numeric($in[$key])) ? (string)$in[$key] : $default;
}

/** A folder name coming from a URL or request body: no separators, no dot-names, never empty. */
function na_slug(string $slug): string
{
    if ($slug === '' || $slug[0] === '.' || preg_match('#[/\\\\\x00]#', $slug) || strlen($slug) > 200) {
        na_err(I18n::ui('Not found'), 404);
    }
    return $slug;
}

function na_class(string $classSlug): array
{
    $classSlug = na_slug($classSlug);
    $title = Storage::getClassTitle($classSlug);
    if ($title === null) {
        na_err(I18n::ui('Class not found.'), 404);
    }
    return [$classSlug, $title];
}

function na_topic(string $classSlug, string $topicSlug): array
{
    [$classSlug, $classTitle] = na_class($classSlug);
    $topicSlug = na_slug($topicSlug);
    $title = Storage::getTopicTitle($classSlug, $topicSlug);
    if ($title === null) {
        na_err(I18n::ui('Topic not found.'), 404);
    }
    return [$classSlug, $classTitle, $topicSlug, $title];
}

function na_locked(): void
{
    if (!Spr::isUnlocked()) {
        na_err(I18n::ui('Student records are locked. Log out and log in again to unlock them.'), 423, ['locked' => true]);
    }
}

function na_csrf_ok(): bool
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
    return Csrf::verify(is_string($token) ? $token : null);
}

function na_mtime(string $path): ?int
{
    $t = @filemtime($path);
    return $t === false ? null : (int)$t;
}

function na_session_info(): array
{
    $loggedIn = Auth::isLoggedIn();
    return [
        'authenticated' => $loggedIn,
        'username' => $loggedIn ? Auth::username() : null,
        'name' => $loggedIn ? Auth::name() : null,
        'superuser' => $loggedIn && Auth::isSuperuser(),
        'csrf' => Csrf::token(),
        'lang' => I18n::defaultLang(),
        'languages' => I18n::available(),
        'sprUnlocked' => $loggedIn && Spr::isUnlocked(),
        'recoveryPending' => $loggedIn && Spr::pendingRecoveryCode() !== null,
        'defaultPassword' => $loggedIn && Auth::usesDefaultPassword(),
        'preferences' => $loggedIn ? (object)Preferences::all() : (object)[],
    ];
}

function na_count_materials(string $classSlug, string $topicSlug): int
{
    return count(Storage::listMaterials($classSlug, $topicSlug));
}

function na_assignment_summary(array $assignment): array
{
    $stats = Assignments::submissionStats($assignment['id']);
    $codes = [];
    foreach ($assignment['codes'] as $variant => $code) {
        $codes[] = ['variant' => $variant, 'code' => $code];
    }
    return [
        'id' => $assignment['id'],
        'title' => $assignment['title'],
        'published' => !empty($assignment['published']),
        'type' => Assignments::typeOf($assignment),
        'dueAt' => Assignments::typeOf($assignment) === 'homework' ? ($assignment['dueAt'] ?? null) : null,
        'extraMinutes' => (int)($assignment['extraMinutes'] ?? 0),
        'timeLimitMin' => (int)Assignments::settingsOf($assignment)['timeLimitMin'],
        'lang' => $assignment['lang'],
        'createdAt' => $assignment['createdAt'] ?? null,
        'paper' => !empty($assignment['contentId']) && $assignment['contentTitle'] !== null
            ? ['id' => $assignment['contentId'], 'title' => $assignment['contentTitle'], 'kind' => $assignment['kind']]
            : null,
        'codes' => $codes,
        'variantCount' => count($assignment['variantKeys']),
        'toMark' => $stats['toMark'],
        'working' => $stats['working'],
        'marked' => $stats['marked'],
        'flagged' => $stats['flagged'],
        'total' => $stats['total'],
        'rosterClass' => Assignments::rosterOf($assignment)['class'] ?? null,
        'schedule' => Assignments::scheduleOf($assignment) + ['state' => Assignments::scheduleState($assignment)],
        'grading' => Assignments::gradingOf($assignment),
    ];
}

/** Roster students with no handed-in attempt: [{id, name, state: none|working}]. Empty without a roster. */
function na_not_submitted(array $assignment): array
{
    $roster = Assignments::rosterOf($assignment);
    if ($roster === null) {
        return [];
    }
    $state = [];
    foreach (Assignments::listSubmissions($assignment['id']) as $sub) {
        $sid = (string)($sub['studentId'] ?? '');
        if ($sid === '') {
            continue;
        }
        $done = in_array($sub['status'] ?? '', ['submitted', 'marked'], true);
        $state[$sid] = $done ? 'done' : ($state[$sid] ?? 'working');
        if ($done) {
            $state[$sid] = 'done';
        }
    }
    $out = [];
    foreach ($roster['students'] as $st) {
        if (($state[$st['id']] ?? 'none') !== 'done') {
            $out[] = ['id' => $st['id'], 'name' => $st['name'], 'state' => $state[$st['id']] ?? 'none'];
        }
    }
    return $out;
}

/** One CSV cell: quoted when needed, and a leading = + - @ is defused so a name cannot become a spreadsheet formula. */
function na_csv_cell($v, string $d): string
{
    if ($v === null) {
        return '';
    }
    $v = is_float($v) ? rtrim(rtrim(number_format($v, 2, $d === ';' ? ',' : '.', ''), '0'), $d === ';' ? ',' : '.') : (string)$v;
    if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !is_numeric(str_replace(',', '.', $v))) {
        $v = "'" . $v;
    }
    return preg_match('/["\r\n' . preg_quote($d, '/') . ']/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
}

function na_results_csv(array $assignment): void
{
    $id = $assignment['id'];
    $d = ['semicolon' => ';', 'comma' => ',', 'tab' => "\t"][(string)($_POST['delimiter'] ?? 'semicolon')] ?? ';';
    $scope = in_array($_POST['scope'] ?? '', ['marked', 'finished', 'all'], true) ? $_POST['scope'] : 'finished';
    $flag = fn(string $k, bool $def) => isset($_POST[$k]) ? $_POST[$k] === '1' : $def;
    $perQuestion = $flag('perQuestion', false);
    $withPercent = $flag('percent', true);
    $withGrade = $flag('grade', true) && Assignments::gradingOf($assignment)['gradesEnabled'];
    $withLate = $flag('late', false);
    $withComment = $flag('comment', false);
    $grading = Assignments::gradingOf($assignment);

    $variants = [];
    $nq = 0;
    foreach ($assignment['variantKeys'] as $k) {
        $variants[$k] = Assignments::getAssignment($id, $k);
        $nq = max($nq, count($variants[$k]['questions'] ?? []));
    }
    $multi = count($assignment['variantKeys']) > 1;
    $head = [I18n::ui('Last name'), I18n::ui('First name')];
    if ($multi) {
        $head[] = I18n::ui('Variant');
    }
    $head[] = I18n::ui('Status');
    array_push($head, I18n::ui('Score'), I18n::ui('Max'));
    if ($withPercent) {
        $head[] = I18n::ui('Percent');
    }
    if ($withGrade) {
        $head[] = I18n::ui('Grade');
    }
    if ($withLate) {
        $head[] = I18n::ui('Late');
    }
    if ($perQuestion) {
        for ($i = 1; $i <= $nq; $i++) {
            $pts = array_values(array_unique(array_map(fn($v) => (float)($v['questions'][$i - 1]['points'] ?? -1), $variants)));
            $head[] = 'Q' . $i . (count($pts) === 1 && $pts[0] >= 0 ? ' (/' . rtrim(rtrim(number_format($pts[0], 2, '.', ''), '0'), '.') . ')' : '');
        }
    }
    $head[] = I18n::ui('Marked by');
    if ($withComment) {
        $head[] = I18n::ui('Comment');
    }

    $rows = [];
    foreach (Assignments::listSubmissions($id) as $sub) {
        $status = (string)($sub['status'] ?? 'submitted');
        if ($scope === 'marked' ? $status !== 'marked' : ($scope === 'finished' ? $status === 'working' : false)) {
            continue;
        }
        $vk = Assignments::resolveVariant(['variants' => array_map(fn($k) => ['key' => $k], $assignment['variantKeys'])], $sub['variant'] ?? null);
        $qs = $variants[$vk]['questions'] ?? [];
        $max = $variants[$vk] ? Assignments::maxScore($variants[$vk]) : 0.0;
        $score = Assignments::totalScore($sub);
        $pct = $max > 0 ? round($score / $max * 100, 1) : null;
        $row = [trim((string)$sub['lastName']), trim((string)$sub['firstName'])];
        if ($multi) {
            $row[] = $vk;
        }
        $row[] = ['working' => I18n::ui('Working'), 'submitted' => I18n::ui('To mark'), 'marked' => I18n::ui('Marked')][$status] ?? $status;
        array_push($row, round($score, 2), round($max, 2));
        if ($withPercent) {
            $row[] = $pct;
        }
        if ($withGrade) {
            $row[] = $pct === null ? null : Assignments::gradeFor($grading, $pct);
        }
        if ($withLate) {
            $row[] = !empty($sub['late']) ? I18n::ui('Yes') : '';
        }
        if ($perQuestion) {
            for ($i = 0; $i < $nq; $i++) {
                $qid = $qs[$i]['id'] ?? null;
                $v = $qid !== null ? ($sub['scores'][$qid] ?? null) : null;
                $row[] = $v === null ? null : round((float)$v, 2);
            }
        }
        $marker = na_marker($sub);
        $row[] = $marker['name'] ?? '';
        if ($withComment) {
            $row[] = (string)($sub['comment'] ?? '');
        }
        $rows[] = $row;
    }
    usort($rows, fn($a, $b) => strcasecmp((string)$a[0] . ' ' . $a[1], (string)$b[0] . ' ' . $b[1]));

    session_write_close();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9._-]/i', '_', $id) . '-results.csv"');
    header('X-Content-Type-Options: nosniff');
    echo "\xEF\xBB\xBF"; // BOM: Excel reads it as UTF-8, so Czech letters survive
    foreach (array_merge([$head], $rows) as $r) {
        echo implode($d, array_map(fn($c) => na_csv_cell($c, $d), $r)), "\r\n";
    }
}

function na_paper_summary(array $c, array $usage): array
{
    $variants = [];
    foreach ($c['variants'] as $v) {
        $variants[] = [
            'key' => $v['key'],
            'questions' => count($v['questions']),
            'points' => round(array_sum(array_map(fn($q) => (float)($q['points'] ?? 0), $v['questions'])), 2),
        ];
    }
    return [
        'id' => $c['id'],
        'title' => $c['title'],
        'kind' => $c['kind'],
        'variants' => $variants,
        'usedBy' => $usage[$c['id']] ?? 0,
        'updatedAt' => $c['updatedAt'] ?? null,
    ];
}

function na_usage_counts(): array
{
    $usage = [];
    foreach (Assignments::allAssignments() as $e) {
        if (!empty($e['contentId'])) {
            $usage[$e['contentId']] = ($usage[$e['contentId']] ?? 0) + 1;
        }
    }
    return $usage;
}

/** Number of finished or running attempts across every exam that uses this paper. */
function na_paper_submission_count(string $contentId): int
{
    $n = 0;
    foreach (Assignments::contentUsage($contentId) as $e) {
        $n += Assignments::submissionCount($e['id']);
    }
    return $n;
}

/**
 * Roster for an exam from the request body. Returns false when the request did not mention a
 * roster (keep what the exam has), null for "free choice", or the roster snapshot.
 */
function na_roster_from(array $in)
{
    $r = $in['roster'] ?? null;
    if (!is_array($r)) {
        return false;
    }
    $mode = (string)($r['mode'] ?? '');
    if ($mode === 'free') {
        return null;
    }
    if ($mode !== 'class') {
        return false;
    }
    $class = (string)($r['class'] ?? '');
    $ids = array_values(array_filter((array)($r['students'] ?? []), 'is_string'));
    $known = $class !== '' && Storage::classExists($class);
    $students = $known ? array_values(array_filter(Spr::listStudents($class), fn($s) => in_array($s['id'], $ids, true))) : [];
    if (!$students) {
        throw new StorageException(I18n::ui('Choose a class and at least one student.'));
    }
    return ['class' => $class, 'students' => $students];
}

function na_assigned_name(array $assignment, array $sub): ?array
{
    $studentId = $sub['studentId'] ?? null;
    if (empty($studentId)) {
        return null;
    }
    $class = $sub['studentClass'] ?? (Assignments::rosterOf($assignment)['class'] ?? null);
    $name = null;
    foreach (Assignments::rosterOf($assignment)['students'] ?? [] as $s) {
        if ($s['id'] === $studentId) {
            $name = $s['name'];
        }
    }
    if ($name === null && $class !== null && Spr::isUnlocked() && Storage::classExists($class)) {
        try {
            $name = Spr::getStudent($class, $studentId)['name'] ?? null;
        } catch (StorageException $e) {
            $name = null;
        }
    }
    return $name === null ? null : ['id' => $studentId, 'name' => $name, 'class' => $class];
}

/** @return array<string, mixed> what the marking screen needs about one submission */
function na_submission_view(array $assignment, array $sub): array
{
    $events = [];
    foreach ((array)($sub['events'] ?? []) as $e) {
        [$label, $flagged] = Assignments::describeEvent($e);
        $events[] = ['at' => (int)$e['at'], 'label' => $label, 'flagged' => $flagged];
    }
    return [
        'id' => $sub['id'],
        'firstName' => $sub['firstName'],
        'lastName' => $sub['lastName'],
        'variant' => $sub['variant'] ?? null,
        'status' => $sub['status'],
        'startedAt' => $sub['startedAt'] ?? null,
        'submittedAt' => $sub['submittedAt'] ?? null,
        'durationSec' => $sub['durationSec'] ?? null,
        'late' => !empty($sub['late']),
        'overtimeSec' => $sub['overtimeSec'] ?? null,
        'answers' => (object)(array)($sub['answers'] ?? []),
        'scores' => (object)(array)($sub['scores'] ?? []),
        'autoScores' => (object)(array)($sub['autoScores'] ?? []),
        'comment' => (string)($sub['comment'] ?? ''),
        'qComments' => (object)(array)($sub['qComments'] ?? []),
        'events' => $events,
        'flags' => Assignments::flagSummary($sub),
        'assigned' => na_assigned_name($assignment, $sub),
        'total' => round(Assignments::totalScore($sub), 2),
        'markedBy' => na_marker($sub),
        'markedAt' => $sub['markedAt'] ?? null,
        'outdated' => !empty($sub['outdated']),
        'previousScores' => !empty($sub['outdated']) ? (object)(array)($sub['previousScores'] ?? []) : null,
        'previousTotal' => !empty($sub['outdated']) ? round(Assignments::totalScore(['scores' => (array)($sub['previousScores'] ?? [])]), 2) : null,
    ];
}

/** Who marked a submission: the account's current name, or the name saved at the time if it was removed. */
function na_marker(array $sub): ?array
{
    if (($sub['status'] ?? '') !== 'marked' || empty($sub['markedBy'])) {
        return null;
    }
    $u = (string)$sub['markedBy'];
    $name = Auth::nameOf($u);
    return ['username' => $u, 'name' => $name !== $u ? $name : (string)($sub['markedByName'] ?? $u)];
}

// ---------------------------------------------------------------------------------------------
// SPA shell: every page under /newadmin that is not the API
// ---------------------------------------------------------------------------------------------

if (($decoded[1] ?? '') !== 'api') {
    if ($method !== 'GET') {
        notFound();
    }
    $asset = static function (string $file): ?string {
        $disk = dirname(__DIR__, 2) . '/public/assets/newadmin/' . $file;
        return is_file($disk) ? '/assets/newadmin/' . $file . '?v=' . filemtime($disk) : null;
    };
    $js = $asset('app.js');
    $css = $asset('app.css');
    header('Cache-Control: no-store');
    ?>
<!DOCTYPE html>
<html lang="<?= View::e(I18n::defaultLang()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>MatHub</title>
<?php if ($css): ?><link rel="stylesheet" href="<?= View::e($css) ?>"><?php endif; ?>
</head>
<body>
<div id="root"></div>
<?php if ($js): ?>
<script type="module" src="<?= View::e($js) ?>"></script>
<?php else: ?>
<p style="font:16px system-ui;padding:32px">The /newadmin frontend has not been built yet. Run <code>npm install &amp; npm run build</code> in the <code>frontend/</code> folder (the Docker image does this for you).</p>
<?php endif; ?>
</body>
</html>
    <?php
    exit;
}

// ---------------------------------------------------------------------------------------------
// JSON API
// ---------------------------------------------------------------------------------------------

$api = array_slice($decoded, 2);
$n = count($api);
$in = [];

if ($method !== 'GET') {
    if (!na_csrf_ok()) {
        na_err(I18n::ui('Invalid CSRF token.'), 400, ['csrf' => true]);
    }
    $in = na_body();
}

try {
    // ---- Session / auth (no login needed) ----------------------------------------------------
    if ($n === 1 && $api[0] === 'session' && $method === 'GET') {
        na_out(na_session_info());
    }

    if ($n === 1 && $api[0] === 'login' && $method === 'POST') {
        $password = na_str($in, 'password');
        // Only failures count: per address (generous, a school shares one) and per account name (a distributed guess).
        $ip = ClientIp::get();
        $user = strtolower(trim(na_str($in, 'username')));
        if (Throttle::exceeded('login-ip', $ip, 20, 900) || Throttle::exceeded('login-user', $user, 100, 900)) {
            usleep(500000);
            na_err(I18n::ui('Too many failed attempts. Try again in a few minutes.'), 429);
        }
        if (!Auth::attempt(na_str($in, 'username'), $password)) {
            Throttle::record('login-ip', $ip, 900);
            Throttle::record('login-user', $user, 900);
            usleep(300000);
            na_err(I18n::ui('Invalid username or password.'), 401);
        }
        Throttle::clear('login-ip', $ip, 900);
        // Unlocks (or on first use creates) the key for the encrypted student records.
        Spr::unlockOnLogin($password, Auth::username(), Auth::isSuperuser());
        na_out(na_session_info());
    }

    if ($n === 1 && $api[0] === 'recover' && $method === 'POST') {
        $new = na_str($in, 'newPassword');
        if (strlen($new) < 8) {
            na_err(I18n::ui('New password must be at least 8 characters.'), 422, ['field' => 'newPassword']);
        }
        $ip = ClientIp::get();
        if (Throttle::exceeded('recover-ip', $ip, 10, 900)) {
            na_err(I18n::ui('Too many failed attempts. Try again in a few minutes.'), 429);
        }
        if (!Spr::recover(na_str($in, 'code'), $new)) {
            Throttle::record('recover-ip', $ip, 900);
            usleep(500000);
            na_err(I18n::ui('Invalid recovery code.'), 422, ['field' => 'code']);
        }
        Auth::resetPassword($new);
        Spr::regenerateRecoveryCode();
        na_out(na_session_info());
    }

    if ($n === 1 && $api[0] === 'logout' && $method === 'POST') {
        Auth::logout();
        na_out(na_session_info());
    }

    // Everything else needs a logged-in teacher.
    if (!Auth::isLoggedIn()) {
        na_err(I18n::ui('Teacher login'), 401, ['authRequired' => true]);
    }
    if ($method !== 'GET') {
        $na_audit = Audit::before($method, $api);
    }

    // Audit log (superuser only).
    if ($n === 1 && $api[0] === 'audit' && $method === 'GET') {
        if (!Auth::isSuperuser()) {
            na_err(I18n::ui('Only the superuser can do this.'), 403);
        }
        na_out(Audit::read((int)($_GET['limit'] ?? 100), (int)($_GET['offset'] ?? 0), (string)($_GET['kind'] ?? ''), (string)($_GET['user'] ?? ''), (string)($_GET['q'] ?? '')) + ['users' => array_column(Auth::listUsers(), 'username')]);
    }

    // ---- Account / recovery code -------------------------------------------------------------
    if ($n === 2 && $api[0] === 'account' && $api[1] === 'password' && $method === 'POST') {
        $current = na_str($in, 'currentPassword');
        $new = na_str($in, 'newPassword');
        if (strlen($new) < 8) {
            na_err(I18n::ui('New password must be at least 8 characters.'), 422, ['field' => 'newPassword']);
        }
        if (!Auth::changePassword($current, $new)) {
            na_err(I18n::ui('Current password is incorrect.'), 422, ['field' => 'currentPassword']);
        }
        Spr::changePassword($current, $new, Auth::username(), Auth::isSuperuser());
        if (Auth::isSuperuser() && !Spr::hasKeys()) {
            // First real password: only now the student-records key and its recovery code are created.
            Spr::unlockOnLogin($new, Auth::username(), true);
        }
        na_out(na_session_info());
    }

    // Own profile: the username is fixed, the name can be changed.
    if ($n === 2 && $api[0] === 'account' && $api[1] === 'profile' && $method === 'PUT') {
        $name = trim(na_str($in, 'name'));
        if ($name === '') {
            na_err(I18n::ui('Name is required.'), 422, ['field' => 'name']);
        }
        Auth::setName(Auth::username(), $name);
        na_out(na_session_info());
    }

    // Teacher accounts (superuser only).
    if ($api[0] === 'teachers') {
        if (!Auth::isSuperuser()) {
            na_err(I18n::ui('Only the superuser can do this.'), 403);
        }
        if ($n === 1 && $method === 'GET') {
            na_out(['teachers' => Auth::listUsers()]);
        }
        if ($n === 1 && $method === 'POST') {
            $username = strtolower(trim(na_str($in, 'username')));
            $password = na_str($in, 'password');
            if (!Spr::isUnlocked()) {
                na_err(I18n::ui('Student records are locked. Log out and log in again to unlock them.'), 423);
            }
            Auth::create($username, na_str($in, 'name'), $password);
            Spr::grantUser($username, $password);
            na_out(['teachers' => Auth::listUsers()]);
        }
        if ($n === 2 && $method === 'PUT') {
            $target = strtolower($api[1]);
            $name = trim(na_str($in, 'name'));
            $password = na_str($in, 'password');
            if (!in_array($target, array_column(Auth::listUsers(), 'username'), true)) {
                na_err(I18n::ui('Not found.'), 404);
            }
            if ($name !== '') {
                Auth::setName($target, $name);
            }
            if ($password !== '') {
                if (strlen($password) < 8) {
                    na_err(I18n::ui('New password must be at least 8 characters.'), 422, ['field' => 'password']);
                }
                if ($target === Auth::username()) {
                    na_err(I18n::ui('Change your own password under Security.'), 422, ['field' => 'password']);
                }
                if (!Spr::isUnlocked()) {
                    na_err(I18n::ui('Student records are locked. Log out and log in again to unlock them.'), 423);
                }
                Auth::setPassword($target, $password);
                Spr::grantUser($target, $password);
            }
            na_out(['teachers' => Auth::listUsers()] + ['session' => na_session_info()]);
        }
        if ($n === 2 && $method === 'DELETE') {
            $target = strtolower($api[1]);
            if (!Auth::delete($target)) {
                na_err(I18n::ui('This account cannot be removed.'), 422);
            }
            Spr::revokeUser($target);
            na_out(['teachers' => Auth::listUsers()]);
        }
    }

    if ($n === 2 && $api[0] === 'recovery-code') {
        if ($api[1] === 'current' && $method === 'GET') {
            $code = Spr::pendingRecoveryCode();
            na_out(['code' => $code]);
        }
        if ($api[1] === 'acknowledge' && $method === 'POST') {
            Spr::clearPendingRecoveryCode();
            na_out(na_session_info());
        }
        if ($api[1] === 'regenerate' && $method === 'POST') {
            if (!Auth::isSuperuser()) {
                na_err(I18n::ui('Only the superuser can do this.'), 403);
            }
            na_out(['code' => Spr::regenerateRecoveryCode()] + na_session_info());
        }
    }

    // ---- Settings: Claude (MCP) connections ----------------------------------------------------
    // Lists what may use /mcp and lets the teacher approve (token) or revoke. Plain tokens are
    // shown once, at creation; only hashes are stored.
    if ($n === 1 && $api[0] === 'preferences') {
        if ($method === 'GET') {
            na_out((object)Preferences::all());
        }
        if ($method === 'PUT') {
            na_out((object)Preferences::update($in));
        }
    }

    if ($api[0] === 'languages') {
        if ($n === 1 && $method === 'GET') {
            na_out(['languages' => I18n::available()]);
        }
        if ($n === 2 && $api[1] !== '' && I18n::isAvailable($api[1])) {
            if ($method === 'GET') {
                na_out(['code' => $api[1], 'json' => I18n::raw($api[1]), 'customized' => I18n::isCustomized($api[1])]);
            }
            if ($method === 'PUT') {
                $err = I18n::saveRaw($api[1], (string)($in['json'] ?? ''));
                if ($err !== null) {
                    na_err($err, 422, ['field' => 'json']);
                }
                na_out(['code' => $api[1], 'json' => I18n::raw($api[1]), 'customized' => true]);
            }
            if ($method === 'DELETE') {
                I18n::resetCustom($api[1]);
                na_out(['code' => $api[1], 'json' => I18n::raw($api[1]), 'customized' => false]);
            }
        }
    }

    if ($api[0] === 'mcp') {
        if ($n === 1 && $method === 'GET') {
            $rows = [];
            foreach (McpToken::all() as $t) {
                $rows[] = ['id' => $t['id'], 'type' => 'token', 'name' => $t['label'], 'createdAt' => (int)$t['createdAt'], 'lastUsedAt' => $t['lastUsedAt'] ?? null];
            }
            foreach (McpOAuth::grants() as $g) {
                $rows[] = ['id' => $g['id'], 'type' => 'oauth', 'name' => $g['client'], 'createdAt' => $g['createdAt'], 'lastUsedAt' => $g['lastUsedAt']];
            }
            usort($rows, fn($a, $b) => $b['createdAt'] <=> $a['createdAt']);
            na_out(['url' => McpOAuth::baseUrl() . '/mcp', 'connections' => $rows, 'policies' => McpPolicies::describe()]);
        }
        if ($n === 2 && $api[1] === 'activity' && $method === 'GET') {
            $names = [];
            foreach (McpToken::all() as $t) {
                $names[$t['id']] = $t['label'];
            }
            foreach (McpOAuth::grants() as $g) {
                $names[$g['id']] = $g['client'];
            }
            $rows = array_map(fn($r) => $r + ['name' => $names[$r['token'] ?? ''] ?? null], McpActivity::recent(200));
            na_out(['enabled' => McpPolicies::enabled('logActivity'), 'rows' => $rows]);
        }
        if ($n === 2 && $api[1] === 'policies' && $method === 'PUT') {
            na_out(['policies' => (function () use ($in) {
                McpPolicies::update(is_array($in['policies'] ?? null) ? $in['policies'] : []);
                return McpPolicies::describe();
            })()]);
        }
        if ($n === 2 && $api[1] === 'tokens' && $method === 'POST') {
            $label = trim(na_str($in, 'label'));
            na_out(McpToken::create($label !== '' ? $label : 'Claude'), 201);
        }
        if ($n === 3 && $api[1] === 'connections' && $method === 'DELETE') {
            if (!McpToken::revoke($api[2]) && !McpOAuth::revokeGrant($api[2])) {
                na_err(I18n::ui('Not found'), 404);
            }
            na_out(['ok' => true]);
        }
    }

    // ---- Navigation badge + Today ------------------------------------------------------------
    if ($n === 1 && $api[0] === 'nav' && $method === 'GET') {
        $toMark = 0;
        foreach (Assignments::allAssignments() as $e) {
            $toMark += Assignments::submissionStats($e['id'])['toMark'];
        }
        na_out(['classes' => Storage::listClasses(), 'toMark' => $toMark, 'accountsEnabled' => Accounts::isEnabled()]);
    }

    if ($n === 1 && $api[0] === 'storage' && $method === 'GET') {
        na_out(Storage::usage(10) + ['backup' => Backup::reminder()]);
    }
    if ($n === 2 && $api[0] === 'storage' && $api[1] === 'backup-reminder' && $method === 'PUT') {
        Backup::setReminderDays((int)($in['days'] ?? 0));
        na_out(['ok' => true, 'backup' => Backup::reminder()]);
    }

    // Whole-site backup (content/ + data/) streamed as a ZIP. POST so it is CSRF-protected.
    if ($n === 2 && $api[0] === 'storage' && $api[1] === 'backup' && $method === 'POST') {
        @set_time_limit(0);
        session_write_close(); // do not hold the session lock while the archive streams
        Backup::markDone();
        Backup::stream();
        exit;
    }

    // ---- Migration (superuser only): export everything encrypted / import another instance's export ----
    if ($api[0] === 'migration') {
        if (!Auth::isSuperuser()) {
            na_err(I18n::ui('Only the superuser can do this.'), 403);
        }
        // Export and apply carry the whole site, tokens and keys included: the password is asked again.
        $na_confirm = function () use ($in): void {
            $ip = ClientIp::get();
            if (Throttle::exceeded('migration', $ip, 10, 900)) {
                na_err(I18n::ui('Too many attempts. Try again later.'), 429);
            }
            if (!Auth::verifyCredentials(Auth::username(), na_str($in, 'password'))) {
                Throttle::record('migration', $ip, 900);
                na_err(I18n::ui('Wrong password.'), 403, ['field' => 'password']);
            }
        };
        if ($n === 2 && $api[1] === 'export' && $method === 'POST') {
            $na_confirm();
            $key = na_str($in, 'key');
            if (mb_strlen($key) < Migration::MIN_PASSPHRASE) {
                na_err(I18n::ui('The migration key must be at least {n} characters.', ['n' => Migration::MIN_PASSPHRASE]), 400, ['field' => 'key']);
            }
            if (is_array($na_audit ?? null)) {
                Audit::after($method, $api, [], [], $na_audit);
            }
            session_write_close();
            Migration::export($key);
            exit;
        }
        if ($n === 2 && $api[1] === 'analyze' && $method === 'POST') {
            $f = $_FILES['file'] ?? null;
            if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
                na_err(I18n::ui('Choose the migration file. It may be larger than the server allows uploading.'), 400, ['field' => 'file']);
            }
            $ip = ClientIp::get();
            if (Throttle::exceeded('migration-key', $ip, 10, 900)) {
                na_err(I18n::ui('Too many attempts. Try again later.'), 429);
            }
            try {
                $report = Migration::analyze((string)$f['tmp_name'], na_str($in, 'key'));
            } catch (StorageException $e) {
                Throttle::record('migration-key', $ip, 900);
                throw $e;
            }
            na_out($report);
        }
        if ($n === 3 && $api[1] === 'import' && $method === 'GET') {
            $r = Migration::report($api[2]);
            $r === null ? na_err(I18n::ui('This import has expired. Upload the migration file again.'), 404) : na_out($r);
        }
        if ($n === 3 && $api[1] === 'import' && $method === 'DELETE') {
            Migration::discard($api[2]);
            na_out(['ok' => true]);
        }
        if ($n === 3 && $api[1] === 'import' && $api[2] !== '' && $method === 'POST') {
            $na_confirm();
            $choices = [];
            foreach ((array)($in['choices'] ?? []) as $k => $v) {
                if (is_string($k) && ($v === 'current' || $v === 'migrated')) {
                    $choices[$k] = $v;
                }
            }
            $res = Migration::apply($api[2], $choices);
            if ($res['accountsReplaced']) {
                // The accounts and keys changed under this session: sign in again with the migrated password.
                Audit::after($method, $api, $in, $res, $na_audit ?? ['title' => '']);
                $na_audit = null;
                Auth::logout();
            }
            na_out($res);
        }
    }

    // Global search (Ctrl+F in the SPA): titles of classes, topics, materials, papers, assignments and, while the
    // records are unlocked, students. Accent and case insensitive; every word must match. Returns SPA paths.
    if ($n === 1 && $api[0] === 'search' && $method === 'GET') {
        $fold = fn(string $x): string => I18n::fold($x);
        $words = array_values(array_filter(preg_split('/\s+/u', $fold(trim((string)($_GET['q'] ?? '')))) ?: []));
        if (!$words) {
            na_out(['results' => []]);
        }
        $results = [];
        // Result order: published assignments, students, assignment drafts, then everything else.
        $ranks = [];
        $add = function (string $type, string $title, string $sub, string $path, int $rank = 3) use (&$results, &$ranks, $words, $fold): void {
            $hay = $fold($title);
            foreach ($words as $w) {
                if (!str_contains($hay, $w)) {
                    return;
                }
            }
            $results[] = ['type' => $type, 'title' => $title, 'sub' => $sub, 'path' => $path];
            $ranks[] = $rank;
        };
        $e = 'rawurlencode';
        foreach (Storage::listClasses() as $c) {
            $add('class', $c['title'], '', '/newadmin/classes/' . $e($c['slug']));
            foreach (Storage::listTopics($c['slug']) as $t) {
                $base = '/newadmin/classes/' . $e($c['slug']) . '/topics/' . $e($t['slug']);
                $add('topic', $t['title'], $c['title'], $base);
                foreach (Storage::listMaterials($c['slug'], $t['slug']) as $m) {
                    $add('material', $m['title'], $c['title'] . ' › ' . $t['title'], $base . '/materials/' . $e($m['slug']));
                }
            }
            if (Spr::isUnlocked()) {
                try {
                    foreach (Spr::listStudents($c['slug']) as $st) {
                        $add('student', (string)$st['name'], $c['title'], '/newadmin/classes/' . $e($c['slug']) . '/students/' . $e((string)$st['id']), 1);
                    }
                } catch (StorageException $ex) {
                }
            }
        }
        foreach (Assignments::listContents() as $p) {
            $add('paper', (string)$p['title'], '', '/newadmin/papers/' . $e((string)$p['id']));
        }
        foreach (Assignments::allAssignments() as $a) {
            $add('assignment', (string)$a['title'], '', '/newadmin/assignments/' . $e((string)$a['id']), !empty($a['published']) ? 0 : 2);
        }
        $order = array_keys($results);
        usort($order, fn($x, $y) => [$ranks[$x], $x] <=> [$ranks[$y], $y]);
        na_out(['results' => array_slice(array_map(fn($i) => $results[$i], $order), 0, 40)]);
    }

    if ($n === 1 && $api[0] === 'today' && $method === 'GET') {
        $running = [];
        $queue = [];
        $toFinish = [];
        $toMarkTotal = 0;
        $publishedList = [];
        foreach (Assignments::allAssignments() as $e) {
            $subs = Assignments::listSubmissions($e['id']);
            $summary = na_assignment_summary($e);
            $active = 0;
            if (!empty($e['published']) && $summary['working'] > 0) {
                foreach ($subs as $s) {
                    if (($s['status'] ?? '') !== 'working') {
                        continue;
                    }
                    $seen = (int)(($s['beat']['last'] ?? null) ?: ($s['startedAt'] ?? 0));
                    if (time() - $seen < Assignments::IDLE_AFTER_SEC) {
                        $active++;
                    }
                }
            }
            // Only list an assignment as running when at least one student is active (not idle).
            if ($active > 0) {
                $running[] = $summary + ['submitted' => $summary['total'] - $summary['working']];
            }
            if ($summary['toMark'] > 0) {
                $oldest = null;
                foreach ($subs as $s) {
                    if (($s['status'] ?? '') === 'submitted' && ($oldest === null || (int)$s['submittedAt'] < $oldest)) {
                        $oldest = (int)$s['submittedAt'];
                    }
                }
                $toMarkTotal += $summary['toMark'];
                $queue[] = ['id' => $e['id'], 'title' => $e['title'], 'waiting' => $summary['toMark'], 'oldestAt' => $oldest];
            }
            if (!empty($e['published'])) {
                $publishedList[] = [
                    'id' => $e['id'],
                    'title' => $e['title'],
                    'type' => $summary['type'],
                    'dueAt' => $summary['dueAt'],
                    'createdAt' => $summary['createdAt'],
                    'submitted' => $summary['total'] - $summary['working'],
                    'total' => $summary['total'],
                    'toMark' => $summary['toMark'],
                ];
            }
            if (empty($e['published'])) {
                $toFinish[] = ['id' => $e['id'], 'title' => $e['title'], 'state' => !empty($e['contentId']) && $e['contentTitle'] !== null ? 'ready' : 'needs_paper'];
            }
        }
        usort($queue, fn($a, $b) => ($a['oldestAt'] ?? PHP_INT_MAX) <=> ($b['oldestAt'] ?? PHP_INT_MAX));
        usort($publishedList, fn($a, $b) => ((int)($b['createdAt'] ?? 0)) <=> ((int)($a['createdAt'] ?? 0)));
        $publishedList = array_slice($publishedList, 0, 25);
        na_out(['now' => time(), 'running' => $running, 'toMark' => $queue, 'toMarkTotal' => $toMarkTotal, 'toFinish' => $toFinish, 'published' => $publishedList, 'backup' => Backup::reminder()]);
    }

    // ---- Student accounts ----------------------------------------------------------------------
    // Settings (on/off, login-only classes) and the account list. Linking an account to a student
    // reads the encrypted student list, so it needs the records to be unlocked. Password hashes
    // never leave Accounts.
    if ($api[0] === 'accounts') {
        if ($n === 1 && $method === 'GET') {
            $gated = Accounts::gatedClasses();
            $titles = [];
            $classes = [];
            foreach (Storage::listClasses() as $c) {
                $titles[$c['slug']] = $c['title'];
                $classes[] = ['slug' => $c['slug'], 'title' => $c['title'], 'requireLogin' => in_array($c['slug'], $gated, true)];
            }
            $names = []; // class => [studentId => name], only while unlocked
            $rows = [];
            foreach (Accounts::all() as $a) {
                $link = null;
                if (is_array($a['link'] ?? null)) {
                    $cls = (string)$a['link']['class'];
                    $sid = (string)$a['link']['studentId'];
                    $name = null;
                    if (Spr::isUnlocked() && isset($titles[$cls])) {
                        if (!isset($names[$cls])) {
                            $names[$cls] = [];
                            try {
                                foreach (Spr::listStudents($cls) as $st) {
                                    $names[$cls][$st['id']] = $st['name'];
                                }
                            } catch (StorageException $e) {
                            }
                        }
                        $name = $names[$cls][$sid] ?? null;
                    }
                    $link = ['class' => $cls, 'classTitle' => $titles[$cls] ?? null, 'studentId' => $sid, 'studentName' => $name];
                }
                $rows[] = [
                    'id' => $a['id'],
                    'email' => $a['email'],
                    'method' => !empty($a['passwordHash']) ? (!empty($a['oauth']) ? 'both' : 'password') : 'oauth',
                    'createdAt' => (int)($a['createdAt'] ?? 0),
                    'lastLoginAt' => $a['lastLoginAt'] ?? null,
                    'link' => $link,
                ];
            }
            na_out(['enabled' => Accounts::isEnabled(), 'registrationOpen' => Accounts::registrationOpen(), 'classes' => $classes, 'accounts' => $rows, 'defaultPassword' => Accounts::defaultPassword(), 'sprUnlocked' => Spr::isUnlocked()]);
        }
        if ($n === 2 && $api[1] === 'settings' && $method === 'PUT') {
            if (array_key_exists('enabled', $in)) {
                Accounts::setEnabled(!empty($in['enabled']));
            }
            if (array_key_exists('registrationOpen', $in)) {
                Accounts::setRegistrationOpen(!empty($in['registrationOpen']));
            }
            na_out(['ok' => true]);
        }
        if ($n === 2 && $api[1] === 'default-password' && $method === 'PUT') {
            try {
                Accounts::setDefaultPassword(na_str($in, 'password'));
            } catch (StorageException $e) {
                na_err($e->getMessage(), 422, ['field' => 'password']);
            }
            na_out(['ok' => true]);
        }
        // The one class student whose name clearly matches, or null (no match / a name clash). Needs unlocked records.
        $matchStudent = function (string $name): ?array {
            $best = Spr::suggestStudents($name, 2, 0.85);
            if (!$best || (isset($best[1]) && $best[1]['score'] >= $best[0]['score'])) {
                return null;
            }
            return $best[0];
        };
        // Manual creation from CSV lines "email,password[,student]". The optional student name is matched to a class student.
        if ($n === 2 && $api[1] === 'import' && $method === 'POST') {
            $lines = preg_split('/\r\n|\r|\n/', (string)($in['csv'] ?? '')) ?: [];
            $lines = array_values(array_filter(array_map('trim', $lines), fn($l) => $l !== ''));
            if (count($lines) > 500) {
                na_err(I18n::ui('Too many lines (at most 500 at once).'), 422);
            }
            $hasStudent = false;
            foreach ($lines as $l) {
                if (substr_count($l, ',') >= 2) {
                    $hasStudent = true;
                }
            }
            if ($hasStudent) {
                na_locked();
            }
            $created = 0;
            $linked = 0;
            $errors = [];
            foreach ($lines as $i => $line) {
                $parts = array_map('trim', str_getcsv($line, ',', '"', ''));
                if ($i === 0 && strtolower($parts[0] ?? '') === 'email') {
                    continue; // header row
                }
                $email = $parts[0] ?? '';
                try {
                    $id = Accounts::register($email, (string)($parts[1] ?? ''));
                } catch (StorageException $e) {
                    $errors[] = ['line' => $i + 1, 'email' => $email, 'error' => $e->getMessage()];
                    continue;
                }
                $created++;
                $name = trim(implode(' ', array_slice($parts, 2)));
                if ($name !== '') {
                    $m = $matchStudent($name);
                    if ($m === null) {
                        $errors[] = ['line' => $i + 1, 'email' => $email, 'error' => I18n::ui('Account created, but the student was not found.')];
                    } else {
                        Accounts::link($id, $m['class'], $m['id'], $m['name']);
                        $linked++;
                    }
                }
            }
            na_out(['ok' => true, 'created' => $created, 'linked' => $linked, 'errors' => $errors]);
        }
        // Auto-assign: match selected accounts to class students by the name in the email address (jan.novak@…).
        // With "confirm" it links them; without it, it only previews the counts.
        if ($n === 2 && $api[1] === 'auto-assign' && $method === 'POST') {
            na_locked();
            $ids = array_values(array_filter((array)($in['ids'] ?? []), 'is_string'));
            $matches = [];
            $notFound = 0;
            foreach ($ids as $id) {
                $a = Accounts::get($id);
                $local = $a === null ? '' : (string)strstr((string)$a['email'], '@', true);
                $m = $local === '' ? null : $matchStudent(implode(' ', Spr::nameTokens($local)));
                if ($m === null) {
                    $notFound++;
                } else {
                    $matches[] = [$id, $m];
                }
            }
            if (empty($in['confirm'])) {
                na_out(['located' => count($matches), 'notFound' => $notFound]);
            }
            foreach ($matches as [$id, $m]) {
                Accounts::link($id, $m['class'], $m['id'], $m['name']);
            }
            na_out(['ok' => true, 'assigned' => count($matches), 'notFound' => $notFound]);
        }
        if ($n === 3 && $api[1] === 'classes' && $method === 'PUT') {
            [$classSlug] = na_class($api[2]);
            Accounts::setClassGated($classSlug, !empty($in['requireLogin']));
            na_out(['ok' => true]);
        }
        if ($n === 2 && $method === 'DELETE') {
            Accounts::delete(na_slug($api[1]));
            na_out(['ok' => true]);
        }
        if ($n === 3 && $api[2] === 'password' && $method === 'PUT') {
            $id = na_slug($api[1]);
            if (Accounts::get($id) === null) {
                na_err(I18n::ui('Account not found.'), 404);
            }
            try {
                Accounts::setPassword($id, na_str($in, 'password'));
            } catch (StorageException $e) {
                na_err($e->getMessage(), 422, ['field' => 'password']);
            }
            na_out(['ok' => true]);
        }
        if ($n === 3 && $api[2] === 'link' && $method === 'PUT') {
            $id = na_slug($api[1]);
            if (Accounts::get($id) === null) {
                na_err(I18n::ui('Account not found.'), 404);
            }
            if (empty($in['class'])) {
                Accounts::link($id, null, null);
                na_out(['ok' => true]);
            }
            na_locked();
            [$classSlug] = na_class(na_str($in, 'class'));
            $studentId = na_str($in, 'studentId');
            $student = Spr::getStudent($classSlug, $studentId);
            if ($student === null) {
                na_err(I18n::ui('Student not found.'), 404);
            }
            // The name is kept so the student is not asked for it on free-name assignments (the list is encrypted).
            Accounts::link($id, $classSlug, $studentId, (string)$student['name']);
            na_out(['ok' => true]);
        }
    }

    // ---- Classes -----------------------------------------------------------------------------
    if ($api[0] === 'classes') {
        if ($n === 1 && $method === 'GET') {
            $rows = [];
            foreach (Storage::listClasses() as $c) {
                $topics = Storage::listTopics($c['slug']);
                $students = null;
                if (Spr::isUnlocked()) {
                    try {
                        $students = count(Spr::listStudents($c['slug']));
                    } catch (StorageException $e) {
                        $students = null;
                    }
                }
                $rows[] = [
                    'slug' => $c['slug'],
                    'title' => $c['title'],
                    'lang' => Storage::getClassLang($c['slug']),
                    'topics' => count($topics),
                    'materials' => array_sum(array_map(fn($t) => na_count_materials($c['slug'], $t['slug']), $topics)),
                    'students' => $students,
                ];
            }
            na_out(['classes' => $rows]);
        }
        if ($n === 1 && $method === 'POST') {
            $slug = Storage::createClass(na_str($in, 'title'));
            na_out(['slug' => $slug], 201);
        }

        [$classSlug, $classTitle] = na_class($api[1] ?? '');

        if ($n === 2 && $method === 'GET') {
            $topics = [];
            foreach (Storage::listTopics($classSlug) as $t) {
                $topics[] = [
                    'slug' => $t['slug'],
                    'title' => $t['title'],
                    'lang' => Storage::getTopicLang($classSlug, $t['slug']),
                    'materials' => na_count_materials($classSlug, $t['slug']),
                    'files' => count(Storage::listUploads($classSlug, $t['slug'])),
                ];
            }
            $studentCount = null;
            if (Spr::isUnlocked()) {
                try {
                    $studentCount = count(Spr::listStudents($classSlug));
                } catch (StorageException $e) {
                    $studentCount = null;
                }
            }
            na_out([
                'slug' => $classSlug,
                'title' => $classTitle,
                'lang' => Storage::getClassLang($classSlug),
                'topics' => $topics,
                'students' => $studentCount,
                'languages' => I18n::available(),
            ]);
        }
        if ($n === 2 && $method === 'PUT') {
            if (isset($in['title'])) {
                Storage::renameClass($classSlug, na_str($in, 'title'));
            }
            if (isset($in['lang'])) {
                Storage::setClassLang($classSlug, na_str($in, 'lang'));
            }
            na_out(['ok' => true]);
        }
        if ($n === 2 && $method === 'DELETE') {
            // The class was verified to exist (and its slug to be a plain
            // folder name) above, so this can never be pointed at the content root.
            Storage::deleteClass($classSlug);
            na_out(['ok' => true]);
        }

        // Topics
        if (($api[2] ?? '') === 'topics') {
            if ($n === 3 && $method === 'POST') {
                $slug = Storage::createTopic($classSlug, na_str($in, 'title'));
                na_out(['slug' => $slug], 201);
            }
            if ($n === 4 && $api[3] === 'order' && $method === 'POST') {
                $existing = array_column(Storage::listTopics($classSlug), 'slug');
                $given = array_values(array_filter((array)($in['order'] ?? []), fn($s) => is_string($s) && in_array($s, $existing, true)));
                $given = array_values(array_unique($given));
                // Anything the client did not mention keeps its place at the end: nothing is dropped.
                Storage::reorderTopics($classSlug, array_merge($given, array_values(array_diff($existing, $given))));
                na_out(['ok' => true]);
            }
            [, , $topicSlug, $topicTitle] = na_topic($classSlug, $api[3] ?? '');

            if ($n === 4 && $method === 'GET') {
                $dir = Config::contentDir() . '/' . $classSlug . '/' . $topicSlug;
                $materials = [];
                foreach (Storage::listMaterials($classSlug, $topicSlug) as $m) {
                    $materials[] = $m + ['changedAt' => na_mtime($dir . '/' . $m['slug'] . '.md')];
                }
                na_out([
                    'class' => ['slug' => $classSlug, 'title' => $classTitle],
                    'topic' => [
                        'slug' => $topicSlug,
                        'title' => $topicTitle,
                        'lang' => Storage::getTopicLang($classSlug, $topicSlug),
                    ],
                    'materials' => $materials,
                    'uploads' => Storage::listUploads($classSlug, $topicSlug),
                    'languages' => I18n::available(),
                ]);
            }
            if ($n === 4 && $method === 'PUT') {
                if (isset($in['title'])) {
                    Storage::renameTopic($classSlug, $topicSlug, na_str($in, 'title'));
                }
                if (isset($in['lang'])) {
                    Storage::setTopicLang($classSlug, $topicSlug, na_str($in, 'lang'));
                }
                na_out(['ok' => true]);
            }
            if ($n === 4 && $method === 'DELETE') {
                Storage::deleteTopic($classSlug, $topicSlug);
                na_out(['ok' => true]);
            }

            // Materials
            if (($api[4] ?? '') === 'materials') {
                if ($n === 5 && $method === 'POST') {
                    $slug = Storage::saveMaterial($classSlug, $topicSlug, null, na_str($in, 'title'), na_str($in, 'body'));
                    na_out(['slug' => $slug], 201);
                }
                if ($n === 6 && $api[5] === 'order' && $method === 'POST') {
                    $existing = array_column(Storage::listMaterials($classSlug, $topicSlug), 'slug');
                    $given = array_values(array_unique(array_filter((array)($in['order'] ?? []), fn($s) => is_string($s) && in_array($s, $existing, true))));
                    Storage::reorderMaterials($classSlug, $topicSlug, array_merge($given, array_values(array_diff($existing, $given))));
                    na_out(['ok' => true]);
                }
                if ($n === 6) {
                    $materialSlug = na_slug($api[5]);
                    $content = Storage::getMaterialContent($classSlug, $topicSlug, $materialSlug);
                    if ($content === null) {
                        na_err(I18n::ui('Not found'), 404);
                    }
                    if ($method === 'GET') {
                        na_out([
                            'slug' => $materialSlug,
                            'title' => Storage::getMaterialTitle($classSlug, $topicSlug, $materialSlug),
                            // The first "# Title" line is the title.
                            'body' => preg_replace('/^#\s+.*\r?\n\r?\n?/', '', $content, 1),
                            'class' => ['slug' => $classSlug, 'title' => $classTitle],
                            'topic' => ['slug' => $topicSlug, 'title' => $topicTitle],
                        ]);
                    }
                    if ($method === 'PUT') {
                        $slug = Storage::saveMaterial($classSlug, $topicSlug, $materialSlug, na_str($in, 'title'), na_str($in, 'body'));
                        na_out(['slug' => $slug]);
                    }
                    if ($method === 'DELETE') {
                        Storage::deleteMaterial($classSlug, $topicSlug, $materialSlug);
                        na_out(['ok' => true]);
                    }
                }
            }

            // Uploads
            if (($api[4] ?? '') === 'uploads') {
                if ($n === 5 && $method === 'POST') {
                    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                        na_err(I18n::ui('No file uploaded.'));
                    }
                    na_out(Storage::saveUpload($classSlug, $topicSlug, $_FILES['file']['tmp_name'], $_FILES['file']['name']), 201);
                }
                if ($n === 6 && $method === 'DELETE') {
                    Storage::deleteUpload($classSlug, $topicSlug, na_slug($api[5]));
                    na_out(['ok' => true]);
                }
            }
        }

        // Students and their records (encrypted; teacher session must be unlocked)
        if (($api[2] ?? '') === 'students') {
            na_locked();
            if ($n === 3 && $method === 'GET') {
                $added = Spr::syncAssignmentsIfPending($classSlug); // files new roster-exam submissions as records, only when some are waiting
                $records = Spr::allRecords($classSlug);
                $byStudent = [];
                foreach ($records as $r) {
                    $byStudent[$r['student']][] = $r;
                }
                $rows = [];
                foreach (Spr::listStudents($classSlug) as $s) {
                    $recs = $byStudent[$s['id']] ?? [];
                    $assignments = array_values(array_filter($recs, fn($r) => !empty($r['src'])));
                    usort($assignments, fn($a, $b) => $b['ts'] <=> $a['ts']);
                    $latest = null;
                    if ($assignments) {
                        [$assignmentId, $sid] = array_pad(explode('/', (string)$assignments[0]['src'], 2), 2, '');
                        $sub = Assignments::getSubmission($assignmentId, $sid);
                        $assignment = $sub === null ? null : Assignments::getAssignment($assignmentId, $sub['variant'] ?? null);
                        if ($sub !== null && $assignment !== null && ($sub['status'] ?? '') === 'marked') {
                            $latest = ['score' => round(Assignments::totalScore($sub), 2), 'max' => round(Assignments::maxScore($assignment), 2)];
                        }
                    }
                    $rows[] = [
                        'id' => $s['id'],
                        'name' => $s['name'],
                        'records' => count($recs),
                        'lastRecordAt' => $recs ? max(array_column($recs, 'ts')) : null,
                        'assignments' => count($assignments),
                        'latest' => $latest,
                    ];
                }
                na_out(['students' => $rows, 'syncedExams' => $added]);
            }
            if ($n === 3 && $method === 'POST') {
                $result = Spr::addStudents($classSlug, na_str($in, 'names'));
                na_out($result);
            }
            if ($n >= 4) {
                $studentId = na_slug($api[3]);
                $student = Spr::getStudent($classSlug, $studentId);
                if ($student === null) {
                    na_err(I18n::ui('Student not found.'), 404);
                }
                if ($n === 4 && $method === 'GET') {
                    $records = Spr::listRecords($classSlug, $studentId);
                    foreach ($records as &$rec) {
                        // Submission records show the teacher's current comment (read live, not copied).
                        if (!empty($rec['src']) && str_contains((string)$rec['src'], '/')) {
                            [$ex, $sd] = explode('/', (string)$rec['src'], 2);
                            $sb = Assignments::getSubmission($ex, $sd);
                            $c = trim((string)($sb['comment'] ?? ''));
                            if ($c !== '') {
                                $rec['comment'] = $c;
                            }
                        }
                    }
                    unset($rec);
                    na_out(['student' => $student, 'class' => ['slug' => $classSlug, 'title' => $classTitle], 'records' => $records]);
                }
                if ($n === 4 && $method === 'PUT') {
                    Spr::renameStudent($classSlug, $studentId, na_str($in, 'name'));
                    na_out(['ok' => true]);
                }
                if ($n === 4 && $method === 'DELETE') {
                    Spr::deleteStudent($classSlug, $studentId);
                    na_out(['ok' => true]);
                }
                if (($api[4] ?? '') === 'records') {
                    if ($n === 5 && $method === 'POST') {
                        Spr::addRecord($classSlug, $studentId, na_str($in, 'text'));
                        na_out(['ok' => true], 201);
                    }
                    if ($n === 6) {
                        // The record must belong to this student.
                        $recordId = na_slug($api[5]);
                        if (!in_array($recordId, array_column(Spr::listRecords($classSlug, $studentId), 'id'), true)) {
                            na_err(I18n::ui('Not found'), 404);
                        }
                        if ($method === 'PUT') {
                            Spr::editRecord($classSlug, $recordId, na_str($in, 'text'));
                            na_out(['ok' => true]);
                        }
                        if ($method === 'DELETE') {
                            Spr::deleteRecord($classSlug, $recordId);
                            na_out(['ok' => true]);
                        }
                    }
                }
            }
        }
    }

    // ---- Papers (exam content library) -------------------------------------------------------
    if ($api[0] === 'papers') {
        if ($n === 1 && $method === 'GET') {
            $usage = na_usage_counts();
            na_out(['papers' => array_map(fn($c) => na_paper_summary($c, $usage), Assignments::listContents())]);
        }
        if ($n === 1 && $method === 'POST') {
            $id = Assignments::createContent(na_str($in, 'title'), [], na_str($in, 'kind', 'written'));
            na_out(['id' => $id], 201);
        }

        $paperId = (string)($api[1] ?? '');
        $content = Assignments::getContent($paperId);
        if ($content === null) {
            na_err(I18n::ui('Paper not found.'), 404);
        }
        $variant = Assignments::resolveVariant($content, (string)($_GET['variant'] ?? ($in['variant'] ?? '')));

        if ($n === 2 && $method === 'GET') {
            $usedBy = array_map(fn($e) => ['id' => $e['id'], 'title' => $e['title']], Assignments::contentUsage($paperId));
            na_out([
                'id' => $paperId,
                'title' => $content['title'],
                'kind' => $content['kind'],
                'variantKeys' => Assignments::variantKeys($content),
                'variant' => $variant,
                'questions' => Assignments::variantQuestions($content, $variant),
                'types' => Assignments::typesForKind($content['kind']),
                'usedBy' => $usedBy,
                'submissionCount' => na_paper_submission_count($paperId),
                'codeLanguages' => Assignments::CODE_LANGUAGES,
            ]);
        }
        if ($n === 2 && $method === 'PUT') {
            $questions = $in['questions'] ?? null;
            if (!is_array($questions)) {
                na_err(I18n::ui('This is not a valid questions file.'));
            }
            // Safety net: never wipe a variant by accident. An empty list is only accepted when
            // the client says so explicitly (the teacher removed every question on purpose).
            if (!$questions && Assignments::variantQuestions($content, $variant) && empty($in['allowEmpty'])) {
                na_err(I18n::ui('Nothing was saved: the list of questions was empty.'), 409);
            }
            Assignments::saveContent($paperId, na_str($in, 'title', $content['title']), $questions, $variant);
            na_out(['ok' => true]);
        }
        if ($n === 2 && $method === 'DELETE') {
            Assignments::deleteContent($paperId); // refuses while an exam uses it
            na_out(['ok' => true]);
        }
        if ($n === 3 && $api[2] === 'duplicate' && $method === 'POST') {
            $title = trim(na_str($in, 'title')) ?: $content['title'] . ' (copy)';
            na_out(['id' => Assignments::duplicateContent($content, mb_substr($title, 0, 200))], 201);
        }
        if ($n === 3 && $api[2] === 'variants' && $method === 'POST') {
            $from = na_str($in, 'copyFrom');
            na_out(['variant' => Assignments::addVariant($paperId, $from === '' ? null : $from)], 201);
        }
        if ($n === 4 && $api[2] === 'variants') {
            $key = $api[3];
            if (!in_array($key, Assignments::variantKeys($content), true)) {
                na_err(I18n::ui('Variant not found.'), 404);
            }
            if ($method === 'DELETE') {
                Assignments::deleteVariant($paperId, $key);
                na_out(['ok' => true]);
            }
        }
        if ($n === 5 && $api[2] === 'variants' && $api[4] === 'export' && $method === 'GET') {
            $key = $api[3];
            if (!in_array($key, Assignments::variantKeys($content), true)) {
                na_err(I18n::ui('Variant not found.'), 404);
            }
            $json = json_encode(Assignments::exportVariant($content, $key), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $paperId) . '-variant-' . $key . '.json"');
            header('X-Content-Type-Options: nosniff');
            echo $json;
            exit;
        }
        if ($n === 5 && $api[2] === 'variants' && $api[4] === 'import' && $method === 'POST') {
            $f = $_FILES['file'] ?? null;
            if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ($f['size'] ?? 0) > 5 * 1024 * 1024) {
                na_err(I18n::ui('Choose a JSON file (up to 5 MB).'));
            }
            $count = Assignments::importVariant($paperId, $api[3], (string)file_get_contents($f['tmp_name']), (string)($_POST['mode'] ?? 'replace') !== 'append');
            na_out(['imported' => $count]);
        }
    }

    // ---- Exams -------------------------------------------------------------------------------
    if ($api[0] === 'assignments') {
        $rosterOptions = fn() => Spr::isUnlocked() ? Spr::rosterOptions() : null;

        if ($n === 1 && $method === 'GET') {
            na_out(['assignments' => array_map('na_assignment_summary', Assignments::listAssignments())]);
        }
        if ($n === 1 && $method === 'POST') {
            $roster = na_roster_from($in);
            $id = Assignments::createAssignment(na_str($in, 'title'), na_str($in, 'contentId'), na_str($in, 'lang') ?: null, na_str($in, 'type', 'exam'), (int)($in['dueAt'] ?? 0) ?: null);
            if ($roster) {
                Assignments::setRoster($id, $roster);
            }
            na_out(['id' => $id], 201);
        }
        if ($n === 2 && $api[1] === 'options' && $method === 'GET') {
            $usage = na_usage_counts();
            na_out([
                'papers' => array_map(fn($c) => na_paper_summary($c, $usage), Assignments::listContents()),
                'languages' => I18n::available(),
                'rosterOptions' => $rosterOptions(),
            ]);
        }

        $assignmentId = (string)($api[1] ?? '');
        $assignment = Assignments::validId($assignmentId) ? Assignments::getAssignment($assignmentId) : null;
        if ($assignment === null) {
            na_err(I18n::ui('Assignment not found.'), 404);
        }

        if ($n === 2 && $method === 'GET') {
            $usage = na_usage_counts();
            $paper = null;
            if (!empty($assignment['contentId']) && ($content = Assignments::getContent($assignment['contentId'])) !== null) {
                $paper = na_paper_summary($content, $usage);
            }
            na_out([
                'assignment' => na_assignment_summary($assignment) + [
                    'codesByVariant' => (object)$assignment['codes'],
                    'variantKeys' => $assignment['variantKeys'],
                    'settings' => Assignments::settingsOf($assignment),
                    'roster' => Assignments::rosterOf($assignment),
                ],
                'paperDetail' => $paper,
                'papers' => array_map(fn($c) => na_paper_summary($c, $usage), Assignments::listContents()),
                'languages' => I18n::available(),
                'rosterOptions' => $rosterOptions(),
                'submissionCount' => Assignments::submissionCount($assignmentId),
            ]);
        }
        if ($n === 2 && $method === 'PUT') {
            $roster = na_roster_from($in);
            $codes = !empty($in['generate']) || !is_array($in['codes'] ?? null) ? [] : array_map('strval', $in['codes']);
            $s = is_array($in['settings'] ?? null) ? $in['settings'] : [];
            Assignments::saveAssignment(
                $assignmentId,
                na_str($in, 'title', $assignment['title']),
                !empty($in['published']),
                ['monitor' => !empty($s['monitor']), 'fullscreen' => !empty($s['fullscreen']), 'timeLimitMin' => (int)($s['timeLimitMin'] ?? 0)],
                na_str($in, 'lang', $assignment['lang']),
                na_str($in, 'contentId', (string)($assignment['contentId'] ?? '')),
                $codes,
                isset($in['type']) ? na_str($in, 'type') : null,
                array_key_exists('dueAt', $in) ? ((int)$in['dueAt'] ?: null) : null
            );
            if ($roster !== false) {
                Assignments::setRoster($assignmentId, $roster);
            }
            if (is_array($in['schedule'] ?? null)) {
                Assignments::saveSchedule($assignmentId, $in['schedule']);
            }
            if (is_array($in['grading'] ?? null)) {
                Assignments::saveGrading($assignmentId, $in['grading']);
            }
            na_out(['ok' => true]);
        }
        // Extra time for a running exam: everybody at once ...
        if ($n === 3 && $api[2] === 'extra-time' && $method === 'POST') {
            $total = Assignments::addExtraTime($assignmentId, (int)($in['minutes'] ?? 0));
            na_out(['ok' => true, 'extraMinutes' => $total]);
        }
        // ... or one student who is still working.
        if ($n === 5 && $api[2] === 'submissions' && $api[4] === 'extra-time' && $method === 'POST') {
            $total = Assignments::addExtraTimeFor($assignmentId, $api[3], (int)($in['minutes'] ?? 0));
            na_out(['ok' => true, 'extraMinutes' => $total]);
        }
        // Let a student work on a handed-in submission again.
        if ($n === 5 && $api[2] === 'submissions' && $api[4] === 'unlock' && $method === 'POST') {
            Assignments::unlockSubmission($assignmentId, $api[3], (int)($in['minutes'] ?? 10), !empty($in['outdate']));
            na_out(['ok' => true]);
        }
        if ($n === 3 && $api[2] === 'publish' && $method === 'POST') {
            Assignments::setPublished($assignmentId, !empty($in['published']));
            na_out(['ok' => true]);
        }
        if ($n === 2 && $method === 'DELETE') {
            Assignments::deleteAssignment($assignmentId);
            na_out(['ok' => true]);
        }
        if ($n === 3 && $api[2] === 'paper' && $method === 'POST') {
            // Pick an existing paper or start a new blank one for an exam that has none.
            if (na_str($in, 'contentId') !== '') {
                Assignments::attachContent($assignmentId, na_str($in, 'contentId'));
            } else {
                $cid = Assignments::createContent(na_str($in, 'title') ?: $assignment['title'], [], na_str($in, 'kind', 'written'));
                Assignments::attachContent($assignmentId, $cid);
            }
            na_out(['ok' => true]);
        }

        if ($n === 3 && $api[2] === 'results' && $method === 'GET') {
            $maxByVariant = [];
            foreach ($assignment['variantKeys'] as $k) {
                $maxByVariant[$k] = round(Assignments::maxScore(Assignments::getAssignment($assignmentId, $k)), 2);
            }
            $rows = [];
            foreach (Assignments::listSubmissions($assignmentId) as $sub) {
                $variant = Assignments::resolveVariant(['variants' => array_map(fn($k) => ['key' => $k], $assignment['variantKeys'])], $sub['variant'] ?? null);
                $rows[] = [
                    'id' => $sub['id'],
                    'name' => trim($sub['firstName'] . ' ' . $sub['lastName']),
                    'variant' => $variant,
                    'status' => $sub['status'] ?? 'submitted',
                    'score' => ($sub['status'] ?? '') === 'working' ? null : round(Assignments::totalScore($sub), 2),
                    'max' => $maxByVariant[$variant] ?? null,
                    'startedAt' => $sub['startedAt'] ?? null,
                    'submittedAt' => $sub['submittedAt'] ?? null,
                    'durationSec' => $sub['durationSec'] ?? null,
                    'flags' => Assignments::flagSummary($sub),
                    'late' => !empty($sub['late']),
                    'overtimeSec' => $sub['overtimeSec'] ?? null,
                    'extraMinutes' => (int)($sub['extraMinutes'] ?? 0),
                    'unlocked' => !empty($sub['unlockedAt']),
                    'outdated' => !empty($sub['outdated']),
                    'previousScore' => !empty($sub['outdated']) ? round(Assignments::totalScore(['scores' => (array)($sub['previousScores'] ?? [])]), 2) : null,
                    'deadlineAt' => ($sub['status'] ?? '') === 'working' ? Assignments::deadlineAt($assignment, $sub) : null,
                    'lastSeenAt' => ($sub['status'] ?? '') === 'working' ? (int)(($sub['beat']['last'] ?? null) ?: ($sub['startedAt'] ?? 0)) : null,
                    'lostContact' => in_array('heartbeat_lost', array_column((array)($sub['events'] ?? []), 'type'), true),
                    'assigned' => na_assigned_name($assignment, $sub),
                    'markedBy' => na_marker($sub),
                    'hasDraft' => in_array($sub['status'] ?? '', ['submitted', 'marked'], true) && McpDrafts::get($assignmentId, $sub['id']) !== null,
                ];
            }
            na_out(['assignment' => na_assignment_summary($assignment) + ['variantKeys' => $assignment['variantKeys']], 'rows' => $rows, 'now' => time(), 'rosterOptions' => $rosterOptions(), 'questionStats' => Assignments::questionStats($assignmentId), 'notSubmitted' => na_not_submitted($assignment)]);
        }

        // Results as a CSV file (opens in Excel / Sheets). POST from a form so it is CSRF-protected and downloads.
        if ($n === 4 && $api[2] === 'results' && $api[3] === 'export' && $method === 'POST') {
            na_results_csv($assignment);
            exit;
        }

        // Export selected submissions as a ZIP, streamed to the client (nothing is kept on the server).
        if ($n === 4 && $api[2] === 'submissions' && $api[3] === 'export' && $method === 'POST') {
            $ids = array_values(array_filter((array)($_POST['sids'] ?? $in['sids'] ?? []), 'is_string'));
            @set_time_limit(0);
            SubmissionExport::stream($assignmentId, $ids);
            exit;
        }

        // Accept the marks Claude staged: each draft is applied and the attempt marked, like loading
        // and saving it by hand. Drafts that would leave a question unscored are skipped.
        if ($n === 4 && $api[2] === 'claude-drafts' && $api[3] === 'accept' && $method === 'POST') {
            $only = is_array($in['sids'] ?? null) ? array_values(array_filter($in['sids'], 'is_string')) : null;
            $accepted = 0;
            $skipped = 0;
            foreach (Assignments::listSubmissions($assignmentId) as $s) {
                if (($s['status'] ?? '') !== 'submitted' || ($only !== null && !in_array($s['id'], $only, true))) {
                    continue;
                }
                $draft = McpDrafts::get($assignmentId, $s['id']);
                if ($draft === null) {
                    continue;
                }
                if (Assignments::markFromDraft($assignmentId, $s['id'], (array)($draft['scores'] ?? []), (string)($draft['comment'] ?? ''), ['markedBy' => Auth::username(), 'markedByName' => Auth::name()], (array)($draft['qComments'] ?? []))) {
                    McpDrafts::delete($assignmentId, $s['id']);
                    $accepted++;
                } else {
                    $skipped++;
                }
            }
            na_out(['ok' => true, 'accepted' => $accepted, 'skipped' => $skipped]);
        }

        // Force-submit students who are still working: their autosaved work is filed as a submission.
        if ($n === 4 && $api[2] === 'submissions' && $api[3] === 'force-submit' && $method === 'POST') {
            $ids = array_values(array_filter((array)($in['sids'] ?? []), 'is_string'));
            $done = 0;
            foreach ($ids as $sid) {
                $s = Assignments::getSubmission($assignmentId, $sid);
                if ($s === null || ($s['status'] ?? '') !== 'working') {
                    continue;
                }
                try {
                    Assignments::submit($assignmentId, $sid, ['answers' => [], 'events' => []], []);
                    $done++;
                } catch (StorageException $e) {
                    // already submitted meanwhile: skip
                }
            }
            na_out(['ok' => true, 'submitted' => $done]);
        }

        // Auto-assign: match each selected finished submission to a class student by name, searching every class.
        // With "confirm" it files the matches and reports the counts; without it, it only previews them.
        if ($n === 4 && $api[2] === 'submissions' && $api[3] === 'auto-assign' && $method === 'POST') {
            na_locked();
            $ids = array_values(array_filter((array)($in['sids'] ?? []), 'is_string'));
            $confirm = !empty($in['confirm']);
            $matches = []; // class slug => list of [sid, studentId]
            $titles = [];
            $notFound = 0;
            foreach (Spr::rosterOptions() as $c) {
                $titles[$c['slug']] = $c['title'];
            }
            foreach ($ids as $sid) {
                $s = Assignments::getSubmission($assignmentId, $sid);
                if ($s === null || ($s['status'] ?? '') === 'working') {
                    $notFound++;
                    continue;
                }
                $best = Spr::suggestStudents(trim(($s['firstName'] ?? '') . ' ' . ($s['lastName'] ?? '')), 2, 0.85);
                // No match, or two equally good ones (a name clash): leave it for the teacher.
                if (!$best || (isset($best[1]) && $best[1]['score'] >= $best[0]['score'])) {
                    $notFound++;
                    continue;
                }
                $matches[$best[0]['class']][] = [$sid, $best[0]['id']];
            }
            if (!$confirm) {
                $classes = [];
                foreach (Spr::rosterOptions() as $c) {
                    if (isset($matches[$c['slug']])) {
                        $classes[] = ['slug' => $c['slug'], 'title' => $c['title'], 'count' => count($matches[$c['slug']])];
                    }
                }
                na_out(['classes' => $classes, 'located' => array_sum(array_map('count', $matches)), 'notFound' => $notFound]);
            }
            $assigned = 0;
            foreach ($matches as $class => $list) {
                foreach ($list as [$sid, $studentId]) {
                    try {
                        Spr::assignSubmission($assignmentId, $sid, $class, $studentId);
                        $assigned++;
                    } catch (StorageException $e) {
                        $notFound++;
                    }
                }
            }
            na_out(['ok' => true, 'assigned' => $assigned, 'notFound' => $notFound]);
        }

        // Let several handed-in students work on their submissions again (working ones are skipped).
        if ($n === 4 && $api[2] === 'submissions' && $api[3] === 'bulk-unlock' && $method === 'POST') {
            $ids = array_values(array_filter((array)($in['sids'] ?? []), 'is_string'));
            $done = 0;
            foreach ($ids as $sid) {
                $s = Assignments::getSubmission($assignmentId, $sid);
                if ($s === null || ($s['status'] ?? '') === 'working') {
                    continue;
                }
                try {
                    Assignments::unlockSubmission($assignmentId, $sid, (int)($in['minutes'] ?? 10), !empty($in['outdate']));
                    $done++;
                } catch (StorageException $e) {
                    // reopened meanwhile: skip
                }
            }
            na_out(['ok' => true, 'unlocked' => $done]);
        }

        // Take the marked status off several submissions (marks are kept; they go back to the marking queue).
        if ($n === 4 && $api[2] === 'submissions' && $api[3] === 'bulk-unmark' && $method === 'POST') {
            $ids = array_values(array_filter((array)($in['sids'] ?? []), 'is_string'));
            $done = 0;
            foreach ($ids as $sid) {
                if (Assignments::unmarkSubmission($assignmentId, $sid)) {
                    $done++;
                }
            }
            na_out(['ok' => true, 'unmarked' => $done]);
        }

        // Remove several attempts at once.
        if ($n === 4 && $api[2] === 'submissions' && $api[3] === 'bulk-delete' && $method === 'POST') {
            $ids = array_values(array_filter((array)($in['sids'] ?? []), 'is_string'));
            $removed = 0;
            foreach ($ids as $sid) {
                if (Assignments::getSubmission($assignmentId, $sid) !== null) {
                    Assignments::deleteSubmission($assignmentId, $sid);
                    $removed++;
                }
            }
            na_out(['ok' => true, 'removed' => $removed]);
        }

        if ($n >= 4 && $api[2] === 'submissions') {
            $sid = $api[3];
            $sub = Assignments::getSubmission($assignmentId, $sid);
            if ($sub === null) {
                na_err(I18n::ui('Unknown submission.'), 404);
            }
            $subAssignment = Assignments::getAssignment($assignmentId, $sub['variant'] ?? null); // the variant this student sat

            // A file the student uploaded with the submission (a drawing). Same headers as the
            // original /admin route: student uploads are untrusted, so only known-safe image
            // types are rendered inline and everything else downloads.
            if ($n === 6 && $api[4] === 'files' && $method === 'GET') {
                $file = Assignments::submissionFile($assignmentId, $sid, $api[5]);
                if ($file === null) {
                    na_err(I18n::ui('Not found'), 404);
                }
                $name = basename($api[5]);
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

            if ($n === 4 && $method === 'GET') {
                $queue = array_values(array_filter(Assignments::listSubmissions($assignmentId), fn($x) => ($x['status'] ?? '') === 'submitted'));
                usort($queue, fn($x, $y) => (int)$x['submittedAt'] <=> (int)$y['submittedAt']);
                $ids = array_column($queue, 'id');
                $pos = array_search($sid, $ids, true);
                $items = array_map(fn($x) => [
                    'id' => $x['id'],
                    'name' => trim($x['firstName'] . ' ' . $x['lastName']),
                    'variant' => $x['variant'] ?? null,
                    'submittedAt' => $x['submittedAt'] ?? null,
                    'flagged' => Assignments::flagSummary($x)['count'] > 0,
                    'hasDraft' => McpDrafts::get($assignmentId, $x['id']) !== null,
                ], $queue);
                $live = ($sub['status'] ?? '') === 'working' ? (Assignments::readDraft($assignmentId, $sid) ?? ['answers' => []]) : ['answers' => []];
                na_out([
                    'assignment' => ['id' => $assignmentId, 'title' => $assignment['title'], 'variantKeys' => $assignment['variantKeys'], 'kind' => $subAssignment['kind'] ?? 'written', 'type' => Assignments::typeOf($assignment), 'grading' => Assignments::gradingOf($assignment)],
                    'questions' => $subAssignment['questions'],
                    'maxScore' => round(Assignments::maxScore($subAssignment), 2),
                    'submission' => na_submission_view($subAssignment, $sub),
                    // Marks staged by Claude through /mcp: a suggestion only, the teacher loads and saves it.
                    'claudeDraft' => McpDrafts::get($assignmentId, $sid),
                    'liveDraft' => (object)($live['answers'] ?? []),
                    'queue' => $items,
                    'queuePosition' => $pos === false ? null : $pos,
                    'rosterOptions' => $rosterOptions(),
                    'filesBase' => '/newadmin/api/assignments/' . rawurlencode($assignmentId) . '/submissions/' . rawurlencode($sid) . '/files/',
                ]);
            }

            if ($n === 4 && $method === 'PUT') {
                $scores = [];
                $given = is_array($in['scores'] ?? null) ? $in['scores'] : [];
                foreach ($subAssignment['questions'] as $q) {
                    $v = $given[$q['id']] ?? null;
                    $v = str_replace(',', '.', trim((string)$v));
                    // Blank = not scored yet. Scores are not capped at the question's points so
                    // teachers can award bonus points.
                    $scores[$q['id']] = $v !== '' && is_numeric($v) ? round((float)$v, 2) : null;
                }
                $action = na_str($in, 'action', 'save');
                $comment = mb_substr(na_str($in, 'comment'), 0, 5000);
                // Optional per-task comments; empty ones are not stored.
                $qComments = [];
                $givenC = is_array($in['qComments'] ?? null) ? $in['qComments'] : [];
                foreach ($subAssignment['questions'] as $q) {
                    $c = $givenC[$q['id']] ?? '';
                    $c = is_string($c) ? mb_substr(trim($c), 0, 5000) : '';
                    if ($c !== '') {
                        $qComments[$q['id']] = $c;
                    }
                }
                // Locked read-modify-write, a late beacon cannot overwrite the marks.
                $signature = ['markedBy' => Auth::username(), 'markedByName' => Auth::name()];
                Assignments::mutateSubmission($assignmentId, $sid, function (array $s) use ($scores, $comment, $qComments, $action, $signature): array {
                    $s['scores'] = $scores;
                    $s['comment'] = $comment;
                    $s['qComments'] = $qComments;
                    if ($s['status'] !== 'working') {
                        if ($action === 'mark') {
                            unset($s['outdated'], $s['outdatedAt'], $s['previousScores'], $s['previousComment']); // marks are current again
                            $s['status'] = 'marked';
                            $s['markedAt'] = time();
                            $s['markedBy'] = $signature['markedBy'];
                            $s['markedByName'] = $signature['markedByName'];
                        } elseif ($action === 'unmark') {
                            $s['status'] = 'submitted';
                            unset($s['markedBy'], $s['markedByName'], $s['markedAt']);
                        }
                    }
                    return $s;
                });
                if ($action === 'mark') {
                    McpDrafts::delete($assignmentId, $sid); // recorded by the teacher: the suggestion is done
                }
                $next = null;
                if ($action === 'mark') {
                    $queue = array_values(array_filter(Assignments::listSubmissions($assignmentId), fn($x) => ($x['status'] ?? '') === 'submitted' && $x['id'] !== $sid));
                    usort($queue, fn($x, $y) => (int)$x['submittedAt'] <=> (int)$y['submittedAt']);
                    $next = $queue[0]['id'] ?? null;
                }
                na_out(['ok' => true, 'next' => $next]);
            }

            if ($n === 5 && $api[4] === 'claude-draft' && $method === 'DELETE') {
                McpDrafts::delete($assignmentId, $sid);
                na_out(['ok' => true]);
            }

            if ($n === 4 && $method === 'DELETE') {
                McpDrafts::delete($assignmentId, $sid);
                Assignments::deleteSubmission($assignmentId, $sid);
                na_out(['ok' => true]);
            }

            if ($n === 5 && $api[4] === 'assign' && $method === 'POST') {
                na_locked();
                if (na_str($in, 'student') === '') {
                    Spr::assignSubmission($assignmentId, $sid, null, null);
                } else {
                    Spr::assignSubmission($assignmentId, $sid, na_str($in, 'class'), na_str($in, 'student'));
                }
                na_out(['ok' => true]);
            }
        }
    }

    na_err(I18n::ui('Not found'), 404);
} catch (StorageException $e) {
    na_err($e->getMessage(), 400);
} catch (Throwable $e) {
    error_log('newadmin: ' . $e);
    na_err(I18n::ui('Something went wrong.'), 500);
}
