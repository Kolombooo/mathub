<?php $base = '/admin/classes/' . rawurlencode($classSlug); $returnTo = $base; ?>
<p class="breadcrumbs"><a href="/admin"><?= View::tr('Classes') ?></a></p>
<div class="page-header">
    <div>
        <h1><?= View::e($classTitle) ?></h1>
        <p class="page-sub"><?= View::tr('Topics and materials. Open a material to edit it; exams for this class are under Exams.') ?></p>
    </div>
    <div class="page-actions">
        <a href="/admin/exams?class=<?= rawurlencode($classSlug) ?>" class="button-secondary"><?= View::tr('Exams') ?></a>
        <a href="/class/<?= rawurlencode($classSlug) ?>" class="button-secondary" target="_blank" rel="noopener"><?= AdminNav::icon('open_in_new') ?><span><?= View::tr('Class page') ?></span></a>
    </div>
</div>

<form method="post" action="<?= $base ?>/topics" class="toolbar">
    <?= Csrf::field() ?>
    <input type="text" name="title" placeholder="<?= View::tr('New topic name') ?>" required aria-label="<?= View::tr('New topic name') ?>" class="toolbar-input">
    <button type="submit"><?= View::tr('Add topic') ?></button>
</form>

<?php if (empty($topics)): ?>
    <p class="empty"><?= View::tr('No topics yet. Add one above.') ?></p>
<?php else: ?>
    <?php foreach ($topics as $ti => $topic):
        $topicUrl = $base . '/topics/' . rawurlencode($topic['slug']);
        $materials = $materialsByTopic[$topic['slug']] ?? [];
    ?>
    <section class="topic-block" aria-labelledby="t-<?= View::e($topic['slug']) ?>">
        <div class="topic-head">
            <h2 id="t-<?= View::e($topic['slug']) ?>"><a href="<?= $topicUrl ?>"><?= View::e($topic['title']) ?></a></h2>
            <span class="actions">
                <?php foreach (['up' => $ti === 0, 'down' => $ti === count($topics) - 1] as $dir => $off): ?>
                    <form method="post" action="<?= $topicUrl ?>/move" class="inline-form">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="direction" value="<?= $dir ?>">
                        <button type="submit" class="icon-action" <?= $off ? 'disabled' : '' ?> title="<?= View::tr($dir === 'up' ? 'Move up' : 'Move down') ?>" aria-label="<?= View::tr($dir === 'up' ? 'Move up' : 'Move down') ?>"><?= AdminNav::icon('arrow_' . $dir) ?></button>
                    </form>
                <?php endforeach; ?>
                <a href="<?= $topicUrl ?>/materials/new" class="button-secondary small"><?= View::tr('+ New material') ?></a>
                <details class="menu">
                    <summary aria-label="<?= View::tr('Topic actions') ?>"><?= AdminNav::icon('more_vert') ?></summary>
                    <div class="menu-panel">
                        <form method="post" action="<?= $topicUrl ?>/rename">
                            <?= Csrf::field() ?>
                            <input type="text" name="title" value="<?= View::e($topic['title']) ?>" required aria-label="<?= View::tr('Topic name') ?>">
                            <button type="submit" class="small"><?= View::tr('Rename') ?></button>
                        </form>
                        <hr>
                        <a href="<?= $topicUrl ?>" class="menu-link"><?= View::tr('Files and language') ?></a>
                        <hr>
                        <form method="post" action="<?= $topicUrl ?>/delete" onsubmit="return confirm(<?= View::jsq('Delete this topic and everything in it?') ?>);">
                            <?= Csrf::field() ?>
                            <button type="submit" class="danger small"><?= View::tr('Delete topic') ?></button>
                        </form>
                    </div>
                </details>
            </span>
        </div>
        <?php if (!$materials): ?>
            <p class="empty topic-empty"><?= View::tr('No materials yet.') ?></p>
        <?php else: ?>
            <ul class="manage-list material-list">
                <?php $topicSlug = $topic['slug']; $count = count($materials); ?>
                <?php foreach ($materials as $i => $material): require __DIR__ . '/_material_row.php'; endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
<?php endif; ?>

<section class="class-settings">
    <h2><?= View::tr('Class settings') ?></h2>
    <form method="post" action="<?= $base ?>/language" class="toolbar">
        <?= Csrf::field() ?>
        <label for="class-lang"><?= View::tr('Class page & exam language') ?></label>
        <select name="lang" id="class-lang" onchange="this.form.submit()" class="toolbar-select">
            <?php foreach (I18n::available() as $language): ?>
                <option value="<?= View::e($language['code']) ?>" <?= $language['code'] === Storage::getClassLang($classSlug) ? 'selected' : '' ?>><?= View::e($language['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="small"><?= View::tr('Set') ?></button></noscript>
    </form>
</section>
