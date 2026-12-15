<?php
// Assign this submission to a class student (any exam) or move it to another one.
// Expects $sub, $subBase, $rosterOptions (null = student records locked).
$curClass = $sub['studentClass'] ?? null;
$curId = $sub['studentId'] ?? null;
$curTopic = $sub['studentTopic'] ?? '';
$curName = null;
if ($curId !== null && $curClass !== null && Spr::isUnlocked()) {
    $curName = (Spr::getStudent($curClass, $curId)['name'] ?? null);
}
$suggestions = ($rosterOptions && $curId === null) ? Spr::suggestStudents(trim($sub['firstName'] . ' ' . $sub['lastName'])) : [];
$rosterTopic = Exams::rosterOf($exam)['topic'] ?? null;
$aid = 'assign-' . bin2hex(random_bytes(3));
?>
<section class="panel assign-student" id="<?= $aid ?>">
    <h3><?= View::tr('Student record') ?></h3>
    <?php if ($curId === null): ?>
        <p class="muted"><?= View::tr('Not assigned to a student, so it is not in the student progress records.') ?></p>
    <?php elseif ($curName !== null): ?>
        <p><?= View::tr('Assigned to {name}.', ['name' => $curName]) ?></p>
    <?php else: ?>
        <p><?= View::tr('Assigned to a class student.') ?></p>
    <?php endif; ?>
    <?php if ($rosterOptions === null): ?>
        <p class="muted"><?= View::tr('Unlock the student records (log out and in again) to choose class members.') ?></p>
    <?php elseif (!$rosterOptions): ?>
        <p class="muted"><?= View::tr('No class has any students yet.') ?></p>
    <?php else: ?>
        <?php if ($suggestions): ?>
            <p class="muted"><?= View::tr('Closest names to "{name}":', ['name' => trim($sub['firstName'] . ' ' . $sub['lastName'])]) ?></p>
            <p class="suggestions">
                <?php foreach ($suggestions as $sg): ?>
                    <button type="button" class="button-secondary small" data-suggest data-class="<?= View::e($sg['class']) ?>" data-student="<?= View::e($sg['id']) ?>"><?= View::e($sg['name']) ?> (<?= View::e($sg['classTitle']) ?>) &middot; <?= (int)round($sg['score'] * 100) ?>&nbsp;%</button>
                <?php endforeach; ?>
            </p>
        <?php elseif ($curId === null): ?>
            <p class="muted"><?= View::tr('No student has a similar name.') ?></p>
        <?php endif; ?>
        <form method="post" action="<?= $subBase ?>/assign" class="assign-form">
            <?= Csrf::field() ?>
            <label><?= View::tr('Class') ?>
                <select name="class">
                    <?php foreach ($rosterOptions as $c): ?>
                        <option value="<?= View::e($c['slug']) ?>" <?= $c['slug'] === $curClass ? 'selected' : '' ?>><?= View::e($c['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php foreach ($rosterOptions as $c): ?>
                <div class="assign-for" data-class="<?= View::e($c['slug']) ?>" hidden>
                    <label><?= View::tr('Student') ?>
                        <select name="student" disabled>
                            <option value="" <?= $curId === null ? 'selected' : '' ?>><?= View::tr('— not assigned —') ?></option>
                            <?php foreach ($c['students'] as $s): ?>
                                <option value="<?= View::e($s['id']) ?>" <?= ($c['slug'] === $curClass && $s['id'] === $curId) ? 'selected' : '' ?>><?= View::e($s['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label><?= View::tr('Record topic') ?>
                        <select name="topic[<?= View::e($c['slug']) ?>]" disabled>
                            <?php foreach ($c['topics'] as $t): ?>
                                <option value="<?= View::e($t['slug']) ?>" <?= $t['slug'] === ($c['slug'] === $curClass ? $curTopic : (($sub['studentClass'] ?? null) === null && $c['slug'] === (Exams::rosterOf($exam)['class'] ?? null) ? $rosterTopic : '')) ? 'selected' : '' ?>><?= View::e($t['title']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
            <?php endforeach; ?>
            <button type="submit"><?= View::tr('Save assignment') ?></button>
        </form>
    <?php endif; ?>
</section>
<script>
(function () {
    var box = document.getElementById(<?= json_encode($aid) ?>), cls = box.querySelector('select[name=class]');
    if (!cls) { return; }
    function sync() {
        box.querySelectorAll('.assign-for').forEach(function (d) {
            var show = d.dataset.class === cls.value;
            d.hidden = !show;
            d.querySelectorAll('select').forEach(function (i) { i.disabled = !show; });
        });
    }
    cls.addEventListener('change', sync);
    function pick(cl, id) {
        cls.value = cl;
        sync();
        var sel = box.querySelector('.assign-for[data-class="' + cl + '"] select[name=student]');
        if (sel) { sel.value = id; }
    }
    box.querySelectorAll('[data-suggest]').forEach(function (b) {
        b.addEventListener('click', function () { pick(b.dataset.class, b.dataset.student); });
    });
    var first = box.querySelector('[data-suggest]');
    sync();
    if (first) { pick(first.dataset.class, first.dataset.student); } // best match preselected, still needs Save
})();
</script>
