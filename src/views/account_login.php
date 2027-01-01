<h1><?= View::tr('Log in') ?></h1>
<form method="post" action="/account/login" class="form-narrow">
    <?= Csrf::field() ?>
    <?php if (!empty($notice)): ?><div class="flash"><?= View::e($notice) ?></div><?php endif; ?>
    <?php if (!empty($error)): ?><div class="flash flash-error"><?= View::e($error) ?></div><?php endif; ?>
    <label><?= View::tr('Email') ?>
        <input type="email" name="email" value="<?= View::e($email) ?>" required autocomplete="email" maxlength="254">
    </label>
    <label><?= View::tr('Password') ?>
        <input type="password" name="password" required autocomplete="current-password">
    </label>
    <button type="submit"><?= View::tr('Log in') ?></button>
    <?php if (!empty($registrationOpen)): ?><p class="empty"><a href="/account/register"><?= View::tr('Create an account') ?></a></p><?php endif; ?>
</form>
