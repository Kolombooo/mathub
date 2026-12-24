<h1><?= View::e(I18n::t($lang, 'breadcrumb.classes')) ?></h1>
<?php if (empty($classes)): ?>
    <p class="empty"><?= View::e(I18n::t($lang, 'home.empty')) ?></p>
<?php else: ?>
    <ul class="card-list">
        <?php foreach ($classes as $class): ?>
            <li class="card">
                <a href="/class/<?= rawurlencode($class['slug']) ?>"><?= View::e($class['title']) ?></a>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<?php if (!empty($account)): ?>
    <?php
    $marked = array_values(array_filter($myAssignments, fn($a) => $a['status'] === 'marked'));
    $statusLabel = ['none' => 'Not started', 'working' => 'In progress', 'submitted' => 'Handed in', 'marked' => 'Marked'];
    ?>
    <section class="my-assignments">
        <h2><?= View::tr('My assignments') ?></h2>
        <?php if (empty($account['link'])): ?>
            <p class="empty"><?= View::tr('Your account is not linked to a student yet. Your teacher will do it; then your assignments appear here.') ?></p>
        <?php elseif (empty($myAssignments)): ?>
            <p class="empty"><?= View::tr('You have no open assignments.') ?></p>
        <?php else: ?>
            <ul class="card-list">
                <?php foreach ($myAssignments as $a): ?>
                    <li class="card">
                        <a href="/assignments/<?= rawurlencode($a['id']) ?>"><?= View::e($a['title']) ?></a>
                        <span class="empty"><?= View::tr($statusLabel[$a['status']] ?? 'Not started') ?><?= $a['dueAt'] ? ' · ' . View::tr('Due {date}', ['date' => date('j. n. Y H:i', (int)$a['dueAt'])]) : '' ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php if ($marked): ?>
    <section class="my-results">
        <h2><?= View::tr('Marked work') ?></h2>
        <table class="results-table">
            <thead><tr><th><?= View::tr('Assignment') ?></th><th><?= View::tr('Points') ?></th><th><?= View::tr('Result') ?></th></tr></thead>
            <tbody>
            <?php foreach ($marked as $a): ?>
                <tr>
                    <td><?= View::e($a['title']) ?></td>
                    <td><?= View::e(rtrim(rtrim(number_format((float)$a['score'], 2, '.', ''), '0'), '.')) ?> / <?= View::e(rtrim(rtrim(number_format((float)$a['max'], 2, '.', ''), '0'), '.')) ?></td>
                    <td><?= $a['percent'] !== null ? (int)$a['percent'] . ' %' : '–' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php endif; ?>
<?php endif; ?>

<form method="post" action="/assignments/enter" class="form-narrow code-form">
    <?= Csrf::field() ?>
    <h2><?= View::e(I18n::t($lang, 'exams.code.title')) ?></h2>
    <p class="empty"><?= View::e(I18n::t($lang, 'exams.code.hint')) ?></p>
    <?php if (!empty($codeNotice)): ?>
        <div class="flash"><?= View::e($codeNotice) ?> <a href="/account/login"><?= View::tr('Log in') ?></a></div>
    <?php endif; ?>
    <?php if (!empty($codeInfo)): ?>
        <div class="flash"><?= View::e($codeInfo) ?></div>
    <?php endif; ?>
    <?php if ($codeError): ?>
        <div class="flash flash-error"><?= View::e(I18n::t($lang, 'exams.code.wrong')) ?></div>
    <?php endif; ?>
    <label><?= View::e(I18n::t($lang, 'exams.code.label')) ?>
        <input type="text" name="code" required autocomplete="off" autocapitalize="characters">
    </label>
    <button type="submit"><?= View::e(I18n::t($lang, 'exams.code.submit')) ?></button>
</form>
