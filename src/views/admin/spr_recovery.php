<div class="page-header">
    <div>
        <h1><?= View::tr('Recovery code') ?></h1>
        <p class="page-sub"><?= View::tr('Student records are encrypted with your password. If you forget it, this code is the only way back in.') ?></p>
    </div>
</div>
<div class="panel" style="max-width:520px">
    <p><?= View::tr('Write it down and keep it somewhere safe. It is shown only once and is not stored in readable form.') ?></p>
    <p><code style="font-size:1.25rem;letter-spacing:.04em;user-select:all"><?= View::e($code) ?></code></p>
    <form method="post" action="/admin/spr/recovery">
        <?= Csrf::field() ?>
        <button type="submit"><?= View::tr('I have saved it') ?></button>
    </form>
</div>
