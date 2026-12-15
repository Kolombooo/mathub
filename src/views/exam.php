<p class="breadcrumbs">
    <a href="/"><?= View::e(I18n::t($lang, 'breadcrumb.classes')) ?></a>
</p>
<h1><?= View::e($exam['title']) ?></h1>

<div id="exam-app"
     data-start-url="/exams/<?= rawurlencode($exam['id']) ?>/start"
     data-submit-url="/exams/<?= rawurlencode($exam['id']) ?>/submit/"
     data-storage-key="mathub-exam-<?= View::e($exam['id']) ?>"
     data-save-url="/exams/<?= rawurlencode($exam['id']) ?>/save/"
     data-runner-url="/exams/code-runner?v=<?= (int)@filemtime(dirname(__DIR__) . '/runner/code_runner.html') ?>"
     data-pyodide-base="<?= View::e(Exams::pyodideBase()) ?>"
     data-event-url="/exams/<?= rawurlencode($exam['id']) ?>/event/"
     data-settings="<?= View::e(json_encode(Exams::settingsOf($exam))) ?>"
     data-csrf="<?= View::e(Csrf::token()) ?>">

    <?php
    $examSettings = Exams::settingsOf($exam);
    $examKind = $exam['kind'] ?? 'written';
    $itemCount = count((array)($exam['questions'] ?? []));
    ?>
    <form id="exam-start" class="exam-start">
        <div class="exam-start-main">
            <p class="empty"><?= View::e(I18n::t($lang, 'exam.intro')) ?></p>
            <?php $roster = Exams::rosterOf($exam); ?>
            <?php if ($roster !== null): ?>
            <label><?= View::e(I18n::t($lang, 'exam.student')) ?>
                <select name="student_id" required>
                    <option value=""><?= View::e(I18n::t($lang, 'exam.choose_student')) ?></option>
                    <?php foreach ($roster['students'] as $member): ?>
                        <option value="<?= View::e($member['id']) ?>"><?= View::e($member['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php else: ?>
            <label><?= View::e(I18n::t($lang, 'exam.first_name')) ?>
                <input type="text" name="first_name" required maxlength="80" autocomplete="off">
            </label>
            <label><?= View::e(I18n::t($lang, 'exam.last_name')) ?>
                <input type="text" name="last_name" required maxlength="80" autocomplete="off">
            </label>
            <?php endif; ?>
            <div class="flash flash-error" id="exam-start-error" hidden></div>
            <button type="submit"><?= View::e(I18n::t($lang, 'exam.start')) ?></button>
        </div>
        <aside class="exam-info" aria-label="<?= View::e(I18n::t($lang, 'exam.info_title')) ?>">
            <h2><?= View::e(I18n::t($lang, 'exam.info_title')) ?></h2>
            <dl>
                <dt><?= View::e(I18n::t($lang, 'exam.info_time')) ?></dt>
                <dd><?= $examSettings['timeLimitMin'] > 0
                    ? View::e(str_replace('{n}', (string)(int)$examSettings['timeLimitMin'], I18n::t($lang, 'exam.info_time_value')))
                    : View::e(I18n::t($lang, 'exam.info_no_limit')) ?></dd>
                <?php if (count((array)($exam['variantKeys'] ?? [])) > 1): ?>
                    <dt><?= View::e(I18n::t($lang, 'exam.info_variant')) ?></dt>
                    <dd><?= View::e((string)($exam['variant'] ?? 'A')) ?></dd>
                <?php endif; ?>
                <?php if ($examKind !== 'essay'): ?>
                    <dt><?= View::e(I18n::t($lang, $examKind === 'code' ? 'exam.info_assignments' : 'exam.info_questions')) ?></dt>
                    <dd><?= $itemCount ?></dd>
                <?php endif; ?>
            </dl>
            <?php if ($examSettings['monitor']): ?>
                <p class="notice"><?= View::e(I18n::t($lang, 'exam.monitor_notice')) ?></p>
            <?php endif; ?>
        </aside>
    </form>

    <div id="exam-main" hidden></div>
</div>

<script type="application/json" id="exam-i18n"><?= json_encode($i18n, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php /* The 300 KB drawing library is only needed when the exam has a drawing question. */ ?>
<?php if (array_filter((array)($exam['questions'] ?? []), fn($q) => ($q['type'] ?? '') === 'draw')): ?>
<script src="<?= View::e(View::asset('/assets/vendor/fabric.min.js')) ?>"></script>
<?php endif; ?>
<?php if (($exam['kind'] ?? 'written') === 'essay'): ?>
<script src="<?= View::e(View::asset('/assets/exam_essay.js')) ?>"></script>
<?php endif; ?>
<?php if (($exam['kind'] ?? 'written') === 'code'): ?>
<script src="<?= View::e(View::asset('/assets/vendor/codeeditor.min.js')) ?>"></script>
<script src="<?= View::e(View::asset('/assets/exam_code.js')) ?>"></script>
<?php endif; ?>
<script src="<?= View::e(View::asset('/assets/exam.js')) ?>"></script>
<script src="<?= View::e(View::asset('/assets/exam_guard.js')) ?>"></script>
