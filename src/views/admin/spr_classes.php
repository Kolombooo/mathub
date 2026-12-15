<div class="page-header">
    <div>
        <h1><?= View::tr('Student progress records') ?></h1>
        <p class="page-sub"><?= View::tr('Private to you. Names and records are stored encrypted.') ?></p>
    </div>
</div>
<?php if (empty($classes)): ?>
    <p class="empty"><?= View::tr('No classes yet.') ?></p>
<?php else: ?>
    <ul class="manage-list">
        <?php foreach ($classes as $c): ?>
            <li><span class="mat-main"><a class="row-link" href="/admin/classes/<?= rawurlencode($c['slug']) ?>/spr"><?= View::e($c['title']) ?></a></span></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
