<?php require __DIR__ . '/_exam_header.php'; $examBase = '/admin/classes/' . rawurlencode($classSlug) . '/exams/' . rawurlencode($exam['id']); ?>
<div class="panel empty-state">
    <h2><?= View::tr('This exam has no questions yet') ?></h2>
    <p class="muted"><?= View::tr('Questions live in exam content, which can be reused by several exams. Start a new one for this exam, or reuse content from your library.') ?></p>

    <form method="post" action="<?= $examBase ?>/questions/create" class="empty-form">
        <?= Csrf::field() ?>
        <label><?= View::tr('Title') ?>
            <input type="text" name="title" value="<?= View::e($exam['title']) ?>" maxlength="200" required>
        </label>
        <label><?= View::tr('Exam type') ?>
            <select name="kind">
                <option value="written"><?= View::tr('Written') ?></option>
                <option value="code"><?= View::tr('Code') ?></option>
                <option value="essay"><?= View::tr('Essay') ?></option>
            </select>
        </label>
        <button type="submit"><?= View::tr('Write new questions') ?></button>
    </form>

    <?php if ($contents): ?>
    <hr>
    <form method="post" action="<?= $examBase ?>/questions/attach" class="empty-form">
        <?= Csrf::field() ?>
        <label><?= View::tr('Reuse content from the library') ?>
            <select name="content_id" required>
                <option value=""><?= View::tr('— choose —') ?></option>
                <?php foreach ($contents as $c): ?>
                    <option value="<?= View::e($c['id']) ?>"><?= View::e($c['title']) ?> <?= View::tr('({n} questions)', ['n' => count($c['questions'])]) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button type="submit" class="button-secondary"><?= View::tr('Use this content') ?></button>
    </form>
    <?php endif; ?>
</div>
