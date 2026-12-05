<div class="page-header">
    <div>
        <h1><?= View::tr('Classes') ?></h1>
        <p class="page-sub"><?= View::tr('Select a class to manage its topics and materials.') ?></p>
    </div>
</div>

<form method="post" action="/admin/classes" class="toolbar">
    <?= Csrf::field() ?>
    <input type="text" name="title" placeholder="<?= View::tr('New class name') ?>" required aria-label="<?= View::tr('New class name') ?>" class="toolbar-input">
    <button type="submit"><?= View::tr('Add class') ?></button>
</form>

<?php if (empty($classes)): ?>
    <p class="empty"><?= View::tr('No classes yet. Add one above.') ?></p>
<?php else: ?>
    <ul class="manage-list class-list">
        <?php foreach ($classes as $class): ?>
            <?php $classUrl = '/admin/classes/' . rawurlencode($class['slug']); $st = $stats[$class['slug']] ?? ['topics' => 0, 'materials' => 0, 'exams' => 0]; ?>
            <li>
                <span class="mat-main">
                    <a class="row-link" href="<?= $classUrl ?>"><?= View::e($class['title']) ?></a>
                    <span class="item-meta"><?= View::tr('{n} topics', ['n' => $st['topics']]) ?> &middot; <?= View::tr('{n} materials', ['n' => $st['materials']]) ?></span>
                </span>
                <span class="actions">
                    <a href="/admin/exams?class=<?= rawurlencode($class['slug']) ?>" class="button-secondary small"><?= View::tr($st['exams'] === 1 ? '{n} exam' : '{n} exams', ['n' => $st['exams']]) ?></a>
                    <details class="menu">
                        <summary aria-label="<?= View::tr('Class actions') ?>"><?= AdminNav::icon('more_vert') ?></summary>
                        <div class="menu-panel">
                            <form method="post" action="<?= $classUrl ?>/rename">
                                <?= Csrf::field() ?>
                                <input type="text" name="title" value="<?= View::e($class['title']) ?>" required aria-label="<?= View::tr('Class name') ?>">
                                <button type="submit" class="small"><?= View::tr('Rename') ?></button>
                            </form>
                            <hr>
                            <form method="post" action="<?= $classUrl ?>/delete" onsubmit="return confirm(<?= View::jsq('Delete this class and everything in it?') ?>);">
                                <?= Csrf::field() ?>
                                <button type="submit" class="danger small"><?= View::tr('Delete class') ?></button>
                            </form>
                        </div>
                    </details>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
