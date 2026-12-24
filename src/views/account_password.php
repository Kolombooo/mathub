<h1><?= View::tr('Change password') ?></h1>
<form method="post" action="/account/password" class="form-narrow">
    <?= Csrf::field() ?>
    <?php if (!empty($forced)): ?><div class="flash"><?= View::tr('You are using the default password. Choose your own password to continue.') ?></div><?php endif; ?>
    <?php if (!empty($done)): ?><div class="flash"><?= View::tr('Password changed.') ?></div><?php endif; ?>
    <?php if (!empty($error)): ?><div class="flash flash-error"><?= View::e($error) ?></div><?php endif; ?>
    <label><?= View::tr('Current password') ?>
        <input type="password" name="current" required autocomplete="current-password">
    </label>
    <label><?= View::tr('New password') ?>
        <input type="password" name="password" required minlength="8" autocomplete="new-password">
    </label>
    <label><?= View::tr('Repeat new password') ?>
        <input type="password" name="password2" required minlength="8" autocomplete="new-password">
    </label>
    <button type="submit"><?= View::tr('Change password') ?></button>
</form>
