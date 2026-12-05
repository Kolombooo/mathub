<?php
$shown = array_values(array_filter($rows, fn($e) => $filter === '' || $e['classSlug'] === $filter));
$kindLabel = ['written' => 'Written', 'code' => 'Code', 'essay' => 'Essay'];
$classTitleOf = [];
foreach ($classes as $c) { $classTitleOf[$c['slug']] = $c['title']; }
$canCreate = !empty($classes);
?>
<div class="page-header">
    <div>
        <h1><?= View::tr('Exams') ?></h1>
        <p class="page-sub"><?= View::tr('Every exam across your classes. Open one to set it up, edit its questions or review results.') ?></p>
    </div>
    <?php if ($canCreate): ?><a href="#new-exam" class="button" data-open-new><?= View::tr('New exam') ?></a><?php endif; ?>
</div>

<?php if ($canCreate): ?>
<section class="panel new-exam" id="new-exam"<?= $openNew ? '' : ' hidden' ?> aria-labelledby="new-exam-h">
    <h2 id="new-exam-h"><?= View::tr('New exam') ?></h2>
    <form method="post" action="/admin/exams" class="new-exam-form">
        <?= Csrf::field() ?>
        <label><?= View::tr('Title') ?>
            <input type="text" name="title" required>
        </label>
        <label><?= View::tr('Class') ?>
            <select name="class" id="ne-class" required>
                <?php foreach ($classes as $c): ?>
                    <option value="<?= View::e($c['slug']) ?>" <?= $c['slug'] === $filter ? 'selected' : '' ?>><?= View::e($c['title']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><?= View::tr('Lesson') ?>
            <select name="lesson" id="ne-lesson" required>
                <?php foreach ($lessons as $slug => $list): foreach ($list as $l): ?>
                    <option value="<?= View::e($l['value']) ?>" data-class="<?= View::e($slug) ?>" <?= $l['value'] === $preselect && ($filter === '' || $filter === $slug) ? 'selected' : '' ?>><?= View::e($l['topic'] . ' › ' . $l['title']) ?></option>
                <?php endforeach; endforeach; ?>
            </select>
        </label>
        <label><?= View::tr('Exam content') ?>
            <select name="content_id">
                <option value=""><?= View::tr('— choose later —') ?></option>
                <?php foreach ($contents as $c): ?>
                    <option value="<?= View::e($c['id']) ?>"><?= View::e($c['title']) ?> <?= View::tr('({n} questions)', ['n' => count($c['questions'])]) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <p class="muted new-exam-none" id="ne-none" hidden><?= View::tr('This class has no lessons yet. Create a lesson (material) in a topic first.') ?></p>
        <div class="form-actions">
            <button type="submit" id="ne-submit"><?= View::tr('Create exam') ?></button>
        </div>
    </form>
</section>
<script>
(function () {
    var cls = document.getElementById('ne-class'), les = document.getElementById('ne-lesson'),
        none = document.getElementById('ne-none'), sub = document.getElementById('ne-submit'),
        box = document.getElementById('new-exam');
    function sync() {
        var any = false, keep = les.selectedOptions[0] && les.selectedOptions[0].dataset.class === cls.value;
        Array.prototype.forEach.call(les.options, function (o) {
            var on = o.dataset.class === cls.value;
            o.hidden = !on; o.disabled = !on;
            if (on && !any && !keep) { o.selected = true; keep = true; }
            any = any || on;
        });
        if (!any) { les.selectedIndex = -1; }
        none.hidden = any; sub.disabled = !any; les.disabled = !any;
    }
    cls.addEventListener('change', sync);
    sync();
    var open = document.querySelector('[data-open-new]');
    if (open) { open.addEventListener('click', function (e) { e.preventDefault(); box.hidden = !box.hidden; if (box.hidden) { return; } box.scrollIntoView({ block: 'nearest' }); box.querySelector('input[name=title]').focus(); }); }
})();
</script>
<?php endif; ?>

<?php if (count($classes) > 1): ?>
<nav class="filter-chips" aria-label="<?= View::tr('Filter by class') ?>">
    <a href="/admin/exams" class="chip<?= $filter === '' ? ' is-active' : '' ?>"<?= $filter === '' ? ' aria-current="true"' : '' ?>><?= View::tr('All classes') ?></a>
    <?php foreach ($classes as $c): ?>
        <a href="/admin/exams?class=<?= rawurlencode($c['slug']) ?>" class="chip<?= $filter === $c['slug'] ? ' is-active' : '' ?>"<?= $filter === $c['slug'] ? ' aria-current="true"' : '' ?>><?= View::e($c['title']) ?></a>
    <?php endforeach; ?>
</nav>
<?php endif; ?>

<?php if (!$canCreate): ?>
    <p class="empty"><?= View::tr('No classes yet.') ?> <a href="/admin"><?= View::tr('Add a class first.') ?></a></p>
<?php elseif (!$shown): ?>
    <p class="empty"><?= View::tr('No exams yet.') ?></p>
<?php else: ?>
    <ul class="manage-list exam-list">
        <?php foreach ($shown as $e):
            $examBase = '/admin/classes/' . rawurlencode($e['classSlug']) . '/exams/' . rawurlencode($e['id']);
            $st = $e['stats'];
            $lessonTitle = (!empty($e['topic']) && !empty($e['material']) && Storage::materialExists($e['classSlug'], $e['topic'], $e['material']))
                ? Storage::getMaterialTitle($e['classSlug'], $e['topic'], $e['material']) : null;
            $codes = $e['codes'] ? implode(' · ', array_map(fn($k, $c) => count($e['codes']) > 1 ? $k . ': ' . $c : $c, array_keys($e['codes']), $e['codes'])) : '';
        ?>
            <li>
                <span class="exam-main">
                    <a class="row-link" href="<?= $examBase ?>"><?= View::e($e['title']) ?></a>
                    <span class="badge <?= !empty($e['published']) ? 'badge-ok' : '' ?>"><?= !empty($e['published']) ? View::tr('Published') : View::tr('Draft') ?></span>
                    <span class="item-meta">
                        <?= $filter === '' ? View::e($e['classTitle']) . ' &middot; ' : '' ?><?= $lessonTitle !== null ? View::e($lessonTitle) : View::tr('no lesson') ?>
                        <?php if ($codes !== ''): ?>&middot; <?= View::tr('code') ?> <strong><?= View::e($codes) ?></strong><?php endif; ?>
                        <?php if (empty($e['contentId'])): ?>&middot; <?= View::tr('no questions yet') ?><?php endif; ?>
                    </span>
                </span>
                <span class="actions">
                    <a href="<?= $examBase ?>/submissions" class="results-link">
                        <?php if ($st['toMark']): ?><span class="badge badge-warn"><?= View::tr('{n} to mark', ['n' => $st['toMark']]) ?></span><?php endif; ?>
                        <?php if ($st['working']): ?><span class="badge badge-blue"><?= View::tr('{n} working', ['n' => $st['working']]) ?></span><?php endif; ?>
                        <span class="results-count"><?= $st['total'] ? View::tr('{n} submissions', ['n' => $st['total']]) : View::tr('No submissions') ?></span>
                    </a>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
