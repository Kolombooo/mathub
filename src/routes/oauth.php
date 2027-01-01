<?php
// OAuth endpoints for the MCP server: discovery, dynamic client registration, consent, token.
// Included by public/index.php BEFORE the session is started. This file never starts a session: the
// consent page asks for the teacher's password itself (Auth::verifyCredentials), so approving a
// client never logs anybody in and never unlocks the encrypted student records.

require_once dirname(__DIR__) . '/Mcp/McpOAuth.php';

function oa_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function oa_err(string $error, string $description, int $status = 400): never
{
    oa_json(['error' => $error, 'error_description' => $description], $status);
}

function oa_e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function oa_body(): array
{
    $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
    if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false) {
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }
    return $_POST;
}

$base = McpOAuth::baseUrl();
$path = rtrim((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ---- Discovery -----------------------------------------------------------------------------
if ($method === 'GET' && str_starts_with($path, '/.well-known/oauth-protected-resource')) {
    oa_json(['resource' => $base . '/mcp', 'authorization_servers' => [$base], 'bearer_methods_supported' => ['header'], 'scopes_supported' => ['mathub:grade']]);
}
if ($method === 'GET' && str_starts_with($path, '/.well-known/oauth-authorization-server')) {
    oa_json([
        'issuer' => $base,
        'authorization_endpoint' => $base . '/oauth/authorize',
        'token_endpoint' => $base . '/oauth/token',
        'registration_endpoint' => $base . '/oauth/register',
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none'],
        'scopes_supported' => ['mathub:grade'],
    ]);
}

// ---- Dynamic client registration (public clients only) -------------------------------------
if ($path === '/oauth/register') {
    $method === 'POST' || oa_err('invalid_request', 'POST only', 405);
    $in = oa_body();
    $uris = array_values(array_filter((array)($in['redirect_uris'] ?? []), 'is_string'));
    if ($uris === [] || count($uris) > 5 || array_filter($uris, fn($u) => !McpOAuth::validRedirectUri($u))) {
        oa_err('invalid_redirect_uri', 'Provide 1-5 https (or loopback http) redirect URIs.');
    }
    // Registration is open by design (clients register themselves), so it is rate limited per address.
    if (!Throttle::allow('oauth-register', ClientIp::get(), 20, 3600)) {
        oa_err('temporarily_unavailable', 'Too many registrations. Try again later.', 429);
    }
    try {
        $client = McpOAuth::register((string)($in['client_name'] ?? ''), $uris);
    } catch (RuntimeException $e) {
        oa_err('temporarily_unavailable', 'Too many registered clients.', 503);
    }
    oa_json([
        'client_id' => $client['client_id'],
        'client_name' => (string)($in['client_name'] ?? ''),
        'redirect_uris' => $uris,
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ], 201);
}

// ---- Token ---------------------------------------------------------------------------------
if ($path === '/oauth/token') {
    $method === 'POST' || oa_err('invalid_request', 'POST only', 405);
    $in = oa_body();
    $s = fn(string $k): string => is_string($in[$k] ?? null) ? $in[$k] : '';
    $grant = $s('grant_type');
    if ($grant === 'authorization_code') {
        $t = McpOAuth::exchangeCode($s('client_id'), $s('code'), $s('redirect_uri'), $s('code_verifier'));
    } elseif ($grant === 'refresh_token') {
        $t = McpOAuth::refresh($s('client_id'), $s('refresh_token'));
    } else {
        oa_err('unsupported_grant_type', 'Use authorization_code or refresh_token.');
    }
    $t === null && oa_err('invalid_grant', 'The code or refresh token is invalid, expired or already used.');
    oa_json($t);
}

// ---- Authorization (consent page) ----------------------------------------------------------
if ($path === '/oauth/authorize') {
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");
    header('Cache-Control: no-store');
    $q = $method === 'POST' ? $_POST : $_GET;
    $p = [];
    foreach (['client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource'] as $k) {
        $p[$k] = isset($q[$k]) && is_string($q[$k]) ? $q[$k] : '';
    }
    $client = McpOAuth::client($p['client_id']);
    // Problems with the client or redirect URI are shown here; we never redirect to an unverified URI.
    $page = function (string $body, int $status = 200) {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>MatHub</title>'
            . '<style>body{font:16px/1.5 system-ui,sans-serif;max-width:30rem;margin:3rem auto;padding:0 1rem;color:#1f2328}h1{font-size:1.4rem}ul{padding-left:1.2rem}input{display:block;width:100%;box-sizing:border-box;padding:.5rem;margin:.25rem 0 1rem;font:inherit}button{font:inherit;padding:.5rem 1rem;margin-right:.5rem;cursor:pointer}.err{color:#b42318}.muted{color:#59636e;font-size:.9rem}</style></head><body>' . $body . '</body></html>';
        exit;
    };
    if ($client === null || !in_array($p['redirect_uri'], $client['redirectUris'], true)) {
        $page('<h1>Cannot connect</h1><p class="err">This app is not registered, or its redirect address does not match. Nothing was shared.</p>', 400);
    }
    $back = function (array $extra) use ($p): never {
        $sep = str_contains($p['redirect_uri'], '?') ? '&' : '?';
        header('Location: ' . $p['redirect_uri'] . $sep . http_build_query($extra + ($p['state'] !== '' ? ['state' => $p['state']] : [])));
        exit;
    };
    if ($p['response_type'] !== 'code') {
        $back(['error' => 'unsupported_response_type']);
    }
    if ($p['code_challenge_method'] !== 'S256' || !preg_match('/^[A-Za-z0-9\-_]{43}$/', $p['code_challenge'])) {
        $back(['error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required.']);
    }
    if ($p['resource'] !== '' && rtrim($p['resource'], '/') !== $base . '/mcp') {
        $back(['error' => 'invalid_target']);
    }

    $error = '';
    if ($method === 'POST') {
        $ip = ClientIp::get();
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $sig = is_string($_POST['sig'] ?? null) ? $_POST['sig'] : '';
        if (($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) || !McpOAuth::checkSignature($p, $sig)) {
            $page('<h1>Request expired</h1><p>Go back to Claude and start the connection again.</p>', 400);
        }
        if (isset($_POST['deny'])) {
            $back(['error' => 'access_denied']);
        }
        if (McpOAuth::throttled($ip)) {
            $error = 'Too many failed attempts. Try again in 15 minutes.';
        } elseif (!Auth::verifyCredentials((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''))) {
            McpOAuth::throttled($ip, true);
            $error = 'Wrong username or password.';
        } else {
            $back(['code' => McpOAuth::issueCode($p['client_id'], $p['redirect_uri'], $p['code_challenge'])]);
        }
    }

    $hidden = '';
    foreach ($p as $k => $v) {
        $hidden .= '<input type="hidden" name="' . oa_e($k) . '" value="' . oa_e($v) . '">';
    }
    $host = (string)parse_url($p['redirect_uri'], PHP_URL_HOST);
    $page(
        '<h1>Connect ' . oa_e($client['name']) . ' to MatHub?</h1>'
        . '<p class="muted">It will return you to <b>' . oa_e($host) . '</b> (<code>' . oa_e($p['redirect_uri']) . '</code>). The app name is chosen by the app itself and is not verified: only continue if you started this from your own Claude and that address is the one you expect.</p>'
        . '<p>This app will be able to:</p><ul><li>read your assignments and the <b>anonymous</b> submissions (no names)</li><li>save <b>draft</b> marks that you review and record yourself</li></ul>'
        . '<p>It cannot record marks, and it cannot see student records or names.</p>'
        . ($error !== '' ? '<p class="err">' . oa_e($error) . '</p>' : '')
        . '<form method="post" action="/oauth/authorize" autocomplete="off">' . $hidden . '<input type="hidden" name="sig" value="' . oa_e(McpOAuth::sign($p)) . '">'
        . '<label>Teacher username<input name="username" autocomplete="username" required></label>'
        . '<label>Password<input name="password" type="password" autocomplete="current-password" required></label>'
        . '<button type="submit">Approve</button><button type="submit" name="deny" value="1" formnovalidate>Deny</button></form>'
        . '<p class="muted">You can revoke access any time with <code>php tools/mcp-token.php revoke &lt;id&gt;</code>.</p>'
    );
}

http_response_code(404);
