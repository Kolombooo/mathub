
<div class="page-header">
    <div>
        <h1><?= View::tr('Exams') ?></h1>
        <p class="page-sub"><?= View::tr('Exams are not tied to any class or lesson: students just enter the code. Open one to set it up, edit its questions or review results.') ?></p>
    </div>
    <a href="#new-exam" class="button" data-open-new><?= View::tr('New exam') ?></a>
</div>

<section class="panel new-exam" id="new-exam"<?= $openNew ? '' : ' hidden' ?> aria-labelledby="new-exam-h">
    <h2 id="new-exam-h"><?= View::tr('New exam') ?></h2>
    <form method="post" action="/admin/exams" class="new-exam-form">
        <?= Csrf::field() ?>
        <label><?= View::tr('Title') ?>
            <input type="text" name="title" required>
        </label>
        <label><?= View::tr('Exam language') ?>
            <select name="lang">
                <?php foreach ($languages as $language): ?>
                    <option value="<?= View::e($language['code']) ?>" <?= $language['code'] === I18n::defaultLang() ? 'selected' : '' ?>><?= View::e($language['name']) ?></option>
                <?php endforeach; ?>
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
        <?php $roster = null; require __DIR__ . '/_exam_roster.php'; ?>
        <div class="form-actions">
            <button type="submit"><?= View::tr('Create exam') ?></button>
        </div>
    </form>
</section>
<script>
(function () {
    var open = document.querySelector('[data-open-new]'), box = document.getElementById('new-exam');
    if (open) { open.addEventListener('click', function (e) { e.preventDefault(); box.hidden = !box.hidden; if (box.hidden) { return; } box.scrollIntoView({ block: 'nearest' }); box.querySelector('input[name=title]').focus(); }); }
})();
</script>

<?php if (!$rows): ?>
    <p class="empty"><?= View::tr('No exams yet.') ?></p>
<?php else: ?>
    <ul class="manage-list exam-list">
        <?php foreach ($rows as $e):
            $examBase = '/admin/exams/' . rawurlencode($e['id']);
            $st = $e['stats'];
            $codes = $e['codes'] ? implode(' · ', array_map(fn($k, $c) => count($e['codes']) > 1 ? $k . ': ' . $c : $c, array_keys($e['codes']), $e['codes'])) : '';
        ?>
            <li>
                <span class="exam-main">
                    <a class="row-link" href="<?= $examBase ?>"><?= View::e($e['title']) ?></a>
                    <span class="badge <?= !empty($e['published']) ? 'badge-ok' : '' ?>"><?= !empty($e['published']) ? View::tr('Published') : View::tr('Draft') ?></span>
                    <span class="item-meta">
                        <?php if ($codes !== ''): ?><?= View::tr('code') ?> <strong><?= View::e($codes) ?></strong><?php endif; ?>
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
