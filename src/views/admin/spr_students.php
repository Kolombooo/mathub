<?php $base = '/admin/classes/' . rawurlencode($classSlug); $sprBase = $base . '/spr'; ?>
<p class="breadcrumbs"><a href="/admin"><?= View::tr('Classes') ?></a> / <a href="<?= $base ?>"><?= View::e($classTitle) ?></a></p>
<div class="page-header">
    <div>
        <h1><?= View::tr('Student progress records') ?></h1>
        <p class="page-sub"><?= View::tr('Private to you. Names and records are stored encrypted.') ?></p>
    </div>
</div>

<form method="post" action="<?= $sprBase ?>/students" class="panel" style="max-width:520px">
    <?= Csrf::field() ?>
    <label><?= View::tr('Add students (one name per line)') ?>
        <textarea name="names" rows="5" required></textarea>
    </label>
    <button type="submit"><?= View::tr('Add students') ?></button>
</form>

<?php if (empty($students)): ?>
    <p class="empty"><?= View::tr('No students yet. Add some above.') ?></p>
<?php else: ?>
    <ul class="manage-list">
        <?php foreach ($students as $s): ?>
            <li>
                <span class="mat-main">
                    <a class="row-link" href="<?= $sprBase ?>/students/<?= rawurlencode($s['id']) ?>"><?= View::e($s['name']) ?></a>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
