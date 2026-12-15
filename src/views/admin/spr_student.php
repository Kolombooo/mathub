<p class="breadcrumbs"><a href="/admin"><?= View::tr('Classes') ?></a> / <a href="/admin/classes/<?= rawurlencode($classSlug) ?>"><?= View::e($classTitle) ?></a> / <a href="<?= $sprBase ?>"><?= View::tr('Student progress records') ?></a></p>
<div class="page-header">
    <div>
        <h1><?= View::e($student['name']) ?><?= $topic ? ', ' . View::e($topic['title']) : '' ?></h1>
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

<?php if (empty($topics)): ?>
    <p class="empty"><?= View::tr('This class has no topics yet. Add a topic first.') ?></p>
<?php elseif ($topic === null): ?>
    <p class="page-sub"><?= View::tr('Choose a topic to see the records.') ?></p>
    <ul class="manage-list">
        <?php foreach ($topics as $t): ?>
            <li>
                <span class="mat-main">
                    <a class="row-link" href="<?= $studentUrl ?>?topic=<?= rawurlencode($t['slug']) ?>"><?= View::e($t['title']) ?></a>
                    <span class="item-meta"><?= View::tr('{n} records', ['n' => $counts[$t['slug']] ?? 0]) ?></span>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php else: ?>
    <form method="get" action="<?= $studentUrl ?>" class="toolbar">
        <label for="spr-topic"><?= View::tr('Topic') ?></label>
        <select name="topic" id="spr-topic" onchange="this.form.submit()" class="toolbar-select">
            <?php foreach ($topics as $t): ?>
                <option value="<?= View::e($t['slug']) ?>" <?= $t['slug'] === $topic['slug'] ? 'selected' : '' ?>><?= View::e($t['title']) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="small"><?= View::tr('Show') ?></button></noscript>
    </form>

    <form method="post" action="<?= $studentUrl ?>/records" class="panel">
        <?= Csrf::field() ?>
        <input type="hidden" name="topic" value="<?= View::e($topic['slug']) ?>">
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
            <?php if (!empty($r['src']) && preg_match('#^([a-z0-9-]+)/([a-f0-9]{20})$#', $r['src'], $mm) && Exams::getSubmission($mm[1], $mm[2]) !== null): ?>
                <p><a href="/admin/exams/<?= rawurlencode($mm[1]) ?>/submissions/<?= $mm[2] ?>"><?= View::tr('Open the submission') ?></a></p>
            <?php endif; ?>
            <details>
                <summary><?= View::tr('Edit') ?></summary>
                <form method="post" action="<?= $recUrl ?>/edit">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="topic" value="<?= View::e($topic['slug']) ?>">
                    <textarea name="text" rows="5" required aria-label="<?= View::tr('Record text (Markdown)') ?>"><?= View::e($r['text']) ?></textarea>
                    <button type="submit" class="small"><?= View::tr('Save') ?></button>
                </form>
                <form method="post" action="<?= $recUrl ?>/delete" onsubmit="return confirm(<?= View::jsq('Delete this record?') ?>);">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="topic" value="<?= View::e($topic['slug']) ?>">
                    <button type="submit" class="danger small"><?= View::tr('Delete record') ?></button>
                </form>
            </details>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
