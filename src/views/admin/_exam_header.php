<?php
// Shared head of the three exam tabs. Expects $classSlug, $classTitle, $exam and $tab (setup|questions|results).
$_base = '/admin/classes/' . rawurlencode($classSlug);
$_examBase = $_base . '/exams/' . rawurlencode($exam['id']);
$_stats = Exams::submissionStats($classSlug, $exam['id']);
$_qCount = count($exam['questions']);
?>
<p class="breadcrumbs">
    <a href="/admin/exams"><?= View::tr('Exams') ?></a> &rsaquo;
    <a href="/admin/exams?class=<?= rawurlencode($classSlug) ?>"><?= View::e($classTitle) ?></a>
</p>
<div class="page-header exam-head">
    <div>
        <h1><?= View::e($exam['title']) ?></h1>
    </div>
    <span class="badge <?= !empty($exam['published']) ? 'badge-ok' : '' ?>"><?= !empty($exam['published']) ? View::tr('Published') : View::tr('Draft') ?></span>
</div>
<nav class="tabs exam-tabs" aria-label="<?= View::tr('Exam sections') ?>">
    <a href="<?= $_examBase ?>" class="<?= $tab === 'setup' ? 'active' : '' ?>"<?= $tab === 'setup' ? ' aria-current="page"' : '' ?>><?= View::tr('Setup') ?></a>
    <a href="<?= $_examBase ?>/questions" class="<?= $tab === 'questions' ? 'active' : '' ?>"<?= $tab === 'questions' ? ' aria-current="page"' : '' ?>><?= View::tr('Questions') ?><?php if ($_qCount): ?> <span class="tab-count"><?= $_qCount ?></span><?php endif; ?></a>
    <a href="<?= $_examBase ?>/submissions" class="<?= $tab === 'results' ? 'active' : '' ?>"<?= $tab === 'results' ? ' aria-current="page"' : '' ?>><?= View::tr('Results') ?>
        <?php if ($_stats['toMark']): ?><span class="badge badge-warn"><?= View::tr('{n} to mark', ['n' => $_stats['toMark']]) ?></span>
        <?php elseif ($_stats['total']): ?><span class="tab-count"><?= $_stats['total'] ?></span><?php endif; ?></a>
</nav>
