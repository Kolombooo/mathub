<?php
// /mcp: Model Context Protocol endpoint (Streamable HTTP, JSON). Included by public/index.php BEFORE
// the session is started: this route never has a session, so it cannot reach anything that needs the
// teacher's login (including the encrypted student records). See src/Mcp/McpGateway.php.

require_once dirname(__DIR__) . '/Mcp/McpToken.php';
require_once dirname(__DIR__) . '/Mcp/McpOAuth.php';
require_once dirname(__DIR__) . '/Mcp/McpDrafts.php';
require_once dirname(__DIR__) . '/Mcp/McpGateway.php';
require_once dirname(__DIR__) . '/Mcp/McpServer.php';

function mcp_reply(int $status, ?array $body = null, array $headers = []): never
{
    http_response_code($status);
    header('Cache-Control: no-store');
    foreach ($headers as $h) {
        header($h);
    }
    if ($body !== null) {
        header('Content-Type: application/json');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'POST') {
    mcp_reply(405, null, ['Allow: POST']);
}
// DNS-rebinding guard: browsers send Origin, MCP clients do not.
if (!empty($_SERVER['HTTP_ORIGIN'])) {
    $originHost = parse_url((string)$_SERVER['HTTP_ORIGIN'], PHP_URL_HOST);
    $thisHost = parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
    if ($originHost === null || $originHost !== $thisHost) {
        mcp_reply(403, ['error' => 'Forbidden origin']);
    }
}

$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$bearer = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : null;
$tokenId = McpToken::verify($bearer) ?? McpOAuth::verifyAccess($bearer);
if ($tokenId === null) {
    // Points OAuth clients (claude.ai) at the discovery document.
    mcp_reply(401, ['error' => 'Invalid or missing bearer token'], ['WWW-Authenticate: Bearer resource_metadata="' . McpOAuth::baseUrl() . '/.well-known/oauth-protected-resource"']);
}

str_starts_with($tokenId, 'oauth:') ? McpOAuth::touch(substr($tokenId, 6)) : McpToken::touch($tokenId);

$raw = (string)file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024);
$msg = json_decode($raw, true);
if (!is_array($msg)) {
    mcp_reply(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);
}

$server = new McpServer($tokenId);
if (array_is_list($msg)) { // batch
    $out = array_values(array_filter(array_map(fn($x) => is_array($x) ? $server->handle($x) : null, $msg)));
    $out === [] ? mcp_reply(202) : mcp_reply(200, $out);
}
$res = $server->handle($msg);
$res === null ? mcp_reply(202) : mcp_reply(200, $res);
