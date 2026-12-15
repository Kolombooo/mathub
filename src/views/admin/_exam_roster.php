<?php
// Who takes the exam: free choice or members of one class. Expects $rosterOptions (null = student records locked)
// and $roster (the exam's current roster or null). Shared by the new-exam form and the exam setup form.
$rid = 'roster-' . bin2hex(random_bytes(3));
$selClass = $roster['class'] ?? '';
$selTopic = $roster['topic'] ?? '';
$selIds = array_column($roster['students'] ?? [], 'id');
?>
<fieldset class="settings roster" id="<?= $rid ?>">
    <legend><?= View::tr('Students taking the exam') ?></legend>
    <label class="check">
        <input type="radio" name="roster_mode" value="free" <?= $roster === null ? 'checked' : '' ?>>
        <?= View::tr('Free choice (any name and surname)') ?>
    </label>
    <?php if ($rosterOptions === null): ?>
        <label class="check">
            <input type="radio" name="roster_mode" value="class" disabled <?= $roster !== null ? 'checked' : '' ?>>
            <?= View::tr('Class members (from student progress records)') ?>
        </label>
        <p class="muted"><?= View::tr('Unlock the student records (log out and in again) to choose class members.') ?></p>
    <?php elseif (!$rosterOptions): ?>
        <label class="check">
            <input type="radio" name="roster_mode" value="class" disabled>
            <?= View::tr('Class members (from student progress records)') ?>
        </label>
        <p class="muted"><?= View::tr('No class has any students yet.') ?></p>
    <?php else: ?>
        <label class="check">
            <input type="radio" name="roster_mode" value="class" <?= $roster !== null ? 'checked' : '' ?>>
            <?= View::tr('Class members (from student progress records)') ?>
        </label>
        <div class="roster-class" <?= $roster === null ? 'hidden' : '' ?>>
            <label><?= View::tr('Class') ?>
                <select name="roster_class">
                    <?php foreach ($rosterOptions as $c): ?>
                        <option value="<?= View::e($c['slug']) ?>" <?= $c['slug'] === $selClass ? 'selected' : '' ?>><?= View::e($c['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php foreach ($rosterOptions as $c): ?>
                <div class="roster-for" data-class="<?= View::e($c['slug']) ?>" hidden>
                    <label><?= View::tr('Record topic') ?>
                        <select name="roster_topic[<?= View::e($c['slug']) ?>]" disabled>
                            <?php foreach ($c['topics'] as $t): ?>
                                <option value="<?= View::e($t['slug']) ?>" <?= ($c['slug'] === $selClass && $t['slug'] === $selTopic) ? 'selected' : '' ?>><?= View::e($t['title']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <p class="muted"><strong><?= View::tr('Students') ?></strong>
                        <label class="check"><input type="checkbox" data-all> <?= View::tr('Select all students') ?></label></p>
                    <?php foreach ($c['students'] as $s): ?>
                        <label class="check">
                            <input type="checkbox" name="roster_students[<?= View::e($c['slug']) ?>][]" value="<?= View::e($s['id']) ?>" disabled
                                <?= ($c['slug'] === $selClass ? in_array($s['id'], $selIds, true) : true) ? 'checked' : '' ?>>
                            <?= View::e($s['name']) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
            <p class="muted"><?= View::tr('Names of the chosen students are stored unencrypted with the exam so students can pick them. Submissions are added to their records when you open the class records.') ?></p>
        </div>
    <?php endif; ?>
</fieldset>
<script>
(function () {
    var box = document.getElementById(<?= json_encode($rid) ?>);
    var pane = box.querySelector('.roster-class');
    if (!pane) { return; }
    var cls = pane.querySelector('select[name=roster_class]');
    function sync() {
        var on = box.querySelector('input[name=roster_mode][value=class]').checked;
        pane.hidden = !on;
        pane.querySelectorAll('.roster-for').forEach(function (d) {
            var show = on && d.dataset.class === cls.value;
            d.hidden = !show;
            d.querySelectorAll('select, input[type=checkbox]:not([data-all])').forEach(function (i) { i.disabled = !show; });
        });
    }
    box.querySelectorAll('input[name=roster_mode]').forEach(function (r) { r.addEventListener('change', sync); });
    cls.addEventListener('change', sync);
    box.querySelectorAll('[data-all]').forEach(function (a) {
        a.addEventListener('change', function () {
            a.closest('.roster-for').querySelectorAll('input[type=checkbox]:not([data-all])').forEach(function (i) { i.checked = a.checked; });
        });
    });
    sync();
})();
</script>
