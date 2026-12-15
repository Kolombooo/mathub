<?php
$examBase = '/admin/exams/' . rawurlencode($exam['id']);
$subBase = $examBase . '/submissions/' . $sub['id'];
$answers = (array)$sub['answers'];
$scores = (array)$sub['scores'];
$auto = (array)($sub['autoScores'] ?? []);
$working = $sub['status'] === 'working';

$optText = function (array $q, string $id): string {
    foreach ($q['options'] as $o) {
        if ($o['id'] === $id) {
            return $o['text'];
        }
    }
    return '?';
};
$pairById = function (array $q, string $id): ?array {
    foreach ($q['pairs'] as $p) {
        if ($p['id'] === $id) {
            return $p;
        }
    }
    return null;
};
?>
<?php
$tab = 'results'; require __DIR__ . '/_exam_header.php';
$fmt = fn(int $sec): string => sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
$flags = Exams::flagSummary($sub);
$scoredCount = 0;
foreach ($exam['questions'] as $q) { if (isset($scores[$q['id']]) && $scores[$q['id']] !== null) { $scoredCount++; } }
$nQ = count($exam['questions']);
?>
<p class="breadcrumbs"><a href="<?= $examBase ?>/submissions">&lsaquo; <?= View::tr('All submissions') ?></a></p>
<div class="mark-head">
    <h2 class="sub-name"><?= View::e($sub['firstName'] . ' ' . $sub['lastName']) ?>
        <span class="badge <?= ['working' => 'badge-blue', 'submitted' => 'badge-warn', 'marked' => 'badge-ok'][$sub['status']] ?? '' ?>"><?= View::tr(['working' => 'Still working', 'submitted' => 'To mark', 'marked' => 'Marked'][$sub['status']]) ?></span>
    </h2>
    <p class="muted mark-meta">
        <?php if (count($exam['variantKeys']) > 1): ?><?= View::tr('Variant') ?> <strong><?= View::e($exam['variant']) ?></strong> &middot; <?php endif; ?>
        <?= View::tr('Started') ?> <?= date('j. n. H:i', (int)$sub['startedAt']) ?>
        <?php if (!$working): ?>
            &middot; <?= View::tr('submitted') ?> <?= date('H:i:s', (int)$sub['submittedAt']) ?>
            &middot; <?= View::tr('took') ?> <?= $fmt((int)$sub['durationSec']) ?>
            <?php if (!empty($sub['late'])): ?>&middot; <span class="flag"><?= View::tr('Submitted {time} after the time limit', ['time' => $fmt((int)$sub['overtimeSec'])]) ?></span><?php endif; ?>
        <?php endif; ?>
    </p>
</div>

<?php if (!$working) { require __DIR__ . '/_submission_student.php'; } ?>

<?php if ($working): ?>
<p class="notice-box"><?= View::tr('The student has not submitted yet; answers appear here once they do. The activity log below updates when you reload.') ?></p>
<?php endif; ?>

<?php if ($working): ?>
    <?php foreach ($exam['questions'] as $i => $q): if ($q['type'] !== 'code') { continue; } $d = $liveDraft['answers'][$q['id']] ?? null; ?>
        <section class="q review">
            <div class="q-head">
                <span class="q-num"><?= $i + 1 ?>.</span>
                <span class="q-text"><?= View::e($q['text']) ?></span>
                <span class="q-points"><?= View::tr('autosaved draft') ?><?= $d ? ' · ' . date('H:i:s', (int)$d['at']) : '' ?></span>
            </div>
            <?php if ($d && trim((string)$d['code']) !== ''): ?>
                <pre class="code-answer" data-lang="<?= View::e($q['language'] ?? '') ?>"><?= View::e((string)$d['code']) ?></pre>
            <?php else: ?>
                <em class="muted"><?= View::tr('(no answer)') ?></em>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
<?php else: ?>
<form method="post" action="<?= $subBase ?>/save" id="mark-form" class="mark-layout" data-count="<?= $nQ ?>">
    <?= Csrf::field() ?>
    <div class="mark-main">
    <?php foreach ($exam['questions'] as $i => $q): ?>
        <?php $a = $answers[$q['id']] ?? null; $max = round((float)$q['points'], 2); $has = isset($scores[$q['id']]) && $scores[$q['id']] !== null; ?>
        <section class="q review mark-card<?= $has ? ' is-scored' : '' ?>" id="mq<?= $i ?>">
            <header class="mark-card-head">
                <span class="qnum"><?= $i + 1 ?></span>
                <span class="q-text"><?= View::e($q['text']) ?></span>
            </header>
            <div class="answer">
                <?php switch ($q['type']):
                    case 'radio':
                    case 'select': ?>
                        <?= $a === null ? '<em class="muted">' . View::tr('(no answer)') . '</em>' : View::e($optText($q, (string)$a)) ?>
                        <?php break;
                    case 'checkbox': ?>
                        <?= empty($a) ? '<em class="muted">' . View::tr('(no answer)') . '</em>' : View::e(implode(', ', array_map(fn($id) => $optText($q, $id), $a))) ?>
                        <?php break;
                    case 'match': ?>
                        <ul class="plain">
                        <?php foreach ($q['pairs'] as $p):
                            $given = $a[$p['id']] ?? null;
                            $givenPair = $given === null ? null : $pairById($q, $given);
                            $ok = $given === $p['id']; ?>
                            <li class="<?= $ok ? 'ok' : 'bad' ?>"><?= View::e($p['left']) ?> &rarr; <?= $givenPair ? View::e($givenPair['right']) : '<em>' . View::tr('(none)') . '</em>' ?></li>
                        <?php endforeach; ?>
                        </ul>
                        <?php break;
                    case 'draw':
                        if (empty($a['file'])): ?><em class="muted"><?= View::tr('(nothing uploaded)') ?></em>
                        <?php else:
                            $url = $subBase . '/files/' . rawurlencode($a['file']); ?>
                            <a href="<?= $url ?>" target="_blank"><img class="draw-preview" src="<?= $url ?>" alt="<?= View::tr('Drawing') ?>"></a>
                        <?php endif;
                        break;
                    case 'essay':
                        $essay = (string)$a;
                        if (Exams::essayText($essay) === '' && strpos($essay, '<img') === false): ?><em class="muted"><?= View::tr('(no answer)') ?></em>
                        <?php else: $stats = Exams::essayStats($essay); ?>
                            <p class="muted"><?= View::tr('{words} words · {letters} letters', ['words' => $stats['words'], 'letters' => $stats['letters']]) ?></p>
                            <?php /* Rebuilt from an allow-list when it was submitted (Exams::cleanEssayHtml). */ ?>
                            <div class="essay-paper essay-review"><?= $essay ?></div>
                        <?php endif;
                        break;
                    case 'code': ?>
                        <?php if (trim((string)$a) === ''): ?><em class="muted"><?= View::tr('(no answer)') ?></em>
                        <?php else: ?><pre class="code-answer" data-lang="<?= View::e($q['language'] ?? '') ?>"><?= View::e((string)$a) ?></pre><?php endif; ?>
                        <?php break;
                    default: ?>
                        <div class="text-answer"><?= trim((string)$a) === '' ? '<em class="muted">' . View::tr('(no answer)') . '</em>' : View::e((string)$a) ?></div>
                <?php endswitch; ?>
            </div>
            <?php
            $correct = null;
            if (in_array($q['type'], ['radio', 'checkbox', 'select'], true)) {
                $c = array_column(array_filter($q['options'], fn($o) => $o['correct']), 'text');
                $correct = $c ? implode(' / ', $c) : null;
            } elseif (in_array($q['type'], ['short_text', 'number'], true) && !empty($q['accepted'])) {
                $correct = implode(' / ', $q['accepted']);
            }
            if ($correct !== null): ?>
                <p class="muted correct"><?= View::tr('Correct:') ?> <?= View::e($correct) ?></p>
            <?php endif; ?>
            <footer class="mark-score">
                <label class="score-field"><?= View::tr('Score') ?>
                    <input type="number" step="0.01" min="0" name="score[<?= View::e($q['id']) ?>]" value="<?= $has ? (float)$scores[$q['id']] : '' ?>" placeholder="–" data-max="<?= $max ?>" class="score-input">
                    <span class="score-max">/ <?= $max ?></span>
                </label>
                <button type="button" class="button-secondary small" data-score="<?= $max ?>"><?= View::tr('Full marks') ?></button>
                <button type="button" class="button-secondary small" data-score="0"><?= View::tr('Zero') ?></button>
                <?php if (array_key_exists($q['id'], $auto)): ?>
                    <span class="muted auto-hint"><?= View::tr('auto:') ?> <?= $auto[$q['id']] === null ? View::tr('manual') : round((float)$auto[$q['id']], 2) ?></span>
                <?php endif; ?>
            </footer>
        </section>
    <?php endforeach; ?>

        <label class="mark-comment"><?= View::tr('Comment (teachers only)') ?>
            <textarea name="comment" rows="4" class="wide"><?= View::e((string)($sub['comment'] ?? '')) ?></textarea>
        </label>
    </div>

    <aside class="mark-side" aria-label="<?= View::tr('Marking') ?>">
        <div class="mark-total">
            <span class="mark-total-num"><span id="mark-sum"><?= round(Exams::totalScore($sub), 2) ?></span> <span class="mark-total-max">/ <?= round($maxScore, 2) ?></span></span>
            <span class="muted mark-progress"><span id="mark-done"><?= $scoredCount ?></span> / <?= $nQ ?> <?= View::tr('scored') ?></span>
        </div>
        <?php if ($flags['count']): ?>
            <a href="#activity" class="mark-flags flag"><?= View::tr($flags['count'] === 1 ? '{n} flag' : '{n} flags', ['n' => $flags['count']]) ?><?= $flags['awaySec'] ? ' · ' . $fmt($flags['awaySec']) . ' ' . View::tr('away') : '' ?></a>
        <?php endif; ?>
        <div class="mark-actions">
            <?php if ($sub['status'] === 'marked'): ?>
                <button type="submit" name="action" value="save"><?= View::tr('Save') ?></button>
                <button type="submit" name="action" value="unmark" class="button-secondary"><?= View::tr('Save & reopen') ?></button>
            <?php else: ?>
                <button type="submit" name="action" value="mark"><?= View::tr('Save & mark, next') ?></button>
                <button type="submit" name="action" value="save" class="button-secondary"><?= View::tr('Save') ?></button>
            <?php endif; ?>
        </div>
    </aside>
</form>
<script>
(function () {
    var form = document.getElementById('mark-form');
    if (!form) { return; }
    var inputs = form.querySelectorAll('.score-input');
    function recompute() {
        var sum = 0, done = 0;
        inputs.forEach(function (i) {
            var v = parseFloat(String(i.value).replace(',', '.'));
            var card = i.closest('.mark-card');
            var ok = !isNaN(v);
            if (ok) { sum += v; done++; }
            card.classList.toggle('is-scored', ok);
        });
        document.getElementById('mark-sum').textContent = Math.round(sum * 100) / 100;
        document.getElementById('mark-done').textContent = done;
    }
    inputs.forEach(function (i) { i.addEventListener('input', recompute); });
    form.querySelectorAll('[data-score]').forEach(function (b) {
        b.addEventListener('click', function () {
            var i = b.closest('.mark-card').querySelector('.score-input');
            i.value = b.dataset.score; recompute();
        });
    });
    recompute();
})();
</script>
<?php endif; ?>

<div id="activity"></div>
<?php if (!empty($sub['events'])): ?>
    <h2><?= View::tr('Activity log') ?></h2>
    <?php if ($flags['count']): ?>
        <p class="flag-summary"><?= View::tr($flags['count'] === 1 ? '{n} flagged event' : '{n} flagged events', ['n' => $flags['count']]) ?><?= $flags['awaySec'] ? ' &middot; ' . View::tr('{time} away from the page', ['time' => sprintf('%d:%02d', intdiv($flags['awaySec'], 60), $flags['awaySec'] % 60)]) : '' ?></p>
    <?php endif; ?>
    <ul class="plain event-log">
        <?php foreach ($sub['events'] as $e): [$label, $flagged] = Exams::describeEvent($e); ?>
            <li class="<?= $flagged ? 'flag' : 'muted' ?>"><?= date('H:i:s', (int)$e['at']) ?> &middot; <?= View::e($label) ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<form method="post" action="<?= $subBase ?>/delete" onsubmit="return confirm(<?= View::jsq('Delete this submission permanently?') ?>);" class="exam-delete">
    <?= Csrf::field() ?>
    <button type="submit" class="danger"><?= View::tr('Delete submission') ?></button>
</form>
