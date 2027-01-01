<?php
// Run: php tests/migration.php   (needs `composer install`; uses throwaway folders)
// Export an instance, import it into another one, and check new/identical/conflict handling and the undo copy.
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/mathub-mig-' . bin2hex(random_bytes(4));
foreach (['a', 'b'] as $i) {
    mkdir("$tmp/$i/data", 0775, true);
    mkdir("$tmp/$i/content", 0775, true);
}
$use = function (string $i) use ($tmp): void {
    putenv("MATHUB_DATA_DIR=$tmp/$i/data");
    putenv("MATHUB_CONTENT_DIR=$tmp/$i/content");
};
require dirname(__DIR__) . '/vendor/autoload.php';
$failed = 0;
function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    $failed += $ok ? 0 : 1;
}
$put = function (string $i, string $rel, string $body) use ($tmp): void {
    $f = "$tmp/$i/$rel";
    @mkdir(dirname($f), 0775, true);
    file_put_contents($f, $body);
};
$exam = fn(string $title, string $code) => json_encode(['title' => $title, 'codes' => ['A' => $code], 'code' => $code]);

// Instance A (the source): a class, two assignments, tokens, keys, a session that must not travel.
$put('a', 'content/algebra/meta.json', '{"title":"Algebra"}');
$put('a', 'content/algebra/spr.enc', 'records-from-A');
$put('a', 'content/geometry/meta.json', '{"title":"Geometry A"}');
$put('a', 'data/users.json', '{"users":[{"username":"teacher","password_hash":"A"}]}');
$put('a', 'data/spr_keys.json', '{"wrapped":"A"}');
$put('a', 'data/mcp/tokens.json', '{"tokens":["secret-token"]}');
$put('a', 'data/exams/e1/exam.json', $exam('Same', 'AAAAAA'));
$put('a', 'data/exams/e2/exam.json', $exam('Clash', 'CCCCCC'));
$put('a', 'data/exams/e2/submissions/s1.json', '{"id":"s1"}');
$put('a', 'data/sessions/sess_x', 'must not travel');
$put('a', 'data/exams/e1/submissions/x.json.lock', 'lock');

// Instance B (the target): e1 identical, geometry and e2 differ, another assignment already uses code CCCCCC.
$put('b', 'content/geometry/meta.json', '{"title":"Geometry B"}');
$put('b', 'data/users.json', '{"users":[{"username":"teacher","password_hash":"B"}]}');
$put('b', 'data/spr_keys.json', '{"wrapped":"B"}');
$put('b', 'data/exams/e1/exam.json', $exam('Same', 'AAAAAA'));
$put('b', 'data/exams/e2/exam.json', $exam('Clash B', 'BBBBBB'));
$put('b', 'data/exams/e3/exam.json', $exam('Other', 'CCCCCC'));
$put('b', 'content/only-b/meta.json', '{"title":"Only B"}');

// Export from A in a child process (it streams to stdout).
$file = "$tmp/out.mhmig";
$cmd = 'php -r ' . escapeshellarg('require "' . dirname(__DIR__) . '/vendor/autoload.php"; Migration::export("correct horse battery");');
$env = ['MATHUB_DATA_DIR' => "$tmp/a/data", 'MATHUB_CONTENT_DIR' => "$tmp/a/content", 'PATH' => getenv('PATH')];
$p = proc_open($cmd . ' > ' . escapeshellarg($file), [], $pipes, null, $env);
check('export ran', is_resource($p) && proc_close($p) === 0);
$raw = (string)file_get_contents($file);
check('file is encrypted (no token or key in the clear)', $raw !== '' && !str_contains($raw, 'secret-token') && !str_contains($raw, 'records-from-A'));

$use('b');
try {
    Migration::analyze($file, 'wrong key wrong key');
    check('wrong key is rejected', false);
} catch (StorageException $e) {
    check('wrong key is rejected', true);
}
file_put_contents("$tmp/bad", 'not a migration');
try {
    Migration::analyze("$tmp/bad", 'correct horse battery');
    check('foreign file is rejected', false);
} catch (StorageException $e) {
    check('foreign file is rejected', true);
}
$flip = $raw;
$flip[strlen($flip) - 5] = $flip[strlen($flip) - 5] ^ "\x01";
file_put_contents("$tmp/flip", $flip);
try {
    Migration::analyze("$tmp/flip", 'correct horse battery');
    check('tampered file is rejected', false);
} catch (StorageException $e) {
    check('tampered file is rejected', true);
}

$r = Migration::analyze($file, 'correct horse battery');
$by = [];
foreach ($r['items'] as $it) {
    $by[$it['key']] = $it;
}
check('new class is reported new', ($by['class:algebra']['status'] ?? '') === 'new');
check('different class is a conflict, default current', ($by['class:geometry']['status'] ?? '') === 'conflict' && $by['class:geometry']['default'] === 'current');
check('identical assignment is not listed', !isset($by['assignment:e1']));
check('different assignment is a conflict', ($by['assignment:e2']['status'] ?? '') === 'conflict' && in_array('code', $by['assignment:e2']['notes'], true));
check('accounts + keys is a conflict', ($by['accounts']['status'] ?? '') === 'conflict');
check('tokens are part of the migration', ($by['connections']['status'] ?? '') === 'new');
check('sessions and locks are not', !array_filter(array_keys($by), fn($k) => str_contains($k, 'sess')));
check('current-only class is left alone', !isset($by['class:only-b']) && $r['summary']['onlyCurrent'] >= 1);
check('a staging copy exists and can be read back', Migration::report($r['id']) !== null);

$res = Migration::apply($r['id'], ['class:geometry' => 'migrated', 'assignment:e2' => 'migrated']);
check('new class imported', is_file("$tmp/b/content/algebra/meta.json"));
check('records kept current (accounts not chosen)', !is_file("$tmp/b/content/algebra/spr.enc") && in_array('records-skipped', $res['warnings'], true));
check('chosen migrated class replaced', str_contains((string)file_get_contents("$tmp/b/content/geometry/meta.json"), 'Geometry A'));
check('chosen migrated assignment replaced with submissions', is_file("$tmp/b/data/exams/e2/submissions/s1.json"));
check('kept current accounts', str_contains((string)file_get_contents("$tmp/b/data/users.json"), '"B"'));
check('tokens imported', is_file("$tmp/b/data/mcp/tokens.json"));
check('colliding code regenerated', $res['codesChanged'] === 1 && !str_contains((string)file_get_contents("$tmp/b/data/exams/e2/exam.json"), 'CCCCCC'));
check('replaced files are in the undo folder', $res['undo'] !== null && is_file("$tmp/b/data/migrations/{$res['undo']}/content/geometry/meta.json"));
check('current-only class untouched', is_file("$tmp/b/content/only-b/meta.json"));
check('staging is removed', Migration::report($r['id']) === null);

// Second run choosing the migrated accounts: keys and records come over.
$r2 = Migration::analyze($file, 'correct horse battery');
$res2 = Migration::apply($r2['id'], ['accounts' => 'migrated']);
check('migrated accounts replace users and keys', $res2['accountsReplaced'] && str_contains((string)file_get_contents("$tmp/b/data/spr_keys.json"), '"A"'));
check('student records come with the keys', (string)file_get_contents("$tmp/b/content/algebra/spr.enc") === 'records-from-A');

// Backups must not contain the migration work folder.
$src = (string)file_get_contents(dirname(__DIR__) . '/src/Backup.php');
check('backup skips data/migrations', str_contains($src, "'migrations/'"));

exec('rm -rf ' . escapeshellarg($tmp));
echo $failed === 0 ? "\nAll checks passed.\n" : "\n$failed check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);
