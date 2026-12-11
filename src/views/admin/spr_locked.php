<p class="breadcrumbs"><a href="/admin/classes/<?= rawurlencode($classSlug) ?>"><?= View::e($classTitle) ?></a></p>
<div class="page-header">
    <div>
        <h1><?= View::tr('Student progress records') ?></h1>
    </div>
</div>
<?php if (!empty($error)): ?>
    <div class="flash flash-error"><?= View::e($error) ?></div>
<?php else: ?>
    <div class="panel" style="max-width:520px">
        <p><?= View::tr('Student records are encrypted with a key unlocked by your password when you log in. This session was started before that, so the records are locked.') ?></p>
        <form method="post" action="/admin/logout">
            <?= Csrf::field() ?>
            <button type="submit"><?= View::tr('Log out and log in again') ?></button>
        </form>
    </div>
<?php endif; ?>
