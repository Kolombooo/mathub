<?php
declare(strict_types=1);

// Baseline response headers for every page. No full CSP: the exam pages use inline scripts and the code runner
// needs an embedded sandboxed frame, but nobody else may frame the site, and browsers must not guess types.
$mathubHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: frame-ancestors 'self'");
if ($mathubHttps) {
    header('Strict-Transport-Security: max-age=15552000');
}

// /mcp (Model Context Protocol) runs WITHOUT a session: it must never see the teacher's login state.
if (rtrim((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') === '/mcp') {
    require dirname(__DIR__) . '/vendor/autoload.php';
    require dirname(__DIR__) . '/src/routes/mcp.php';
    exit;
}

// OAuth for the MCP server (discovery, registration, consent, token): also sessionless.
$oauthPath = rtrim((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if (str_starts_with($oauthPath, '/oauth/') || str_starts_with($oauthPath, '/.well-known/oauth-')) {
    require dirname(__DIR__) . '/vendor/autoload.php';
    require dirname(__DIR__) . '/src/routes/oauth.php';
    exit;
}

// Keep PHP sessions in the data volume. The default location (/var/lib/php/sessions) lives inside the
// container, so a rebuild/restart would wipe every session mid-exam: students' CSRF tokens (and the teacher's
// login) would stop matching and submitting would fail. data/ is a mounted volume and survives rebuilds.
$sessionDir = dirname(__DIR__) . '/data/sessions';
if (!is_dir($sessionDir)) {
    @mkdir($sessionDir, 0700, true);
}
if (is_dir($sessionDir) && is_writable($sessionDir)) {
    session_save_path($sessionDir);
    ini_set('session.gc_maxlifetime', '86400'); // custom path: PHP's own GC is the only cleaner
}

// The session cookie is never readable by scripts, only sent on same-site requests, and (on https) only over https.
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $mathubHttps, 'httponly' => true, 'samesite' => 'Lax']);
ini_set('session.use_strict_mode', '1');
session_start();

require dirname(__DIR__) . '/vendor/autoload.php';

View::init(dirname(__DIR__) . '/src/views');
Auth::ensureUserExists();
Assignments::migrate();

function redirect(string $path): void
{
    header('Location: ' . $path);
    exit;
}

function jsonResponse(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function requireCsrf(): void
{
    if (!Csrf::verify($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        echo I18n::ui('Invalid CSRF token.');
        exit;
    }
}

function notFound(): void
{
    http_response_code(404);
    View::render('404', ['title' => I18n::ui('Not found')]);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if ($path === '') {
    $path = '/';
}
$segments = array_values(array_filter(explode('/', $path), fn($s) => $s !== ''));
$decoded = array_map('rawurldecode', $segments);

// /newadmin: Ant Design teacher dashboard (SPA shell + JSON API), see src/routes/newadmin.php.
require dirname(__DIR__) . '/src/routes/newadmin.php';

// Student accounts (sign up / log in / log out), only active when the teacher enabled them.
require dirname(__DIR__) . '/src/routes/accounts_public.php';

// A student still on the default password must change it before using anything else.
if (Accounts::mustChangePassword()) {
    redirect('/account/password');
}

// ---------------------------------------------------------------------
// Public routes
// ---------------------------------------------------------------------

if ($method === 'GET' && $path === '/') {
    $lang = I18n::defaultLang();
    $codeError = !empty($_SESSION['assignments_code_error']);
    unset($_SESSION['assignments_code_error']);
    $account = Accounts::current();
    $codeNotice = $_SESSION['assignments_code_notice'] ?? null;
    unset($_SESSION['assignments_code_notice']);
    $codeInfo = $_SESSION['assignments_code_info'] ?? null;
    unset($_SESSION['assignments_code_info']);
    View::render('home', [
        'title' => I18n::t($lang, 'breadcrumb.classes'),
        'lang' => $lang,
        'classes' => Storage::listClasses(),
        'codeError' => $codeError,
        'codeNotice' => $codeNotice,
        'codeInfo' => $codeInfo,
        'account' => $account,
        'myAssignments' => $account !== null ? Accounts::assignmentsFor($account) : [],
    ]);
    exit;
}

require dirname(__DIR__) . '/src/routes/assignments_public.php';

if ($method === 'GET' && count($decoded) === 2 && $decoded[0] === 'class') {
    $classSlug = $decoded[1];
    $classTitle = Storage::getClassTitle($classSlug);
    if ($classTitle === null) {
        notFound();
    }
    View::render('class', [
        'title' => $classTitle,
        'lang' => Storage::getClassLang($classSlug),
        'classSlug' => $classSlug,
        'classTitle' => $classTitle,
        'topics' => Storage::listTopics($classSlug),
    ]);
    exit;
}

if ($method === 'GET' && count($decoded) === 3 && $decoded[0] === 'class') {
    [, $classSlug, $topicSlug] = $decoded;
    $classTitle = Storage::getClassTitle($classSlug);
    $topicTitle = Storage::getTopicTitle($classSlug, $topicSlug);
    if ($classTitle === null || $topicTitle === null) {
        notFound();
    }
    View::render('topic', [
        'title' => $topicTitle,
        'lang' => Storage::getTopicLang($classSlug, $topicSlug),
        'classSlug' => $classSlug,
        'classTitle' => $classTitle,
        'topicSlug' => $topicSlug,
        'topicTitle' => $topicTitle,
        'materials' => Storage::listMaterials($classSlug, $topicSlug),
    ]);
    exit;
}

if ($method === 'GET' && count($decoded) === 4 && $decoded[0] === 'class') {
    [, $classSlug, $topicSlug, $materialSlug] = $decoded;
    $classTitle = Storage::getClassTitle($classSlug);
    $topicTitle = Storage::getTopicTitle($classSlug, $topicSlug);
    $content = Storage::getMaterialContent($classSlug, $topicSlug, $materialSlug);
    if ($classTitle === null || $topicTitle === null || $content === null) {
        notFound();
    }
    $html = Markdown::toHtml($content);
    View::render('material', [
        'materialSlug' => $materialSlug,
        'title' => Storage::getMaterialTitle($classSlug, $topicSlug, $materialSlug),
        'bodyClass' => 'page-material',
        'lang' => Storage::getTopicLang($classSlug, $topicSlug),
        'classSlug' => $classSlug,
        'classTitle' => $classTitle,
        'topicSlug' => $topicSlug,
        'topicTitle' => $topicTitle,
        'html' => $html,
        'toc' => Markdown::extractHeadings($html),
    ]);
    exit;
}

if ($method === 'GET' && count($decoded) === 4 && $decoded[0] === 'media') {
    [, $classSlug, $topicSlug, $filename] = $decoded;
    $path = Storage::mediaPath($classSlug, $topicSlug, $filename);
    if ($path === null) {
        notFound();
    }
    // The type comes from the extension, never from the file's content, and the browser may not sniff it:
    // an upload cannot turn into a page of this site. Anything but a PDF is also sandboxed (no scripts, no
    // same-origin access) in case someone opens it directly. Chrome's PDF viewer does not work inside a sandbox.
    $mime = Storage::mediaType($path);
    header('Content-Type: ' . ($mime ?? 'application/octet-stream'));
    header('X-Content-Type-Options: nosniff');
    if ($mime === null) {
        header('Content-Disposition: attachment');
    }
    if ($mime !== 'application/pdf') {
        header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:");
    }
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=86400');
    readfile($path);
    exit;
}

// ---------------------------------------------------------------------
// Retired classic admin
// ---------------------------------------------------------------------
// The classic /admin panel was replaced by /newadmin. Old bookmarks and links land on the
// dashboard (GET only: an old form POST must not silently go anywhere).

if ($decoded !== [] && $decoded[0] === 'admin' && ($method === 'GET' || $method === 'HEAD')) {
    redirect('/newadmin');
}

notFound();
