<?php
// One material in a topic. Expects $classSlug, $topicSlug, $material, $i, $count, $examCounts.
$_t = '/admin/classes/' . rawurlencode($classSlug) . '/topics/' . rawurlencode($topicSlug);
$_m = $_t . '/materials/' . rawurlencode($material['slug']);
$_n = $examCounts[$topicSlug . '/' . $material['slug']] ?? 0;
?>
<li>
    <span class="mat-main">
        <a class="row-link" href="<?= $_m ?>/edit"><?= View::e($material['title']) ?></a>
        <?php if ($_n): ?>
            <a class="mat-exams" href="/admin/exams?class=<?= rawurlencode($classSlug) ?>"><?= View::tr($_n === 1 ? '{n} exam' : '{n} exams', ['n' => $_n]) ?></a>
        <?php endif; ?>
    </span>
    <span class="actions">
        <?php foreach (['up' => $i === 0, 'down' => $i === $count - 1] as $dir => $off): ?>
            <form method="post" action="<?= $_m ?>/move" class="inline-form">
                <?= Csrf::field() ?>
                <input type="hidden" name="direction" value="<?= $dir ?>">
                <?php if (!empty($returnTo)): ?><input type="hidden" name="return" value="<?= View::e($returnTo) ?>"><?php endif; ?>
                <button type="submit" class="icon-action" <?= $off ? 'disabled' : '' ?> title="<?= View::tr($dir === 'up' ? 'Move up' : 'Move down') ?>" aria-label="<?= View::tr($dir === 'up' ? 'Move up' : 'Move down') ?>"><?= AdminNav::icon('arrow_' . $dir) ?></button>
            </form>
        <?php endforeach; ?>
        <a href="/admin/exams?class=<?= rawurlencode($classSlug) ?>&amp;lesson=<?= rawurlencode($topicSlug . '/' . $material['slug']) ?>" class="button-secondary small"><?= View::tr('+ Exam') ?></a>
        <details class="menu">
            <summary aria-label="<?= View::tr('Material actions') ?>"><?= AdminNav::icon('more_vert') ?></summary>
            <div class="menu-panel menu-list">
                <a href="/class/<?= rawurlencode($classSlug) ?>/<?= rawurlencode($topicSlug) ?>/<?= rawurlencode($material['slug']) ?>" target="_blank" rel="noopener"><?= View::tr('View as student') ?></a>
                <hr>
                <form method="post" action="<?= $_m ?>/delete" onsubmit="return confirm(<?= View::jsq('Delete this material?') ?>);">
                    <?= Csrf::field() ?>
                    <button type="submit" class="danger small"><?= View::tr('Delete material') ?></button>
                </form>
            </div>
        </details>
    </span>
</li>
