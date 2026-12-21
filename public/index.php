<?php
declare(strict_types=1);

session_start();

require dirname(__DIR__) . '/vendor/autoload.php';

View::init(dirname(__DIR__) . '/src/views');
Auth::ensureUserExists();
Exams::migrate();

function flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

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

// ---------------------------------------------------------------------
// Public routes
// ---------------------------------------------------------------------

if ($method === 'GET' && $path === '/') {
    $lang = I18n::defaultLang();
    $codeError = !empty($_SESSION['exams_code_error']);
    unset($_SESSION['exams_code_error']);
    View::render('home', ['title' => I18n::t($lang, 'breadcrumb.classes'), 'lang' => $lang, 'classes' => Storage::listClasses(), 'codeError' => $codeError]);
    exit;
}

require dirname(__DIR__) . '/src/routes/exams_public.php';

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
    $mime = mime_content_type($path) ?: 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=86400');
    readfile($path);
    exit;
}

// ---------------------------------------------------------------------
// Admin: auth
// ---------------------------------------------------------------------

if ($path === '/admin/login') {
    if ($method === 'GET') {
        if (Auth::isLoggedIn()) {
            redirect('/admin');
        }
        View::render('admin/login', ['title' => I18n::ui('Teacher login')]);
        exit;
    }
    if ($method === 'POST') {
        requireCsrf();
        if (Auth::attempt((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''))) {
            // Unlocks (or on first use creates) the key for the encrypted student records.
            redirect(Spr::unlockOnLogin((string)($_POST['password'] ?? '')) ? '/admin/spr/recovery' : '/admin');
        }
        View::render('admin/login', ['title' => I18n::ui('Teacher login'), 'error' => I18n::ui('Invalid username or password.')]);
        exit;
    }
}

if ($path === '/admin/recover') {
    if ($method === 'GET') {
        View::render('admin/recover', ['title' => I18n::ui('Recover access')]);
        exit;
    }
    if ($method === 'POST') {
        requireCsrf();
        $new = (string)($_POST['new_password'] ?? '');
        $error = null;
        if (strlen($new) < 8) {
            $error = I18n::ui('New password must be at least 8 characters.');
        } elseif (!Spr::recover((string)($_POST['code'] ?? ''), $new)) {
            $error = I18n::ui('Invalid recovery code.');
        }
        if ($error !== null) {
            View::render('admin/recover', ['title' => I18n::ui('Recover access'), 'error' => $error]);
            exit;
        }
        Auth::resetPassword($new);
        Spr::regenerateRecoveryCode();
        redirect('/admin/spr/recovery');
    }
}

if ($path === '/admin/logout' && $method === 'POST') {
    requireCsrf();
    Auth::logout();
    redirect('/');
}

// Everything else under /admin requires login.
if ($decoded !== [] && $decoded[0] === 'admin' && $path !== '/admin/login') {
    Auth::requireLogin();
}

if ($path === '/admin/account') {
    if ($method === 'GET') {
        View::render('admin/account', ['title' => I18n::ui('Account')]);
        exit;
    }
}

if ($path === '/admin/account/password' && $method === 'POST') {
    requireCsrf();
    $current = (string)($_POST['current_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    if (strlen($new) < 8) {
        View::render('admin/account', ['title' => I18n::ui('Account'), 'error' => I18n::ui('New password must be at least 8 characters.')]);
        exit;
    }
    if (!Auth::changePassword($current, $new)) {
        View::render('admin/account', ['title' => I18n::ui('Account'), 'error' => I18n::ui('Current password is incorrect.')]);
        exit;
    }
    Spr::changePassword($current, $new);
    flash('success', I18n::ui('Password changed.'));
    redirect('/admin/account');
}

// ---------------------------------------------------------------------
// Admin: dashboard / classes
// ---------------------------------------------------------------------

if ($path === '/admin' && $method === 'GET') {
    $classes = Storage::listClasses();
    $stats = [];
    foreach ($classes as $c) {
        $topics = Storage::listTopics($c['slug']);
        $stats[$c['slug']] = [
            'topics' => count($topics),
            'materials' => array_sum(array_map(fn($t) => count(Storage::listMaterials($c['slug'], $t['slug'])), $topics)),
        ];
    }
    View::render('admin/dashboard', ['title' => I18n::ui('Admin'), 'classes' => $classes, 'stats' => $stats]);
    exit;
}

if ($path === '/admin/classes' && $method === 'POST') {
    requireCsrf();
    try {
        Storage::createClass((string)($_POST['title'] ?? ''));
        flash('success', I18n::ui('Class created.'));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/admin');
}

if (count($decoded) === 3 && $decoded[0] === 'admin' && $decoded[1] === 'classes' && $method === 'GET') {
    $classSlug = $decoded[2];
    $classTitle = Storage::getClassTitle($classSlug);
    if ($classTitle === null) {
        notFound();
    }
    $topics = Storage::listTopics($classSlug);
    $materialsByTopic = [];
    foreach ($topics as $t) {
        $materialsByTopic[$t['slug']] = Storage::listMaterials($classSlug, $t['slug']);
    }
    View::render('admin/class', [
        'title' => $classTitle,
        'classSlug' => $classSlug,
        'classTitle' => $classTitle,
        'topics' => $topics,
        'materialsByTopic' => $materialsByTopic,
    ]);
    exit;
}

if (count($decoded) === 4 && $decoded[0] === 'admin' && $decoded[1] === 'classes' && $decoded[3] === 'rename' && $method === 'POST') {
    requireCsrf();
    $classSlug = $decoded[2];
    try {
        Storage::renameClass($classSlug, (string)($_POST['title'] ?? ''));
        flash('success', I18n::ui('Class renamed.'));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/admin');
}

if (count($decoded) === 4 && $decoded[0] === 'admin' && $decoded[1] === 'classes' && $decoded[3] === 'delete' && $method === 'POST') {
    requireCsrf();
    Storage::deleteClass($decoded[2]);
    flash('success', I18n::ui('Class deleted.'));
    redirect('/admin');
}

// ---------------------------------------------------------------------
// Admin: topics
// ---------------------------------------------------------------------

if (count($decoded) === 4 && $decoded[0] === 'admin' && $decoded[1] === 'classes' && $decoded[3] === 'topics' && $method === 'POST') {
    requireCsrf();
    $classSlug = $decoded[2];
    try {
        Storage::createTopic($classSlug, (string)($_POST['title'] ?? ''));
        flash('success', I18n::ui('Topic created.'));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/admin/classes/' . rawurlencode($classSlug));
}

if (count($decoded) === 5 && $decoded[0] === 'admin' && $decoded[1] === 'classes' && $decoded[3] === 'topics' && $method === 'GET') {
    [, , $classSlug, , $topicSlug] = $decoded;
    $classTitle = Storage::getClassTitle($classSlug);
    $topicTitle = Storage::getTopicTitle($classSlug, $topicSlug);
    if ($classTitle === null || $topicTitle === null) {
        notFound();
    }
    View::render('admin/topic', [
        'title' => $topicTitle,
        'classSlug' => $classSlug,
        'classTitle' => $classTitle,
        'topicSlug' => $topicSlug,
        'topicTitle' => $topicTitle,
        'topicLang' => Storage::getTopicLang($classSlug, $topicSlug),
        'languages' => I18n::available(),
        'materials' => Storage::listMaterials($classSlug, $topicSlug),
        'uploads' => Storage::listUploads($classSlug, $topicSlug),
    ]);
    exit;
}

if (count($decoded) === 6 && $decoded[0] === 'admin' && $decoded[1] === 'classes' && $decoded[3] === 'topics' && $decoded[5] === 'rename' && $method === 'POST') {
    requireCsrf();
    [, , $classSlug, , $topicSlug] = $decoded;
    try {
        Storage::renameTopic($classSlug, $topicSlug, (string)($_POST['title'] ?? ''));
        flash('success', I18n::ui('Topic renamed.'));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/admin/classes/' . rawurlencode($classSlug));
}

if (count($decoded) === 6 && $decoded[0] === 'admin' && $decoded[1] === 'classes' && $decoded[3] === 'topics' && $decoded[5] === 'language' && $method === 'POST') {
    requireCsrf();
    [, , $classSlug, , $topicSlug] = $decoded;
    try {
        Storage::setTopicLang($classSlug, $topicSlug, (string)($_POST['lang'] ?? ''));
        flash('success', I18n::ui('Language updated.'));
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/admin/classes/' . rawurlencode($classSlug) . '/topics/' . rawurlencode($topicSlug));
}

if (count($decoded) === 6 && $decoded[0] === 'admin' && $decoded[1] === 'classes' && $decoded[3] === 'topics' && $decoded[5] === 'move' && $method === 'POST') {
    requireCsrf();
    [, , $classSlug, , $topicSlug] = $decoded;
    $slugs = array_column(Storage::listTopics($classSlug), 'slug');
    $index = array_search($topicSlug, $slugs, true);
    if ($index !== false) {
        $swapWith = ($_POST['direction'] ?? '') === 'up' ? $index - 1 : $index + 1;
        if ($swapWith >= 0 && $swapWith < count($slugs)) {
            [$slugs[$index], $slugs[$swapWith]] = [$slugs[$swapWith], $slugs[$index]];
            Storage::reorderTopics($classSlug, $slugs);
        }
    }
    redirect('/admin/classes/' . rawurlencode($classSlug));
}

if (count($decoded) === 6 && $decoded[0] === 'admin' && $decoded[1] === 'classes' && $decoded[3] === 'topics' && $decoded[5] === 'delete' && $method === 'POST') {
    requireCsrf();
    [, , $classSlug, , $topicSlug] = $decoded;
    Storage::deleteTopic($classSlug, $topicSlug);
    flash('success', I18n::ui('Topic deleted.'));
    redirect('/admin/classes/' . rawurlencode($classSlug));
}

// ---------------------------------------------------------------------
// Admin: materials
// ---------------------------------------------------------------------

if (count($decoded) === 7 && $decoded[5] === 'materials' && $decoded[6] === 'new' && $method === 'GET') {
    [, , $classSlug, , $topicSlug] = $decoded;
    $classTitle = Storage::getClassTitle($classSlug);
    $topicTitle = Storage::getTopicTitle($classSlug, $topicSlug);
    if ($classTitle === null || $topicTitle === null) {
        notFound();
    }
    View::render('admin/material_edit', [
        'title' => I18n::ui('New material'),
        'bodyClass' => 'page-doc-editor',
        'classSlug' => $classSlug,
        'classTitle' => $classTitle,
        'topicSlug' => $topicSlug,
        'topicTitle' => $topicTitle,
        'materialSlug' => null,
        'materialTitle' => '',
        'body' => '',
    ]);
    exit;
}

if (count($decoded) === 8 && $decoded[5] === 'materials' && $decoded[7] === 'edit' && $method === 'GET') {
    [, , $classSlug, , $topicSlug, , $materialSlug] = $decoded;
    $classTitle = Storage::getClassTitle($classSlug);
    $topicTitle = Storage::getTopicTitle($classSlug, $topicSlug);
    $content = Storage::getMaterialContent($classSlug, $topicSlug, $materialSlug);
    if ($classTitle === null || $topicTitle === null || $content === null) {
        notFound();
    }
    $materialTitle = Storage::getMaterialTitle($classSlug, $topicSlug, $materialSlug);
    $body = preg_replace('/^#\s+.*\r?\n\r?\n?/', '', $content, 1);
    View::render('admin/material_edit', [
        'title' => I18n::ui('Edit material'),
        'bodyClass' => 'page-doc-editor',
        'classSlug' => $classSlug,
        'classTitle' => $classTitle,
        'topicSlug' => $topicSlug,
        'topicTitle' => $topicTitle,
        'materialSlug' => $materialSlug,
        'materialTitle' => $materialTitle,
        'body' => $body,
    ]);
    exit;
}

if (count($decoded) === 7 && $decoded[5] === 'materials' && $decoded[6] === 'save' && $method === 'POST') {
    requireCsrf();
    [, , $classSlug, , $topicSlug] = $decoded;
    $materialSlug = $_POST['material_slug'] ?? null;
    try {
        $slug = Storage::saveMaterial($classSlug, $topicSlug, $materialSlug ?: null, (string)($_POST['title'] ?? ''), (string)($_POST['body'] ?? ''));
        flash('success', I18n::ui('Material saved.'));
        redirect('/admin/classes/' . rawurlencode($classSlug) . '/topics/' . rawurlencode($topicSlug) . '/materials/' . rawurlencode($slug) . '/edit');
    } catch (StorageException $e) {
        flash('error', $e->getMessage());
        redirect('/admin/classes/' . rawurlencode($classSlug) . '/topics/' . rawurlencode($topicSlug));
    }
}

if (count($decoded) === 8 && $decoded[5] === 'materials' && $decoded[7] === 'delete' && $method === 'POST') {
    requireCsrf();
    [, , $classSlug, , $topicSlug, , $materialSlug] = $decoded;
    Storage::deleteMaterial($classSlug, $topicSlug, $materialSlug);
    flash('success', I18n::ui('Material deleted.'));
    redirect('/admin/classes/' . rawurlencode($classSlug) . '/topics/' . rawurlencode($topicSlug));
}

if (count($decoded) === 8 && $decoded[5] === 'materials' && $decoded[7] === 'move' && $method === 'POST') {
    requireCsrf();
    [, , $classSlug, , $topicSlug, , $materialSlug] = $decoded;
    $materials = array_column(Storage::listMaterials($classSlug, $topicSlug), 'slug');
    $index = array_search($materialSlug, $materials, true);
    if ($index !== false) {
        $direction = $_POST['direction'] ?? '';
        $swapWith = $direction === 'up' ? $index - 1 : $index + 1;
        if ($swapWith >= 0 && $swapWith < count($materials)) {
            [$materials[$index], $materials[$swapWith]] = [$materials[$swapWith], $materials[$index]];
            Storage::reorderMaterials($classSlug, $topicSlug, $materials);
        }
    }
    $back = (string)($_POST['return'] ?? '');
    redirect($back === '/admin/classes/' . rawurlencode($classSlug) ? $back : '/admin/classes/' . rawurlencode($classSlug) . '/topics/' . rawurlencode($topicSlug));
}

// ---------------------------------------------------------------------
// Admin: uploads
// ---------------------------------------------------------------------

if (count($decoded) === 6 && $decoded[5] === 'uploads' && $method === 'POST') {
    if (!Csrf::verify($_POST['csrf_token'] ?? null)) {
        jsonResponse(['ok' => false, 'error' => I18n::ui('Invalid CSRF token.')], 400);
    }
    [, , $classSlug, , $topicSlug] = $decoded;
    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        jsonResponse(['ok' => false, 'error' => I18n::ui('No file uploaded.')], 400);
    }
    try {
        $result = Storage::saveUpload($classSlug, $topicSlug, $_FILES['file']['tmp_name'], $_FILES['file']['name']);
        jsonResponse(['ok' => true] + $result);
    } catch (StorageException $e) {
        jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

if (count($decoded) === 8 && $decoded[5] === 'uploads' && $decoded[7] === 'delete' && $method === 'POST') {
    requireCsrf();
    [, , $classSlug, , $topicSlug, , $filename] = $decoded;
    Storage::deleteUpload($classSlug, $topicSlug, $filename);
    flash('success', I18n::ui('File deleted.'));
    redirect('/admin/classes/' . rawurlencode($classSlug) . '/topics/' . rawurlencode($topicSlug));
}

require dirname(__DIR__) . '/src/routes/exam_contents_admin.php';
require dirname(__DIR__) . '/src/routes/exams_admin.php';
require dirname(__DIR__) . '/src/routes/spr_admin.php';

notFound();
