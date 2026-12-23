<p class="breadcrumbs">
    <a href="/"><?= View::e(I18n::t($lang, 'breadcrumb.classes')) ?></a>
</p>
<h1><?= View::e($free !== null ? $free['title'] : I18n::t($lang, 'free.title')) ?></h1>
<p class="empty"><?= View::e(I18n::t($lang, 'free.notice')) ?></p>

<div id="exam-app"
     data-runner-url="/assignments/code-runner?v=<?= (int)@filemtime(dirname(__DIR__) . '/runner/code_runner.html') ?>"
     data-pyodide-base="<?= View::e(Assignments::pyodideBase()) ?>"
     data-storage-key="mathub-free-<?= View::e($free !== null ? $free['id'] : '') ?>">
    <div id="exam-main"></div>
</div>

<script type="application/json" id="exam-i18n"><?= json_encode($i18n, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script type="application/json" id="free-data"><?= json_encode($free !== null ? ['title' => $free['title'], 'questions' => array_values(array_filter((array)$free['questions'], fn($q) => ($q['type'] ?? '') === 'code'))] : null, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= View::e(View::asset('/assets/vendor/codeeditor.min.js')) ?>"></script>
<script src="<?= View::e(View::asset('/assets/exam_code.js')) ?>"></script>
<script src="<?= View::e(View::asset('/assets/exam_free.js')) ?>"></script>
