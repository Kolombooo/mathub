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
$files = array_merge(glob($root . '/src/Mcp/*.php'), [$root . '/src/routes/mcp.php', $root . '/src/routes/oauth.php']);
$banned = ['Spr::', 'Spr ', 'Storage::', 'Auth::', '$_SESSION', 'session_start', 'spr.enc', 'spr_keys', 'contentDir', 'rosterOf', 'setRoster', 'studentId', 'studentClass', 'firstName', 'lastName', 'mutateSubmission', 'saveSubmission', 'setSubmissionStudent', 'deleteSubmission'];
foreach ($files as $f) {
    $code = str_replace(['Auth::verifyCredentials(', 'McpOAuth::'], ['VERIFY(', 'MCPOA::'], (string)file_get_contents($f)); // allowed: the Auth call that only checks a password, and our own class name
    // Comments may talk about these; code may not.
    $code = preg_replace('~/\*.*?\*/~s', '', $code);
    $code = preg_replace('~^\s*//.*$~m', '', $code);
    $hits = array_filter($banned, fn($b) => str_contains($code, $b));
    check($hits === [], basename($f) . ' has no banned references' . ($hits ? ': ' . implode(', ', $hits) : ''));
}
$index = (string)file_get_contents($root . '/public/index.php');
check(strpos($index, "'/oauth/'") !== false && strpos($index, "'/oauth/'") < strpos($index, 'session_start();'), '/oauth is dispatched before session_start()');
check(strpos($index, "'/mcp'") !== false && strpos($index, "'/mcp'") < strpos($index, 'session_start();'), '/mcp is dispatched before session_start()');

// ---- 2. Fixture: exam + submission tied to a student, plus canary "records" ----
const NAME = 'Zdenka', SURNAME = 'Canarynova', STUDENT_ID = 'stu_canary_77', CLASS_SLUG = 'class-x', RECORD = 'CANARY-RECORD-TEXT';
file_put_contents($tmp . '/content/class-x/spr.enc', RECORD . ' ' . NAME . ' ' . SURNAME);
file_put_contents($tmp . '/data/spr_keys.json', json_encode(['wrapped' => RECORD]));
$cid = Assignments::createContent('Algebra', Assignments::normalizeQuestions([['type' => 'short_text', 'text' => '2+2?', 'points' => 2, 'accepted' => ['4']], ['type' => 'long_text', 'text' => 'Explain', 'points' => 3]]));
$eid = Assignments::createAssignment('Algebra test', $cid);
Assignments::setRoster($eid, ['class' => CLASS_SLUG, 'students' => [['id' => STUDENT_ID, 'name' => NAME . ' ' . SURNAME]]]);
$sid = Assignments::createSubmission($eid, NAME, SURNAME);
Assignments::setSubmissionStudent($eid, $sid, CLASS_SLUG, STUDENT_ID);
$assignment = Assignments::getAssignment($eid);
$qids = array_column($assignment['questions'], 'id');
Assignments::submit($eid, $sid, ['answers' => [$qids[0] => '4', $qids[1] => 'Because.'], 'events' => [['type' => 'left_page', 'at' => time(), 'detail' => json_encode(['durationSec' => 3])]]], []);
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
    $call('find_submission', ['query' => $sid]),
    $call('find_submission', ['query' => 'zdenka canarynova']),
    $call('find_submission', ['query' => 'ZDĚNKA']),
    $call('find_submission', ['query' => 'nobodyatall']),
];
$all = implode("\n", $out);
foreach ([NAME, SURNAME, STUDENT_ID, CLASS_SLUG, RECORD, 'roster', 'studentId', 'firstName', 'lastName', 'left_page'] as $needle) {
    check(stripos($all, $needle) === false, "no '$needle' in any tool output");
}
check(str_contains($out[3], $sid) && str_contains($out[3], 'Because.'), 'get_submission still returns the id and the answers');
check(str_contains($out[6], $sid) && str_contains($out[7], $sid) && str_contains($out[8], $sid), 'find_submission finds the attempt by id and by name (case and accents ignored)');
check(str_contains($out[9], "matches") && !str_contains($out[9], $sid), 'find_submission with a non-matching name finds nothing');
check(!str_contains($out[7], 'Answer') && !str_contains($out[7], 'Because.'), 'find_submission returns a summary only, no answers');

// ---- 4. The only write is a draft; the submission itself is untouched ----
echo "writes\n";
check(hash_file('sha256', $tmp . '/data/exams/' . $eid . '/submissions/' . $sid . '.json') === $snapshot, 'stage_marks left the submission file byte-identical');
check(McpDrafts::get($eid, $sid)['scores'][$qids[1]] === 2.5, 'draft stored in data/mcp/drafts');
check(str_contains($call('stage_marks', ['examId' => $eid, 'submissionId' => $sid, 'scores' => [$qids[1] => 99]]), 'between 0 and'), 'score above the question maximum is rejected');
check(str_contains($call('stage_marks', ['examId' => $eid, 'submissionId' => $sid, 'scores' => ['nope' => 1]]), 'Unknown question'), 'unknown question id is rejected');
check(str_contains($call('stage_marks', ['examId' => '../x', 'submissionId' => $sid, 'scores' => [$qids[0] => 1]]), 'Unknown submission'), 'path-like exam id is rejected');
$names = array_column(json_decode(json_encode((new ReflectionMethod('McpServer', 'tools'))->invoke(null)), true), 'name');
check($names === ['list_assignments', 'get_assignment', 'list_submissions', 'find_submission', 'get_submission', 'get_submission_image', 'stage_marks'], 'tool list is exactly the expected seven');
check(!isset($server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'get_student_records', 'arguments' => []]])['error']) && str_contains($call('get_student_records', []), 'Unknown tool'), 'a records tool does not exist');

// ---- 4b. MCP Policies: marked submissions can be changed only when the teacher allows it and confirms in chat ----
echo "policies\n";
Assignments::mutateSubmission($eid, $sid, function (array $x) use ($qids): array { $x["status"] = "marked"; $x["scores"] = [$qids[1] => 1]; return $x; });
McpDrafts::delete($eid, $sid);
$markedArgs = ['examId' => $eid, 'submissionId' => $sid, 'scores' => [$qids[1] => 3]];
check(McpPolicies::enabled('stageOnMarked') === false, 'stageOnMarked is off by default');
check(str_contains($call('stage_marks', $markedArgs + ['teacherConfirmed' => true]), 'not allowed changes'), 'marked submission is refused while the policy is off, even with teacherConfirmed');
McpPolicies::update(['stageOnMarked' => true]);
check(str_contains($call('stage_marks', $markedArgs), 'teacherConfirmed'), 'policy on but no teacherConfirmed: refused');
check(str_contains($call('stage_marks', $markedArgs + ['teacherConfirmed' => 'yes']), 'teacherConfirmed'), 'teacherConfirmed must be the boolean true');
check(McpDrafts::get($eid, $sid) === null, 'refusals stage nothing');
$markedSnapshot = hash_file('sha256', $tmp . '/data/exams/' . $eid . '/submissions/' . $sid . '.json');
check(str_contains($call('stage_marks', $markedArgs + ['teacherConfirmed' => true]), 'staged\\": true'), 'policy on and confirmed: draft staged on a marked submission');
check((McpDrafts::get($eid, $sid)['onMarked'] ?? false) === true && McpDrafts::get($eid, $sid)['scores'][$qids[1]] == 3, 'draft is flagged onMarked');
check(hash_file('sha256', $tmp . '/data/exams/' . $eid . '/submissions/' . $sid . '.json') === $markedSnapshot, 'the marked submission itself is still untouched');
Assignments::mutateSubmission($eid, $sid, function (array $x): array { $x['status'] = 'working'; return $x; });
check(str_contains($call('stage_marks', $markedArgs + ['teacherConfirmed' => true]), 'waiting to be marked'), 'working submissions are still refused');
Assignments::mutateSubmission($eid, $sid, function (array $x): array { $x['status'] = 'submitted'; return $x; });
McpPolicies::update(['stageOnMarked' => false]);
check(!is_file($tmp . '/data/mcp/policies.json') || json_decode((string)file_get_contents($tmp . '/data/mcp/policies.json'), true) === [], 'only non-default values are stored');
try { McpPolicies::update(['nope' => true]); check(false, 'unknown policy rejected'); } catch (StorageException $e) { check(true, 'unknown policy rejected'); }
try { McpPolicies::update(['stageOnMarked' => 'yes']); check(false, 'non-boolean value rejected'); } catch (StorageException $e) { check(true, 'non-boolean value rejected'); }
McpDrafts::delete($eid, $sid);

// ---- 4c. Per-task comments and the remaining policies ----
echo "policies (more)\n";
$stage = fn(array $extra) => $call('stage_marks', ['examId' => $eid, 'submissionId' => $sid, 'scores' => [$qids[1] => 2]] + $extra);
check(str_contains($stage(['taskComments' => [$qids[1] => 'Nice working']]), 'Nice working'), 'stage_marks accepts taskComments');
check((McpDrafts::get($eid, $sid)['qComments'][$qids[1]] ?? '') === 'Nice working', 'draft stores per-task comments');
check(str_contains($stage(['taskComments' => ['nope' => 'x']]), 'Unknown question id in taskComments'), 'taskComments with an unknown question is rejected');
Assignments::mutateSubmission($eid, $sid, function (array $x) use ($qids): array { $x['qComments'] = [$qids[0] => 'Teacher says hi']; $x['comment'] = 'Overall note'; return $x; });
$g = $call('get_submission', ['examId' => $eid, 'submissionId' => $sid]);
check(str_contains($g, 'Teacher says hi') && str_contains($g, 'Overall note') && str_contains($g, 'Nice working'), 'get_submission returns recorded task comments, overall comment and staged task comments');
check(Assignments::markFromDraft($eid, $sid, [$qids[0] => 2, $qids[1] => 2], '', [], [$qids[1] => 'Nice working']) && (Assignments::getSubmission($eid, $sid)['qComments'][$qids[1]] ?? '') === 'Nice working' && (Assignments::getSubmission($eid, $sid)['qComments'][$qids[0]] ?? '') === 'Teacher says hi', 'accepting a draft merges its task comments');
Assignments::mutateSubmission($eid, $sid, function (array $x): array { $x['status'] = 'submitted'; return $x; });
McpDrafts::delete($eid, $sid);

McpPolicies::update(['requireRationale' => true]);
check(str_contains($stage([]), 'requires a reason'), 'requireRationale: draft without reasons refused');
check(str_contains($stage(['rationale' => [$qids[1] => 'because']]), 'staged'), 'requireRationale: draft with reasons accepted');
McpPolicies::update(['requireRationale' => false]);

check(str_contains($call('stage_marks', ['examId' => $eid, 'submissionId' => $sid, 'scores' => [$qids[1] => 5]]), 'between 0 and'), 'bonus points refused by default');
McpPolicies::update(['allowBonusPoints' => true]);
check(str_contains($call('stage_marks', ['examId' => $eid, 'submissionId' => $sid, 'scores' => [$qids[1] => 5]]), 'staged') && str_contains($call('stage_marks', ['examId' => $eid, 'submissionId' => $sid, 'scores' => [$qids[1] => 99999]]), 'between 0 and'), 'allowBonusPoints: above the maximum accepted, absurd values still refused');
McpPolicies::update(['allowBonusPoints' => false]);

McpPolicies::update(['maxDraftCharacters' => 10]);
check(str_contains($stage(['comment' => str_repeat('x', 11)]), 'at most 10'), 'maxDraftCharacters: a longer draft is refused');
check(str_contains($stage(['comment' => 'short']), 'staged'), 'maxDraftCharacters: a short draft passes');
McpPolicies::update(['maxDraftCharacters' => 0, 'maxDraftsPerDay' => 2]);
$day = new McpServer('daytoken');
$dayCall = fn() => json_encode($day->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'stage_marks', 'arguments' => ['examId' => $eid, 'submissionId' => $sid, 'scores' => [$qids[1] => 1]]]]));
check(str_contains($dayCall(), 'staged') && str_contains($dayCall(), 'staged') && str_contains($dayCall(), 'daily limit'), 'maxDraftsPerDay: the third draft of a connection is refused');
check(str_contains($stage([]), 'staged'), 'maxDraftsPerDay: another connection has its own count');
McpPolicies::update(['maxDraftsPerDay' => 0]);

$answerText = 'Because.';
McpPolicies::update(['showCorrectAnswers' => false]);
$a = $call('get_assignment', ['examId' => $eid]);
check(!str_contains($a, 'accepted') && !str_contains($a, '"correct') && !str_contains($a, 'autoScores'), 'showCorrectAnswers off: no accepted answers or correct flags in the scheme');
$body = fn(string $tool, array $args) => json_decode(json_decode($call($tool, $args), true)['result']['content'][0]['text'], true);
$off = $body('get_submission', ['examId' => $eid, 'submissionId' => $sid]);
check($off['answers'] !== [] && (array)$off['autoScores'] === [], 'showCorrectAnswers off: answers still readable, autoScores empty');
McpPolicies::update(['showCorrectAnswers' => true]);
$on = $body('get_submission', ['examId' => $eid, 'submissionId' => $sid]);
check(!empty($on['autoScores']), 'showCorrectAnswers on: autoScores present (sanity check for the test above)');
McpPolicies::update(['showCorrectAnswers' => true]);
check(str_contains($call('get_assignment', ['examId' => $eid]), 'accepted'), 'showCorrectAnswers on: accepted answers shown');

McpPolicies::update(['allowNameSearch' => false]);
check(str_contains($call('find_submission', ['query' => 'zdenka']), 'turned off searching by name') && str_contains($call('find_submission', ['query' => $sid]), $sid), 'allowNameSearch off: names refused, ids still work');
McpPolicies::update(['allowNameSearch' => true]);

Assignments::mutateSubmission($eid, $sid, function (array $x): array { $x['status'] = 'working'; return $x; });
check(str_contains($call('get_submission', ['examId' => $eid, 'submissionId' => $sid]), $sid), 'working submissions visible by default');
McpPolicies::update(['hideWorking' => true]);
check(str_contains($call('get_submission', ['examId' => $eid, 'submissionId' => $sid]), 'Unknown submission') && !str_contains($call('list_submissions', ['examId' => $eid, 'status' => 'any']), $sid) && !str_contains($call('find_submission', ['query' => $sid]), '"submissionId"') && str_contains($call('list_submissions', ['examId' => $eid, 'status' => 'working']), 'hidden') && str_contains($call('stage_marks', ['examId' => $eid, 'submissionId' => $sid, 'scores' => [$qids[1] => 1]]), 'Unknown submission'), 'hideWorking: unfinished attempts are invisible everywhere');
McpPolicies::update(['hideWorking' => false]);
Assignments::mutateSubmission($eid, $sid, function (array $x): array { $x['status'] = 'submitted'; return $x; });
McpDrafts::delete($eid, $sid);

// drawings: a fake PNG answer
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
@mkdir($tmp . '/data/exams/' . $eid . '/files', 0775, true);
check(McpPolicies::enabled('allowDrawings') && McpPolicies::enabled('allowNameSearch') && McpPolicies::enabled('showCorrectAnswers'), 'view policies default to today\'s behaviour (on)');
McpPolicies::update(['allowDrawings' => false]);
check(str_contains($call('get_submission_image', ['examId' => $eid, 'submissionId' => $sid, 'file' => 'x.png']), 'No such image'), 'allowDrawings off: images refused');
McpPolicies::update(['allowDrawings' => true]);

// activity log
check(!is_file($tmp . '/data/mcp/activity.jsonl'), 'nothing is logged while logActivity is off');
McpPolicies::update(['logActivity' => true]);
$call('find_submission', ['query' => 'Zdenka Canarynova']);
$call('get_submission', ['examId' => $eid, 'submissionId' => $sid]);
$call('stage_marks', ['examId' => $eid, 'submissionId' => $sid, 'scores' => [$qids[1] => 99], 'comment' => 'SECRET-COMMENT']);
$log = (string)file_get_contents($tmp . '/data/mcp/activity.jsonl');
check(substr_count($log, "\n") === 3 && str_contains($log, 'get_submission') && str_contains($log, $sid) && str_contains($log, '"ok":false'), 'activity log has one line per call, with the result');
foreach ([NAME, SURNAME, 'Canarynova', 'SECRET-COMMENT', 'Because', STUDENT_ID, RECORD] as $needle) {
    check(stripos($log, $needle) === false, "activity log has no '$needle'");
}
check(count(McpActivity::recent()) === 3 && McpActivity::recent()[0]['tool'] === 'stage_marks', 'recent() returns newest first');
McpPolicies::update(['logActivity' => false]);
McpDrafts::delete($eid, $sid);
@unlink($tmp . '/data/mcp/activity.jsonl');
exec('rm -rf ' . escapeshellarg($tmp . '/data/throttle'));

// ---- 5. HTTP: auth, no session cookie, no student data ----
echo "http\n";
$tok = McpToken::create('test');
$port = random_int(20000, 40000);
$env = ['MATHUB_DATA_DIR' => $tmp . '/data', 'MATHUB_CONTENT_DIR' => $tmp . '/content', 'PATH' => getenv('PATH')];
$proc = proc_open([PHP_BINARY, "-S", "127.0.0.1:$port", '-t', $root . '/public', $root . '/public/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root, $env);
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
[$c, $hdr] = $post(null, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
check($c === 401, 'no token -> 401');
check(str_contains($hdr, 'resource_metadata="http://127.0.0.1:' . $port . '/.well-known/oauth-protected-resource"'), '401 points to the OAuth discovery document');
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

echo "oauth\n";
$http = function (string $method, string $url, ?array $form = null, ?array $json = null, array $hdrs = []) use ($port): array {
    $ch = curl_init("http://127.0.0.1:$port$url");
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $hdrs]);
    if ($form !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
    }
    if ($json !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge($hdrs, ['Content-Type: application/json']));
    }
    $res = (string)curl_exec($ch);
    $hsz = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), substr($res, 0, $hsz), substr($res, $hsz)];
};
$b64 = fn(string $x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
[$c, , $body] = $http('GET', '/.well-known/oauth-protected-resource');
check($c === 200 && json_decode($body, true)['resource'] === "http://127.0.0.1:$port/mcp", 'protected resource metadata');
[$c, , $body] = $http('GET', '/.well-known/oauth-authorization-server');
$meta = json_decode($body, true);
check($c === 200 && $meta['code_challenge_methods_supported'] === ['S256'] && str_ends_with($meta['registration_endpoint'], '/oauth/register'), 'authorization server metadata (PKCE S256, registration)');
[$c] = $http('POST', '/oauth/register', null, ['client_name' => 'Evil', 'redirect_uris' => ['http://evil.example/cb']]);
check($c === 400, 'registration rejects non-https, non-loopback redirect URIs');
$redirect = 'https://claude.ai/api/mcp/auth_callback';
[$c, , $body] = $http('POST', '/oauth/register', null, ['client_name' => 'Claude', 'redirect_uris' => [$redirect]]);
$clientId = json_decode($body, true)['client_id'] ?? '';
check($c === 201 && str_starts_with($clientId, 'mhc_'), 'dynamic client registration');
$verifier = $b64(random_bytes(32));
$q = ['client_id' => $clientId, 'redirect_uri' => $redirect, 'response_type' => 'code', 'code_challenge' => $b64(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256', 'state' => 'xyz', 'scope' => '', 'resource' => ''];
[$c, $hdr, $body] = $http('GET', '/oauth/authorize?' . http_build_query($q));
check($c === 200 && str_contains($body, 'Approve') && stripos($hdr, 'set-cookie') === false && stripos($hdr, 'X-Frame-Options: DENY') !== false, 'consent page: no cookie, framing denied');
preg_match('/name="sig" value="([^"]+)"/', $body, $m);
$sig = html_entity_decode($m[1] ?? '');
[$c, , $body] = $http('GET', '/oauth/authorize?' . http_build_query(['redirect_uri' => 'https://evil.example/cb'] + $q));
check($c === 400 && !str_contains($body, 'Approve'), 'unregistered redirect URI is refused, not redirected');
[$c, , $body] = $http('GET', '/oauth/authorize?' . http_build_query(['code_challenge_method' => 'plain'] + $q));
check($c === 302, 'plain PKCE is refused (error redirect)');
[$c, $hdr, $body] = $http('POST', '/oauth/authorize', $q + ['sig' => $sig, 'username' => 'teacher', 'password' => 'wrong']);
check($c === 200 && str_contains($body, 'Wrong username or password') && !str_contains($hdr, 'code='), 'wrong password does not issue a code');
[$c] = $http('POST', '/oauth/authorize', ['state' => 'tampered'] + $q + ['sig' => $sig, 'username' => 'teacher', 'password' => 'changeme']);
check($c === 400, 'tampered form (bad signature) is rejected');
[$c, $hdr] = $http('POST', '/oauth/authorize', $q + ['sig' => $sig, 'username' => 'teacher', 'password' => 'changeme']);
preg_match('/Location: ([^\r\n]+)/i', $hdr, $m);
parse_str((string)parse_url($m[1] ?? '', PHP_URL_QUERY), $cb);
check($c === 302 && str_starts_with($m[1] ?? '', $redirect) && ($cb['state'] ?? '') === 'xyz' && !empty($cb['code']), 'correct password -> redirect with code and state');
check(stripos($hdr, 'set-cookie') === false, 'approving sets no session cookie');
$tokenReq = ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $cb['code'] ?? '', 'redirect_uri' => $redirect, 'code_verifier' => 'wrong' . $verifier];
[$c] = $http('POST', '/oauth/token', $tokenReq);
check($c === 400, 'wrong PKCE verifier is refused');
[$c] = $http('POST', '/oauth/token', ['code_verifier' => $verifier] + $tokenReq);
check($c === 400, 'the code is single-use (burned by the failed attempt)');
[$c, $hdr] = $http('POST', '/oauth/authorize', $q + ['sig' => $sig, 'username' => 'teacher', 'password' => 'changeme']);
preg_match('/Location: ([^\r\n]+)/i', $hdr, $m);
parse_str((string)parse_url($m[1] ?? '', PHP_URL_QUERY), $cb);
[$c, , $body] = $http('POST', '/oauth/token', ['code' => $cb['code'], 'code_verifier' => $verifier] + $tokenReq);
$tk = json_decode($body, true);
check($c === 200 && str_starts_with($tk['access_token'] ?? '', 'mha_') && !empty($tk['refresh_token']), 'code + correct verifier -> tokens');
[$c, , $body] = $post($tk['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_submission', 'arguments' => ['examId' => $eid, 'submissionId' => $sid]]]);
check($c === 200 && str_contains($body, $sid), 'OAuth access token works on /mcp');
foreach ([NAME, SURNAME, STUDENT_ID, RECORD] as $needle) {
    check(!str_contains($body, $needle), "OAuth session body has no '$needle'");
}
[, , $sbody] = $http('GET', '/newadmin/api/session', null, null, ['Authorization: Bearer ' . $tk['access_token']]);
check(json_decode($sbody, true)['authenticated'] === false, 'OAuth token does not log in to the dashboard');
[$c, , $body] = $http('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tk['refresh_token']]);
$tk2 = json_decode($body, true);
check($c === 200 && ($tk2['access_token'] ?? '') !== $tk['access_token'], 'refresh token rotates');
[$c] = $http('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tk['refresh_token']]);
check($c === 400, 'replaying the old refresh token fails');
[$c] = $post($tk2['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
check($c === 401, 'replay revoked the whole grant');

echo "settings api\n";
$jar = tempnam(sys_get_temp_dir(), 'jar');
$api = function (string $method, string $path, ?array $body = null, ?string $csrf = null) use ($port, $jar): array {
    $ch = curl_init("http://127.0.0.1:$port/newadmin/api/$path");
    $h = ['Accept: application/json', 'Content-Type: application/json'] + ($csrf ? [2 => 'X-CSRF-Token: ' . $csrf] : []);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => $h]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $res = (string)curl_exec($ch);
    return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($res, true) ?? []];
};
[$c] = $api('GET', 'mcp');
check($c === 401, 'connections list needs the teacher login');
[, $sess] = $api('GET', 'session');
[$c, $sess] = $api('POST', 'login', ['username' => 'teacher', 'password' => 'changeme'], $sess['csrf']);
$csrf = $sess['csrf'];
[$c, $list] = $api('GET', 'mcp');
$types = array_column($list['connections'] ?? [], 'type');
check($c === 200 && in_array('token', $types, true) && !str_contains(json_encode($list), 'hash') && str_ends_with($list['url'], '/mcp'), 'lists tokens without hashes, plus the /mcp address');
[$c] = $api('POST', 'mcp/tokens', ['label' => 'Claude Code']);
check($c === 400, 'creating a token needs the CSRF token');
[$c, $new] = $api('POST', 'mcp/tokens', ['label' => 'Claude Code'], $csrf);
[$mc] = $post($new['token'] ?? '', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
check($c === 201 && $mc === 200, 'a token created in Settings works on /mcp');
[, $list] = $api('GET', 'mcp');
check(!str_contains(json_encode($list), (string)$new['token']), 'the plain token is never listed again');
[$c] = $api('DELETE', 'mcp/connections/' . $new['id'], [], $csrf);
[$mc] = $post($new['token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
check($c === 200 && $mc === 401, 'removing it in Settings revokes it');
proc_terminate($proc);

exec('rm -rf ' . escapeshellarg($tmp));
echo $fail === 0 ? "\nALL PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
