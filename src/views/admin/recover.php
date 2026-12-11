<div class="login-wrap">
    <h1><?= View::tr('Recover access') ?></h1>
    <p class="muted"><?= View::tr('Enter your recovery code and choose a new password. Your encrypted student records stay readable.') ?></p>
    <?php if (!empty($error)): ?>
        <div class="flash flash-error"><?= View::e($error) ?></div>
    <?php endif; ?>
    <form method="post" action="/admin/recover">
        <?= Csrf::field() ?>
        <label><?= View::tr('Recovery code') ?>
            <input type="text" name="code" required autofocus autocomplete="off">
        </label>
        <label><?= View::tr('New password') ?>
            <input type="password" name="new_password" required minlength="8">
        </label>
        <button type="submit"><?= View::tr('Set new password') ?></button>
    </form>
    <p><a href="/admin/login"><?= View::tr('Back to login') ?></a></p>
</div>
