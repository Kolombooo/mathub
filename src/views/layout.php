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
$navIcon = static fn(string $d): string => '<svg class="icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="' . $d . '"/></svg>';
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
<body class="<?= View::e($bodyClass ?? '') ?>">
<header class="site-header">
    <a class="brand" href="/"><?= View::tr('MatHub') ?></a>
    <nav>
        <?= $themeToggle('theme-toggle theme-toggle-compact') ?>
        <?php if (Accounts::isEnabled()): ?>
            <?php if (($navAccount = Accounts::current()) !== null): ?>
                <?php $navName = trim((string)($navAccount['link']['name'] ?? '')); ?>
                <form method="post" action="/account/logout" class="inline-form">
                    <?= Csrf::field() ?>
                    <a href="/account/password" class="nav-account-link"><?= View::tr('Change password') ?></a>
                    <span class="nav-account" title="<?= View::e($navAccount['email']) ?>"><?= View::e($navName !== '' ? $navName : $navAccount['email']) ?></span>
                    <button type="submit" class="nav-icon" aria-label="<?= View::tr('Log out') ?>" title="<?= View::tr('Log out') ?>"><?= $navIcon('M16 17v-3H9v-4h7V7l5 5-5 5zM14 2a2 2 0 0 1 2 2v2h-2V4H5v16h9v-2h2v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9z') ?></button>
                </form>
            <?php else: ?>
                <a href="/account/login"><?= View::tr('Log in') ?></a>
            <?php endif; ?>
        <?php endif; ?>
        <?php $teacherLabel = Auth::isLoggedIn() ? View::tr('Teacher panel') : View::tr('Teacher login'); ?>
        <a href="/newadmin" class="nav-icon" aria-label="<?= $teacherLabel ?>" title="<?= $teacherLabel ?>"><?= $navIcon('M12 2 4 5v6c0 5 3.4 9.7 8 11 4.6-1.3 8-6 8-11V5l-8-3zm0 2.2 6 2.3v4.5c0 3.9-2.5 7.6-6 8.9-3.5-1.3-6-5-6-8.9V6.5l6-2.3zM12 7a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zm-4 9c.5-1.5 2.2-2.5 4-2.5s3.5 1 4 2.5H8z') ?></a>
    </nav>
</header>
<main class="site-main">
<?= $content ?>
</main>
<footer class="site-footer">
    <span>MatHub &mdash; <?= View::tr('Material Hub') ?></span>
</footer>
</body>
</html>
