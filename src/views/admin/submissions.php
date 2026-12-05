<?php
$base = '/admin/classes/' . rawurlencode($classSlug);
$examBase = $base . '/exams/' . rawurlencode($exam['id']);
$fmtTime = fn(int $s): string => sprintf('%d:%02d', intdiv($s, 60), $s % 60);
$multi = count($exam['variantKeys']) > 1;
$varOf = fn(array $s) => in_array($s['variant'] ?? null, $exam['variantKeys'], true) ? $s['variant'] : $exam['variantKeys'][0];
$maxOf = fn(array $s) => $maxScores[$varOf($s)] ?? 0;

// Queue order: oldest unmarked work first, then people still writing, then finished marking.
$groups = ['submitted' => [], 'working' => [], 'marked' => []];
foreach ($submissions as $s) {
    $groups[$s['status']][] = $s;
}
usort($groups['submitted'], fn($a, $b) => (int)$a['submittedAt'] <=> (int)$b['submittedAt']);
usort($groups['working'], fn($a, $b) => (int)$a['startedAt'] <=> (int)$b['startedAt']);
$counts = ['all' => count($submissions), 'submitted' => count($groups['submitted']), 'working' => count($groups['working']), 'marked' => count($groups['marked'])];
$filters = ['all' => 'All', 'submitted' => 'To mark', 'working' => 'Still working', 'marked' => 'Marked'];
$show = (string)($_GET['show'] ?? 'all');
if (!isset($filters[$show])) {
    $show = 'all';
}
$rows = $show === 'all' ? array_merge($groups['submitted'], $groups['working'], $groups['marked']) : $groups[$show];
$next = $groups['submitted'][0] ?? null;
$markedScores = array_map(fn($s) => Exams::totalScore($s), $groups['marked']);
$maxLabel = $multi ? implode(' / ', array_map(fn($k, $m) => $k . ': ' . round($m, 2), array_keys($maxScores), $maxScores)) : round(reset($maxScores) ?: 0, 2);
?>
<meta http-equiv="refresh" content="20">
<?php require __DIR__ . '/_exam_header.php'; ?>

<?php if ($counts['all'] === 0): ?>
    <div class="panel empty-state">
        <h2><?= View::tr('Nobody has opened this exam yet') ?></h2>
        <?php if (empty($exam['contentId'])): ?>
            <p class="muted"><?= View::tr('This exam has no questions yet, so students cannot take it.') ?> <a href="<?= $examBase ?>/questions"><?= View::tr('Add questions') ?></a></p>
        <?php elseif (empty($exam['published'])): ?>
            <p class="muted"><?= View::tr('This exam is a draft. Students can only open it with the exam code once it is published.') ?> <a href="<?= $examBase ?>"><?= View::tr('Open setup') ?></a></p>
        <?php else: ?>
            <p class="muted"><?= View::tr('Students open it by typing the exam code on the home page:') ?>
                <strong class="code-list-inline"><?= View::e(implode(' · ', array_map(fn($k, $c) => count($exam['codes']) > 1 ? $k . ': ' . $c : $c, array_keys($exam['codes']), $exam['codes']))) ?></strong></p>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="results-bar">
        <p class="results-summary">
            <?= View::tr('{n} to mark', ['n' => $counts['submitted']]) ?> &middot;
            <?= View::tr('{n} working', ['n' => $counts['working']]) ?> &middot;
            <?= View::tr('{n} marked', ['n' => $counts['marked']]) ?>
            <?php if ($markedScores): ?>&middot; <?= View::tr('average {a} points', ['a' => round(array_sum($markedScores) / count($markedScores), 1)]) ?><?php endif; ?>
        </p>
        <?php if ($next): ?>
            <a href="<?= $examBase ?>/submissions/<?= $next['id'] ?>" class="button"><?= View::tr('Mark next: {name}', ['name' => $next['lastName'] . ' ' . $next['firstName']]) ?></a>
        <?php endif; ?>
    </div>

    <nav class="filter-chips" aria-label="<?= View::tr('Filter by status') ?>">
        <?php foreach ($filters as $key => $label): ?>
            <a href="<?= $examBase ?>/submissions<?= $key === 'all' ? '' : '?show=' . $key ?>" class="chip<?= $show === $key ? ' is-active' : '' ?>"<?= $show === $key ? ' aria-current="true"' : '' ?>><?= View::tr($label) ?> <span class="chip-count"><?= $counts[$key] ?></span></a>
        <?php endforeach; ?>
    </nav>

    <?php if (!$rows): ?>
        <p class="empty"><?= View::tr('Nothing here.') ?></p>
    <?php else: ?>
    <div class="table-wrap">
    <table class="data-table results-table">
        <thead><tr>
            <th><?= View::tr('Student') ?></th>
            <?php if ($multi): ?><th><?= View::tr('Variant') ?></th><?php endif; ?>
            <th><?= View::tr('Status') ?></th>
            <th class="num"><?= View::tr('Score') ?></th>
            <th><?= View::tr('Time') ?></th>
            <th><?= View::tr('Flags') ?></th>
            <th><span class="visually-hidden"><?= View::tr('Actions') ?></span></th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $s):
            $fl = Exams::flagSummary($s);
            $working = $s['status'] === 'working';
            $name = $s['lastName'] . ' ' . $s['firstName'];
        ?>
            <tr>
                <td><a class="row-link" href="<?= $examBase ?>/submissions/<?= $s['id'] ?>"><?= View::e($name) ?></a></td>
                <?php if ($multi): ?><td><?= View::e($varOf($s)) ?></td><?php endif; ?>
                <td>
                    <?php if ($working): ?><span class="badge badge-blue"><?= View::tr('Still working') ?></span>
                    <?php elseif ($s['status'] === 'marked'): ?><span class="badge badge-ok"><?= View::tr('Marked') ?></span>
                    <?php else: ?><span class="badge badge-warn"><?= View::tr('To mark') ?></span><?php endif; ?>
                </td>
                <td class="num"><?php if ($working): ?><span class="muted">–</span><?php else: ?><?= round(Exams::totalScore($s), 2) ?> / <?= round($maxOf($s), 2) ?><?php endif; ?></td>
                <td class="muted">
                    <?php if ($working): ?><?= View::tr('started {at} · {elapsed} elapsed', ['at' => date('H:i', (int)$s['startedAt']), 'elapsed' => $fmtTime(max(0, time() - (int)$s['startedAt']))]) ?>
                    <?php else: ?><?= date('j. n. H:i', (int)$s['submittedAt']) ?> &middot; <?= $fmtTime((int)($s['durationSec'] ?? 0)) ?><?php endif; ?>
                </td>
                <td>
                    <?php if ($fl['count']): ?><span class="flag" title="<?= View::tr('Left the page for {n}s in total', ['n' => $fl['awaySec']]) ?>"><?= View::tr($fl['count'] === 1 ? '{n} flag' : '{n} flags', ['n' => $fl['count']]) ?><?= $fl['awaySec'] ? ' · ' . $fmtTime($fl['awaySec']) . ' ' . View::tr('away') : '' ?></span>
                    <?php else: ?><span class="muted">–</span><?php endif; ?>
                </td>
                <td class="row-actions">
                    <?php if ($working): ?>
                    <form method="post" action="<?= $examBase ?>/submissions/<?= $s['id'] ?>/delete" class="inline-form" onsubmit="return confirm(<?= View::jsq('Remove this unfinished attempt?') ?>);">
                        <?= Csrf::field() ?>
                        <button type="submit" class="danger small"><?= View::tr('Remove') ?></button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p class="results-note muted"><?= View::tr('Max score: {n}', ['n' => $maxLabel]) ?> &middot; <?= View::tr('This page refreshes every 20 seconds.') ?></p>
    <?php endif; ?>
<?php endif; ?>
