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
                <form method="post" action="/account/logout" class="inline-form">
                    <?= Csrf::field() ?>
                    <span class="nav-account"><?= View::e($navAccount['email']) ?></span>
                    <button type="submit" class="link-button"><?= View::tr('Log out') ?></button>
                </form>
            <?php else: ?>
                <a href="/account/login"><?= View::tr('Log in') ?></a>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (Auth::isLoggedIn()): ?>
            <a href="/newadmin"><?= View::tr('Teacher panel') ?></a>
        <?php else: ?>
            <a href="/newadmin"><?= View::tr('Teacher login') ?></a>
        <?php endif; ?>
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
