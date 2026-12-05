<?php
$cb = '/admin/exam-contents/' . rawurlencode($content['id']);
$ctx = !empty($examCtx);
$editUrl = $ctx ? $examCtx['url'] : $cb;                 // where variant tabs and form actions point
$retField = $ctx ? '<input type="hidden" name="return" value="' . View::e($examCtx['url']) . '">' : '';
$vq = '?v=' . rawurlencode($variant);
$keys = Exams::variantKeys($content);
$isCode = $content['kind'] === 'code';
$isEssay = $content['kind'] === 'essay';
$kindLabel = ['written' => 'Written', 'code' => 'Code', 'essay' => 'Essay'][$content['kind']];
?>
<?php if ($ctx): ?>
    <?php $classSlug = $examCtx['classSlug']; $classTitle = $examCtx['classTitle']; $exam = $examCtx['exam']; $tab = 'questions'; require __DIR__ . '/_exam_header.php'; ?>
<?php else: ?>
    <p class="breadcrumbs">
        <a href="/admin/exam-contents"><?= View::tr('Exam content library') ?></a>
    </p>
    <div class="page-header">
        <div><h1><?= View::tr('Edit exam content') ?></h1></div>
        <span class="badge <?= $isCode ? 'badge-blue' : '' ?>"><?= View::tr($kindLabel) ?></span>
    </div>
<?php endif; ?>

<?php if ($usedBy && !($ctx && count($usedBy) === 1)): ?>
    <p class="notice notice-box"><?= View::tr('Used by:') ?>
        <?php foreach ($usedBy as $i => $e): ?>
            <?= $i ? ', ' : '' ?><a href="/admin/classes/<?= rawurlencode($e['classSlug']) ?>/exams/<?= rawurlencode($e['id']) ?>"><?= View::e($e['title']) ?></a>
        <?php endforeach; ?>.
        <?= View::tr('Changes apply to all of them. Removing or retyping a question that already has student answers makes those answers unmatched, so prefer adding questions or fixing wording once students have submitted.') ?>
    </p>
<?php elseif ($usedBy): ?>
    <p class="notice notice-box"><?= View::tr('These questions are reusable exam content. Removing or retyping a question that already has student answers makes those answers unmatched, so prefer adding questions or fixing wording once students have submitted.') ?></p>
<?php endif; ?>

<div class="editor-bar" role="toolbar" aria-label="<?= View::tr('Edit exam content') ?>">
    <button type="submit" form="exam-form" class="editor-save"><?= View::tr('Save questions') ?></button>
    <span class="editor-bar-meta">
        <?= View::e($content['title']) ?> &middot; <?= View::tr($kindLabel) ?>
    </span>
    <span class="toolbar-spacer"></span>
    <details class="menu editor-menu">
        <summary aria-label="<?= View::tr('More actions') ?>" title="<?= View::tr('More actions') ?>"><?= AdminNav::icon('more_vert') ?></summary>
        <div class="menu-panel menu-list">
            <a href="<?= $cb ?>/variants/export<?= $vq ?>"><?= View::tr('Export variant {v} as JSON', ['v' => $variant]) ?></a>
            <button type="button" class="menu-item" id="import-open"><?= View::tr('Import questions from JSON into variant {v}', ['v' => $variant]) ?></button>
            <button type="button" class="menu-item" id="copy-open"><?= View::tr('Duplicate') ?></button>
            <?php if (count($keys) > 1): ?>
            <hr>
            <form method="post" action="<?= $cb ?>/variants/delete<?= $vq ?>" onsubmit="return confirm(<?= View::jsq('Delete this variant?') ?>);">
                <?= Csrf::field() ?><?= $retField ?>
                <button type="submit" class="danger small"><?= View::tr('Delete variant {v}', ['v' => $variant]) ?></button>
            </form>
            <?php endif; ?>
            <?php if (!$ctx): ?>
            <hr>
            <form method="post" action="<?= $cb ?>/delete" onsubmit="return confirm(<?= View::jsq('Delete this exam content?') ?>);">
                <?= Csrf::field() ?>
                <button type="submit" class="danger small" <?= $usedBy ? 'disabled title="' . View::tr('Used by an exam') . '"' : '' ?>><?= View::tr('Delete exam content') ?></button>
            </form>
            <?php endif; ?>
        </div>
    </details>
</div>

<form method="post" action="<?= $cb ?>/save<?= $vq ?>" id="exam-form" class="editor-form">
    <?= Csrf::field() ?><?= $retField ?>
    <input type="hidden" name="variant" value="<?= View::e($variant) ?>">
    <label><?= View::tr('Title') ?>
        <input type="text" name="title" value="<?= View::e($content['title']) ?>" required>
    </label>

    <nav class="variant-tabs" aria-label="<?= View::tr('Variants') ?>">
        <?php foreach ($keys as $k): ?>
            <a href="<?= $editUrl ?>?v=<?= $k ?>" class="variant-tab<?= $k === $variant ? ' is-active' : '' ?>" <?= $k === $variant ? 'aria-current="page"' : '' ?>><?= View::tr('Variant') ?> <?= $k ?></a>
        <?php endforeach; ?>
        <?php if (count($keys) < 26): ?>
            <button type="button" class="variant-tab variant-add" id="variant-open" title="<?= View::tr('Add variant') ?>" aria-label="<?= View::tr('Add variant') ?>">+</button>
        <?php endif; ?>
    </nav>

    <h2 class="editor-h"><?= View::tr($isCode ? 'Assignments' : ($isEssay ? 'Essay' : 'Questions')) ?></h2>
    <div class="editor-grid">
        <nav id="q-outline" class="q-outline" aria-label="<?= View::tr('Question outline') ?>"></nav>
        <div class="editor-main">
            <div id="questions"></div>
            <div class="builder-add">
                <?php if ($isCode || $isEssay): ?>
                    <input type="hidden" id="add-type" value="<?= $isCode ? 'code' : 'essay' ?>">
                    <button type="button" id="add-question"<?= $isEssay ? ' data-single="1"' : '' ?>><?= View::tr($isCode ? '+ Add assignment' : '+ Add essay') ?></button>
                <?php else: ?>
                <select id="add-type" aria-label="<?= View::tr('Question type') ?>">
                    <option value="radio"><?= View::tr('Radio (one choice)') ?></option>
                    <option value="checkbox"><?= View::tr('Checkbox (multiple choice)') ?></option>
                    <option value="select"><?= View::tr('Select (dropdown)') ?></option>
                    <option value="short_text"><?= View::tr('Short text') ?></option>
                    <option value="number"><?= View::tr('Number') ?></option>
                    <option value="long_text"><?= View::tr('Long text') ?></option>
                    <option value="match"><?= View::tr('Connect A to B') ?></option>
                    <option value="draw"><?= View::tr('Draw') ?></option>
                </select>
                <button type="button" id="add-question"><?= View::tr('+ Add question') ?></button>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <input type="hidden" name="questions" id="questions-json">
</form>

<dialog id="copy-dialog" class="copy-dialog">
    <form method="post" action="<?= $cb ?>/duplicate">
        <?= Csrf::field() ?>
        <label><?= View::tr('Name of the copy') ?>
            <input type="text" name="title" value="<?= View::e($content['title'] . ' (copy)') ?>" maxlength="200" required>
        </label>
        <div class="modal-actions">
            <button type="button" class="button-secondary" id="copy-cancel"><?= View::tr('Cancel') ?></button>
            <button type="submit"><?= View::tr('Create copy') ?></button>
        </div>
    </form>
</dialog>
<dialog id="variant-dialog" class="copy-dialog">
    <form method="post" action="<?= $cb ?>/variants/add">
        <?= Csrf::field() ?>
        <?php if (!empty($examCtx)): ?><input type="hidden" name="return" value="<?= View::e($examCtx['url']) ?>"><?php endif; ?>
        <label><?= View::tr('New variant') ?>
            <select name="copy_from">
                <option value=""><?= View::tr('Start from scratch') ?></option>
                <?php foreach ($keys as $k): ?>
                    <option value="<?= $k ?>" <?= $k === 'A' || $k === $keys[0] ? 'selected' : '' ?>><?= View::tr('Duplicate variant {v}', ['v' => $k]) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="modal-actions">
            <button type="button" class="button-secondary" id="variant-cancel"><?= View::tr('Cancel') ?></button>
            <button type="submit"><?= View::tr('Add variant') ?></button>
        </div>
    </form>
</dialog>
<dialog id="import-dialog" class="copy-dialog">
    <form method="post" action="<?= $cb ?>/variants/import<?= $vq ?>" enctype="multipart/form-data">
        <?= Csrf::field() ?>
        <?php if (!empty($examCtx)): ?><input type="hidden" name="return" value="<?= View::e($examCtx['url']) ?>"><?php endif; ?>
        <label><?= View::tr('JSON file') ?>
            <input type="file" name="file" accept="application/json,.json" required>
        </label>
        <label><?= View::tr('Mode') ?>
            <select name="mode">
                <option value="replace"><?= View::tr('Replace the questions of variant {v}', ['v' => $variant]) ?></option>
                <option value="append"><?= View::tr('Append to variant {v}', ['v' => $variant]) ?></option>
            </select>
        </label>
        <div class="modal-actions">
            <button type="button" class="button-secondary" id="import-cancel"><?= View::tr('Cancel') ?></button>
            <button type="submit"><?= View::tr('Import') ?></button>
        </div>
    </form>
</dialog>
<script>
(function () {
    document.querySelectorAll('.editor-menu .menu-item').forEach(function (b) {
        b.addEventListener('click', function () { b.closest('details').open = false; });
    });
    [['variant', 'variant-dialog'], ['import', 'import-dialog']].forEach(function (p) {
        var dlg = document.getElementById(p[1]), open = document.getElementById(p[0] + '-open');
        if (!open) return;
        open.addEventListener('click', function () { dlg.showModal(); });
        document.getElementById(p[0] + '-cancel').addEventListener('click', function () { dlg.close(); });
        dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
    });
    var d = document.getElementById('copy-dialog');
    document.getElementById('copy-open').addEventListener('click', function () {
        d.showModal();
        var i = d.querySelector('input[name=title]');
        i.focus(); i.select();
    });
    document.getElementById('copy-cancel').addEventListener('click', function () { d.close(); });
    d.addEventListener('click', function (e) { if (e.target === d) d.close(); });
})();
</script>

<script type="application/json" id="exam-data"><?= json_encode($questions, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script type="application/json" id="builder-i18n"><?= json_encode(I18n::group(I18n::defaultLang(), 'builder.'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php if ($content['kind'] === 'code'): ?>
<script src="<?= View::e(View::asset('/assets/vendor/codeeditor.min.js')) ?>"></script>
<?php endif; ?>
<script src="<?= View::e(View::asset('/assets/exam_builder.js')) ?>"></script>
