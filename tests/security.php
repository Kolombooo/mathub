<?php
// Run: php tests/security.php   (needs `composer install`; uses a throwaway data dir)
// Regression checks for the rate limiter, client address detection, upload type checks and backup exclusions.
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/mathub-sec-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0775, true);
mkdir($tmp . '/content', 0775, true);
putenv('MATHUB_DATA_DIR=' . $tmp . '/data');
putenv('MATHUB_CONTENT_DIR=' . $tmp . '/content');
require dirname(__DIR__) . '/vendor/autoload.php';

$failed = 0;
function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    $failed += $ok ? 0 : 1;
}

// Throttle: a classroom (many different keys) is independent, one key is limited.
$allowed = 0;
for ($i = 0; $i < 12; $i++) {
    $allowed += Throttle::allow('t', 'one', 10, 60) ? 1 : 0;
}
check('allow() stops after the limit', $allowed === 10);
check('another key is unaffected', Throttle::allow('t', 'two', 10, 60));
Throttle::record('f', 'k', 60);
Throttle::record('f', 'k', 60);
check('exceeded() counts recorded failures only', Throttle::exceeded('f', 'k', 2, 60) && !Throttle::exceeded('f', 'k', 3, 60));
Throttle::clear('f', 'k', 60);
check('clear() resets a key', !Throttle::exceeded('f', 'k', 1, 60));

// ClientIp: forwarded header only from a trusted proxy, read from the right.
$ip = function (string $remote, ?string $xff, ?string $env = null): string {
    $_SERVER['REMOTE_ADDR'] = $remote;
    unset($_SERVER['HTTP_X_FORWARDED_FOR']);
    if ($xff !== null) {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = $xff;
    }
    putenv($env === null ? 'MATHUB_TRUSTED_PROXIES' : 'MATHUB_TRUSTED_PROXIES=' . $env);
    return ClientIp::get();
};
check('proxy: client address taken from X-Forwarded-For', $ip('172.18.0.2', '203.0.113.7') === '203.0.113.7');
check('proxy: forged left-hand entry ignored', $ip('172.18.0.2', '1.1.1.1, 203.0.113.7') === '203.0.113.7');
check('public client cannot spoof the header', $ip('198.51.100.9', '1.1.1.1') === '198.51.100.9');
check('explicit trusted list is honoured', $ip('172.18.0.2', '203.0.113.7', '10.0.0.0/8') === '172.18.0.2');
$ip('127.0.0.1', null);

// Uploads are served by extension; unknown types download.
check('mediaType by extension', Storage::mediaType('/x/a.PNG') === 'image/png' && Storage::mediaType('/x/a.html') === null);

// Backups never contain sessions or throttle state.
mkdir($tmp . '/data/sessions', 0770, true);
@mkdir($tmp . '/data/throttle', 0770, true);
file_put_contents($tmp . '/data/sessions/sess_abc', 'spr_key|s:32:"secret";');
file_put_contents($tmp . '/data/users.json', '{}');
$list = [];
$m = new ReflectionMethod(Backup::class, 'files');
$m->setAccessible(true);
foreach ($m->invoke(null, 'data', $tmp . '/data', ['mcp/oauth_secret']) as $name => $_) {
    $list[] = $name;
}
check('backup keeps users.json', in_array('data/users.json', $list, true));
check('backup leaves out sessions and throttle files', array_filter($list, fn($n) => str_contains($n, 'sessions/') || str_contains($n, 'throttle/')) === []);

exec('rm -rf ' . escapeshellarg($tmp));
echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
