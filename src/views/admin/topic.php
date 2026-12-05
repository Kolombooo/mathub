<p class="breadcrumbs">
    <a href="/admin"><?= View::tr('Classes') ?></a> &rsaquo;
    <a href="/admin/classes/<?= rawurlencode($classSlug) ?>"><?= View::e($classTitle) ?></a>
</p>
<div class="page-header">
    <div>
        <h1><?= View::e($topicTitle) ?></h1>
        <p class="page-sub"><?= View::tr('Materials and files') ?></p>
    </div>
    <div class="page-actions">
        <a href="/admin/classes/<?= rawurlencode($classSlug) ?>/topics/<?= rawurlencode($topicSlug) ?>/materials/new" class="button"><?= View::tr('+ New material') ?></a>
    </div>
</div>

<form method="post" action="/admin/classes/<?= rawurlencode($classSlug) ?>/topics/<?= rawurlencode($topicSlug) ?>/language" class="toolbar toolbar-quiet">
    <?= Csrf::field() ?>
    <label for="topic-lang"><?= View::tr('Content language') ?></label>
    <select name="lang" id="topic-lang" onchange="this.form.submit()" class="toolbar-select">
        <?php foreach ($languages as $language): ?>
            <option value="<?= View::e($language['code']) ?>" <?= $language['code'] === $topicLang ? 'selected' : '' ?>><?= View::e($language['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <noscript><button type="submit"><?= View::tr('Set') ?></button></noscript>
</form>

<?php if (empty($materials)): ?>
    <p class="empty"><?= View::tr('No materials yet.') ?></p>
<?php else: ?>
    <ul class="manage-list material-list">
        <?php $count = count($materials); ?>
        <?php foreach ($materials as $i => $material): require __DIR__ . '/_material_row.php'; endforeach; ?>
    </ul>
<?php endif; ?>

<div class="section-title"><h2><?= View::tr('Files') ?></h2></div>
<form method="post" action="/admin/classes/<?= rawurlencode($classSlug) ?>/topics/<?= rawurlencode($topicSlug) ?>/uploads" enctype="multipart/form-data" class="toolbar">
    <?= Csrf::field() ?>
    <input type="file" name="file" required class="toolbar-file">
    <button type="submit"><?= View::tr('Upload') ?></button>
</form>

<?php if (empty($uploads)): ?>
    <p class="empty"><?= View::tr('No files uploaded yet.') ?></p>
<?php else: ?>
    <ul class="manage-list">
        <?php foreach ($uploads as $upload): ?>
            <li>
                <a href="<?= View::e($upload['url']) ?>" target="_blank"><?= View::e($upload['filename']) ?></a>
                <span class="item-meta"><?= View::e(View::fileSize($upload['size'])) ?></span>
                <span class="actions">
                    <button type="button" class="copy-url button-secondary small" data-url="<?= View::e($upload['url']) ?>"><?= View::tr('Copy URL') ?></button>
                    <form method="post" action="/admin/classes/<?= rawurlencode($classSlug) ?>/topics/<?= rawurlencode($topicSlug) ?>/uploads/<?= rawurlencode($upload['filename']) ?>/delete" class="inline-form" onsubmit="return confirm(<?= View::jsq('Delete this file?') ?>);">
                        <?= Csrf::field() ?>
                        <button type="submit" class="danger small"><?= View::tr('Delete') ?></button>
                    </form>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<script type="application/json" id="admin-i18n"><?= json_encode(I18n::group(I18n::defaultLang(), 'admin_js.'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= View::e(View::asset('/assets/admin.js')) ?>"></script>
