<p class="breadcrumbs">
    <a href="/"><?= View::e(I18n::t($lang, 'breadcrumb.classes')) ?></a>
</p>
<h1><?= View::e($assignment['title']) ?></h1>

<div id="exam-app"
     data-start-url="/assignments/<?= rawurlencode($assignment['id']) ?>/start"
     data-time-url="/assignments/<?= rawurlencode($assignment['id']) ?>/time/"
     data-file-url="/assignments/<?= rawurlencode($assignment['id']) ?>/file/"
     data-submit-url="/assignments/<?= rawurlencode($assignment['id']) ?>/submit/"
     data-storage-key="mathub-exam-<?= View::e($assignment['id']) ?>"
     data-save-url="/assignments/<?= rawurlencode($assignment['id']) ?>/save/"
     data-runner-url="/assignments/code-runner?v=<?= (int)@filemtime(dirname(__DIR__) . '/runner/code_runner.html') ?>"
     data-pyodide-base="<?= View::e(Assignments::pyodideBase()) ?>"
     data-event-url="/assignments/<?= rawurlencode($assignment['id']) ?>/event/"
     data-settings="<?= View::e(json_encode(Assignments::settingsOf($assignment))) ?>"
     data-csrf="<?= View::e(Csrf::token()) ?>">

    <?php
    $examSettings = Assignments::settingsOf($assignment);
    $examKind = $assignment['kind'] ?? 'written';
    $examType = Assignments::typeOf($assignment);
    $itemCount = count((array)($assignment['questions'] ?? []));
    ?>
    <form id="exam-start" class="exam-start">
        <div class="exam-start-main">
            <p class="empty"><?= View::e(I18n::t($lang, 'exam.intro')) ?></p>
            <?php if ($examType !== 'exam'): ?>
            <p class="empty"><?= View::e(I18n::t($lang, 'exam.intro_return')) ?></p>
            <?php endif; ?>
            <?php $roster = Assignments::rosterOf($assignment); ?>
            <?php if ($roster !== null && !empty($accountMember)): ?>
            <input type="hidden" name="student_id" value="<?= View::e($accountMember['id']) ?>">
            <p><?= View::tr('Signed in as {name}', ['name' => $accountMember['name']]) ?></p>
            <?php elseif ($roster !== null): ?>
            <label><?= View::e(I18n::t($lang, 'exam.student')) ?>
                <select name="student_id" required>
                    <option value=""><?= View::e(I18n::t($lang, 'exam.choose_student')) ?></option>
                    <?php foreach ($roster['students'] as $member): ?>
                        <option value="<?= View::e($member['id']) ?>"<?= (!empty($accountMember) && $accountMember['id'] === $member['id']) ? ' selected' : '' ?>><?= View::e($member['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php elseif (!empty($accountName)): ?>
            <p><?= View::tr('Signed in as {name}', ['name' => $accountName]) ?></p>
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
                <?php if ($examType === 'homework' && !empty($assignment['dueAt'])): ?>
                    <dt><?= View::e(I18n::t($lang, 'exam.info_due')) ?></dt>
                    <dd data-due="<?= (int)$assignment['dueAt'] ?>"><?= View::e(date('j. n. Y H:i', (int)$assignment['dueAt'])) ?></dd>
                <?php elseif ($examType === 'exam'): ?>
                <dt><?= View::e(I18n::t($lang, 'exam.info_time')) ?></dt>
                <dd><?= $examSettings['timeLimitMin'] > 0
                    ? View::e(str_replace('{n}', (string)(int)$examSettings['timeLimitMin'], I18n::t($lang, 'exam.info_time_value')))
                    : View::e(I18n::t($lang, 'exam.info_no_limit')) ?></dd>
                <?php else: ?>
                <dt><?= View::e(I18n::t($lang, 'exam.info_time')) ?></dt>
                <dd><?= View::e(I18n::t($lang, 'exam.info_no_limit')) ?></dd>
                <?php endif; ?>
                <?php if (count((array)($assignment['variantKeys'] ?? [])) > 1): ?>
                    <dt><?= View::e(I18n::t($lang, 'exam.info_variant')) ?></dt>
                    <dd><?= View::e((string)($assignment['variant'] ?? 'A')) ?></dd>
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
<?php if (array_filter((array)($assignment['questions'] ?? []), fn($q) => ($q['type'] ?? '') === 'draw')): ?>
<script src="<?= View::e(View::asset('/assets/vendor/fabric.min.js')) ?>"></script>
<?php endif; ?>
<?php if (($assignment['kind'] ?? 'written') === 'essay'): ?>
<script src="<?= View::e(View::asset('/assets/exam_essay.js')) ?>"></script>
<?php endif; ?>
<?php if (($assignment['kind'] ?? 'written') === 'code'): ?>
<script src="<?= View::e(View::asset('/assets/vendor/codeeditor.min.js')) ?>"></script>
<script src="<?= View::e(View::asset('/assets/exam_code.js')) ?>"></script>
<?php endif; ?>
<script src="<?= View::e(View::asset('/assets/exam.js')) ?>"></script>
<script src="<?= View::e(View::asset('/assets/exam_guard.js')) ?>"></script>
