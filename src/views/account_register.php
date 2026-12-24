<h1><?= View::tr('Create an account') ?></h1>
<form method="post" action="/account/register" class="form-narrow">
    <?= Csrf::field() ?>
    <?php if (!empty($error)): ?><div class="flash flash-error"><?= View::e($error) ?></div><?php endif; ?>
    <label><?= View::tr('Email') ?>
        <input type="email" name="email" value="<?= View::e($email) ?>" required autocomplete="email" maxlength="254">
    </label>
    <label><?= View::tr('Password') ?>
        <input type="password" name="password" required minlength="8" maxlength="200" autocomplete="new-password">
    </label>
    <label><?= View::tr('Repeat password') ?>
        <input type="password" name="password2" required minlength="8" maxlength="200" autocomplete="new-password">
    </label>
    <p class="empty"><?= View::tr('Your teacher links your account to your name in the class. Until then you will not see any assignments.') ?></p>
    <button type="submit"><?= View::tr('Create an account') ?></button>
    <p class="empty"><a href="/account/login"><?= View::tr('I already have an account') ?></a></p>
</form>
