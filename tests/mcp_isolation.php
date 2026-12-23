<?php
// Run: php tests/mcp_isolation.php   (needs `composer install`; uses a throwaway data dir)
// Proves the MCP server (1) cannot reach student records or identities and (2) can only stage drafts.
declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/mathub-mcp-test-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0775, true);
mkdir($tmp . '/content/class-x', 0775, true);
putenv('MATHUB_DATA_DIR=' . $tmp . '/data');
putenv('MATHUB_CONTENT_DIR=' . $tmp . '/content');
require $root . '/vendor/autoload.php';
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); }); // a warning is a failure

$fail = 0;
function check(bool $ok, string $what): void
{
    global $fail;
    echo ($ok ? "  ok   " : "  FAIL ") . $what . "\n";
    $fail += $ok ? 0 : 1;
}

// ---- 1. Static: MCP code never references records, sessions, classes or logins ----
echo "static checks\n";
$files = array_merge(glob($root . '/src/Mcp/*.php'), [$root . '/src/routes/mcp.php']);
$banned = ['Spr::', 'Spr ', 'Storage::', 'Auth::', '$_SESSION', 'session_start', 'spr.enc', 'spr_keys', 'contentDir', 'rosterOf', 'setRoster', 'studentId', 'studentClass', 'firstName', 'lastName', 'mutateSubmission', 'saveSubmission', 'setSubmissionStudent', 'deleteSubmission'];
foreach ($files as $f) {
    $code = (string)file_get_contents($f);
    // Comments may talk about these; code may not.
    $code = preg_replace('~/\*.*?\*/~s', '', $code);
    $code = preg_replace('~^\s*//.*$~m', '', $code);
    $hits = array_filter($banned, fn($b) => str_contains($code, $b));
    check($hits === [], basename($f) . ' has no banned references' . ($hits ? ': ' . implode(', ', $hits) : ''));
}
$index = (string)file_get_contents($root . '/public/index.php');
check(strpos($index, "'/mcp'") !== false && strpos($index, "'/mcp'") < strpos($index, 'session_start();'), '/mcp is dispatched before session_start()');

// ---- 2. Fixture: exam + submission tied to a student, plus canary "records" ----
const NAME = 'Zdenka', SURNAME = 'Canarynova', STUDENT_ID = 'stu_canary_77', CLASS_SLUG = 'class-x', RECORD = 'CANARY-RECORD-TEXT';
file_put_contents($tmp . '/content/class-x/spr.enc', RECORD . ' ' . NAME . ' ' . SURNAME);
file_put_contents($tmp . '/data/spr_keys.json', json_encode(['wrapped' => RECORD]));
$cid = Exams::createContent('Algebra', Exams::normalizeQuestions([['type' => 'short_text', 'text' => '2+2?', 'points' => 2, 'accepted' => ['4']], ['type' => 'long_text', 'text' => 'Explain', 'points' => 3]]));
$eid = Exams::createExam('Algebra test', $cid);
Exams::setRoster($eid, ['class' => CLASS_SLUG, 'students' => [['id' => STUDENT_ID, 'name' => NAME . ' ' . SURNAME]]]);
$sid = Exams::createSubmission($eid, NAME, SURNAME);
Exams::setSubmissionStudent($eid, $sid, CLASS_SLUG, STUDENT_ID);
$exam = Exams::getExam($eid);
$qids = array_column($exam['questions'], 'id');
Exams::submit($eid, $sid, ['answers' => [$qids[0] => '4', $qids[1] => 'Because.'], 'events' => [['type' => 'left_page', 'at' => time(), 'detail' => json_encode(['durationSec' => 3])]]], []);
$snapshot = hash_file('sha256', $tmp . '/data/exams/' . $eid . '/submissions/' . $sid . '.json');

// ---- 3. Every tool's output is free of identities and records ----
echo "tool output\n";
$server = new McpServer('testtoken');
$call = function (string $tool, array $args) use ($server): string {
    $r = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
    return json_encode($r);
};
$out = [
    $call('list_assignments', []),
    $call('get_assignment', ['examId' => $eid]),
    $call('list_submissions', ['examId' => $eid, 'status' => 'any']),
    $call('get_submission', ['examId' => $eid, 'submissionId' => $sid]),
    $call('stage_marks', ['examId' => $eid, 'submissionId' => $sid, 'scores' => [$qids[1] => 2.5], 'comment' => 'ok']),
    $call('get_submission', ['examId' => $eid, 'submissionId' => $sid]),
];
$all = implode("\n", $out);
foreach ([NAME, SURNAME, STUDENT_ID, CLASS_SLUG, RECORD, 'roster', 'studentId', 'firstName', 'lastName', 'left_page'] as $needle) {
    check(stripos($all, $needle) === false, "no '$needle' in any tool output");
}
check(str_contains($out[3], $sid) && str_contains($out[3], 'Because.'), 'get_submission still returns the id and the answers');

// ---- 4. The only write is a draft; the submission itself is untouched ----
echo "writes\n";
check(hash_file('sha256', $tmp . '/data/exams/' . $eid . '/submissions/' . $sid . '.json') === $snapshot, 'stage_marks left the submission file byte-identical');
check(McpDrafts::get($eid, $sid)['scores'][$qids[1]] === 2.5, 'draft stored in data/mcp/drafts');
check(str_contains($call('stage_marks', ['examId' => $eid, 'submissionId' => $sid, 'scores' => [$qids[1] => 99]]), 'between 0 and'), 'score above the question maximum is rejected');
check(str_contains($call('stage_marks', ['examId' => $eid, 'submissionId' => $sid, 'scores' => ['nope' => 1]]), 'Unknown question'), 'unknown question id is rejected');
check(str_contains($call('stage_marks', ['examId' => '../x', 'submissionId' => $sid, 'scores' => [$qids[0] => 1]]), 'Unknown submission'), 'path-like exam id is rejected');
$names = array_column(json_decode(json_encode((new ReflectionMethod('McpServer', 'tools'))->invoke(null)), true), 'name');
check($names === ['list_assignments', 'get_assignment', 'list_submissions', 'get_submission', 'get_submission_image', 'stage_marks'], 'tool list is exactly the expected six');
check(!isset($server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'get_student_records', 'arguments' => []]])['error']) && str_contains($call('get_student_records', []), 'Unknown tool'), 'a records tool does not exist');

// ---- 5. HTTP: auth, no session cookie, no student data ----
echo "http\n";
$tok = McpToken::create('test');
$port = random_int(20000, 40000);
$env = ['MATHUB_DATA_DIR' => $tmp . '/data', 'MATHUB_CONTENT_DIR' => $tmp . '/content', 'PATH' => getenv('PATH')];
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root . '/public', $root . '/public/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root, $env);
usleep(600000);
$post = function (?string $token, array $body) use ($port): array {
    $h = ['Content-Type: application/json'] + ($token ? [1 => 'Authorization: Bearer ' . $token] : []);
    $ch = curl_init("http://127.0.0.1:$port/mcp");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
    $res = (string)curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hdr = substr($res, 0, curl_getinfo($ch, CURLINFO_HEADER_SIZE));
    return [$code, $hdr, substr($res, strlen($hdr))];
};
[$c] = $post(null, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
check($c === 401, 'no token -> 401');
[$c] = $post('mhk_' . str_repeat('0', 48), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
check($c === 401, 'wrong token -> 401');
[$c, $hdr, $body] = $post($tok['token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_submission', 'arguments' => ['examId' => $eid, 'submissionId' => $sid]]]);
check($c === 200 && str_contains($body, $sid), 'valid token -> 200 with the submission');
check(stripos($hdr, 'set-cookie') === false, 'no session cookie is issued');
foreach ([NAME, SURNAME, STUDENT_ID, RECORD] as $needle) {
    check(!str_contains($body, $needle), "HTTP body has no '$needle'");
}
[$c] = $post($tok['token'], ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
check($c === 202, 'notification -> 202');
proc_terminate($proc);

exec('rm -rf ' . escapeshellarg($tmp));
echo $fail === 0 ? "\nALL PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
