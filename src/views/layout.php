<?php
$themeToggle = static function (string $class): string {
    $svg = static fn(string $mode, string $d) => '<svg class="icon theme-icon theme-icon-' . $mode . '" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="' . $d . '"/></svg>';
    return '<button type="button" class="' . $class . '" data-theme-toggle'
        . ' data-label-system="' . View::tr('Theme: system') . '"'
        . ' data-label-light="' . View::tr('Theme: light') . '"'
        . ' data-label-dark="' . View::tr('Theme: dark') . '"'
        . ' aria-label="' . View::tr('Theme: system') . '" title="' . View::tr('Theme: system') . '">'
        . $svg('system', 'M4 5h16a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1h-6v2h3v2H7v-2h3v-2H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zm1 2v8h14V7H5z')
        . $svg('light', 'M12 7a5 5 0 1 1 0 10 5 5 0 0 1 0-10zM11 1h2v3h-2V1zm0 19h2v3h-2v-3zM1 11h3v2H1v-2zm19 0h3v2h-3v-2zM4.2 5.6l1.4-1.4 2.1 2.1-1.4 1.4-2.1-2.1zm12.1 12.1 1.4-1.4 2.1 2.1-1.4 1.4-2.1-2.1zM5.6 19.8l-1.4-1.4 2.1-2.1 1.4 1.4-2.1 2.1zM17.7 7.7l-1.4-1.4 2.1-2.1 1.4 1.4-2.1 2.1z')
        . $svg('dark', 'M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z')
        . '<span data-theme-label>' . View::tr('Theme: system') . '</span></button>';
};
$requestPath = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/') ?: '/';
$isAdminShell = AdminNav::isAdminPage($requestPath);
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<!DOCTYPE html>
<html lang="<?= View::e($lang ?? I18n::defaultLang()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= isset($title) ? View::e($title) . ' · MatHub' : 'MatHub' ?></title>
<link rel="preload" href="/assets/fonts/hanken-grotesk-latin.woff2" as="font" type="font/woff2" crossorigin>
<script>try{var t=localStorage.getItem('mathub-theme');if(t==='light'||t==='dark')document.documentElement.setAttribute('data-theme',t);}catch(e){}</script>
<link rel="stylesheet" href="<?= View::e(View::asset('/assets/style.css')) ?>">
<script src="<?= View::e(View::asset('/assets/theme.js')) ?>" defer></script>
</head>
<?php if ($isAdminShell): $nav = AdminNav::build($requestPath); ?>
<body class="admin-body <?= View::e($bodyClass ?? '') ?>">
<input type="checkbox" id="nav-toggle" class="nav-toggle" aria-hidden="true">
<div class="admin-shell">
    <aside class="sidebar" aria-label="<?= View::tr('Teacher navigation') ?>">
        <div class="sidebar-head">
            <a class="brand" href="/admin"><?= View::tr('MatHub') ?></a>
            <label for="nav-toggle" class="sidebar-close" aria-label="<?= View::tr('Close menu') ?>"><?= AdminNav::icon('close') ?></label>
        </div>

        <nav class="sidebar-nav">
            <?php foreach ($nav['sections'] as $section): ?>
                <div class="sidebar-section">
                    <?php if ($section['label'] !== null): ?>
                        <span class="sidebar-eyebrow"><?= View::e($section['label']) ?></span>
                    <?php endif; ?>
                    <ul>
                        <?php foreach ($section['items'] as $item): ?>
                            <?php $col = $item['collapse'] ?? null; $subId = $col ? 'sidebar-sub-' . $col['id'] : ''; ?>
                            <li>
                                <?php if ($col): ?><div class="sidebar-row"><?php endif; ?>
                                <a class="sidebar-link<?= $item['active'] ? ' is-active' : '' ?>" href="<?= View::e($item['href']) ?>"<?= !empty($item['external']) ? ' target="_blank" rel="noopener"' : '' ?><?= $item['active'] ? ' aria-current="page"' : '' ?>>
                                    <?= AdminNav::icon($item['icon']) ?>
                                    <span><?= View::e($item['label']) ?></span>
                                </a>
                                <?php if ($col && !empty($item['children'])): ?>
                                    <button type="button" class="sidebar-toggle" data-collapse="<?= View::e($col['id']) ?>" aria-controls="<?= $subId ?>" aria-expanded="<?= $col['open'] ? 'true' : 'false' ?>" aria-label="<?= View::tr('Show or hide the classes') ?>"><?= AdminNav::icon('chevron') ?></button>
                                <?php endif; ?>
                                <?php if ($col): ?></div><?php endif; ?>
                                <?php if (!empty($item['children'])): ?>
                                    <ul class="sidebar-sub"<?= $col ? ' id="' . $subId . '"' . ($col['open'] ? '' : ' hidden') : '' ?>>
                                        <?php foreach ($item['children'] as $child): ?>
                                            <li><a class="sidebar-sublink<?= $child['active'] ? ' is-active' : '' ?>" href="<?= View::e($child['href']) ?>"><?= View::e($child['label']) ?></a></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endforeach; ?>
        </nav>

        <script>
        // Collapsible sidebar groups: the state lives in a cookie (mathub_nav_<id>=closed) so the server renders it.
        document.querySelectorAll('[data-collapse]').forEach(function (b) {
            b.addEventListener('click', function () {
                var list = document.getElementById(b.getAttribute('aria-controls'));
                var open = list.hidden;
                list.hidden = !open;
                b.setAttribute('aria-expanded', open ? 'true' : 'false');
                document.cookie = 'mathub_nav_' + b.dataset.collapse + '=' + (open ? 'open' : 'closed') + '; path=/; max-age=31536000; SameSite=Lax';
            });
        });
        </script>
        <div class="sidebar-foot">
            <?= $themeToggle('sidebar-link theme-toggle') ?>
            <a class="sidebar-link<?= $requestPath === '/admin/account' ? ' is-active' : '' ?>" href="/admin/account"><?= AdminNav::icon('person') ?><span><?= View::tr('Account') ?></span></a>
            <a class="sidebar-link" href="/" target="_blank" rel="noopener"><?= AdminNav::icon('open_in_new') ?><span><?= View::tr('View student site') ?></span></a>
            <form method="post" action="/admin/logout">
                <?= Csrf::field() ?>
                <button type="submit" class="sidebar-link"><?= AdminNav::icon('logout') ?><span><?= View::tr('Log out') ?></span></button>
            </form>
        </div>
    </aside>
    <label for="nav-toggle" class="sidebar-scrim" aria-hidden="true"></label>

    <div class="admin-content">
        <header class="admin-topbar">
            <label for="nav-toggle" class="topbar-menu" aria-label="<?= View::tr('Open menu') ?>"><?= AdminNav::icon('menu') ?></label>
            <a class="brand" href="/admin"><?= View::tr('MatHub') ?></a>
        </header>
        <main class="admin-main">
            <?php if (!empty($flash)): ?>
                <div class="flash flash-<?= View::e($flash['type']) ?>"><?= View::e($flash['message']) ?></div>
            <?php endif; ?>
            <?= $content ?>
        </main>
    </div>
</div>
</body>
<?php else: ?>
<body class="<?= View::e($bodyClass ?? '') ?>">
<header class="site-header">
    <a class="brand" href="/"><?= View::tr('MatHub') ?></a>
    <nav>
        <?= $themeToggle('theme-toggle theme-toggle-compact') ?>
        <?php if (Auth::isLoggedIn()): ?>
            <a href="/admin"><?= View::tr('Teacher panel') ?></a>
        <?php else: ?>
            <a href="/admin/login"><?= View::tr('Teacher login') ?></a>
        <?php endif; ?>
    </nav>
</header>
<main class="site-main">
<?php if (!empty($flash)): ?>
    <div class="flash flash-<?= View::e($flash['type']) ?>"><?= View::e($flash['message']) ?></div>
<?php endif; ?>
<?= $content ?>
</main>
<footer class="site-footer">
    <span>MatHub &mdash; <?= View::tr('Material Hub') ?></span>
</footer>
</body>
<?php endif; ?>
</html>
