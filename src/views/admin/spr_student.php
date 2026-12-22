<p class="breadcrumbs"><a href="/admin"><?= View::tr('Classes') ?></a> / <a href="/admin/classes/<?= rawurlencode($classSlug) ?>"><?= View::e($classTitle) ?></a> / <a href="<?= $sprBase ?>"><?= View::tr('Student progress records') ?></a></p>
<div class="page-header">
    <div>
        <h1><?= View::e($student['name']) ?></h1>
    </div>
    <div class="page-actions">
        <details class="menu">
            <summary aria-label="<?= View::tr('Student actions') ?>"><?= AdminNav::icon('more_vert') ?></summary>
            <div class="menu-panel">
                <form method="post" action="<?= $studentUrl ?>/rename">
                    <?= Csrf::field() ?>
                    <input type="text" name="name" value="<?= View::e($student['name']) ?>" required aria-label="<?= View::tr('Student name') ?>">
                    <button type="submit" class="small"><?= View::tr('Rename') ?></button>
                </form>
                <hr>
                <form method="post" action="<?= $studentUrl ?>/delete" onsubmit="return confirm(<?= View::jsq('Delete this student and all their records?') ?>);">
                    <?= Csrf::field() ?>
                    <button type="submit" class="danger small"><?= View::tr('Delete student') ?></button>
                </form>
            </div>
        </details>
    </div>
</div>

<form method="post" action="<?= $studentUrl ?>/records" class="panel">
    <?= Csrf::field() ?>
    <label><?= View::tr('New record (Markdown)') ?>
        <textarea name="text" rows="4" required></textarea>
    </label>
    <button type="submit"><?= View::tr('Add record') ?></button>
</form>

<?php if (empty($records)): ?>
    <p class="empty"><?= View::tr('No records yet.') ?></p>
<?php endif; ?>
<?php foreach ($records as $r): $recUrl = $studentUrl . '/records/' . rawurlencode($r['id']); ?>
    <section class="panel">
        <p class="item-meta"><time datetime="<?= date('c', $r['ts']) ?>"><?= View::e(date('Y-m-d H:i', $r['ts'])) ?></time></p>
        <div class="prose"><?= Markdown::toHtml($r['text']) ?></div>
        <details>
            <summary><?= View::tr('Edit') ?></summary>
            <form method="post" action="<?= $recUrl ?>/edit">
                <?= Csrf::field() ?>
                <textarea name="text" rows="5" required aria-label="<?= View::tr('Record text (Markdown)') ?>"><?= View::e($r['text']) ?></textarea>
                <button type="submit" class="small"><?= View::tr('Save') ?></button>
            </form>
            <form method="post" action="<?= $recUrl ?>/delete" onsubmit="return confirm(<?= View::jsq('Delete this record?') ?>);">
                <?= Csrf::field() ?>
                <button type="submit" class="danger small"><?= View::tr('Delete record') ?></button>
            </form>
        </details>
    </section>
<?php endforeach; ?>
