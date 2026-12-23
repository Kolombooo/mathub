<?php
// Manage MCP bearer tokens.  php tools/mcp-token.php create "Claude" | list | revoke <id>
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/vendor/autoload.php';

$cmd = $argv[1] ?? '';
if ($cmd === 'create') {
    $t = McpToken::create($argv[2] ?? 'Claude');
    echo "Token id: {$t['id']}\nToken (shown once, store it safely):\n{$t['token']}\n";
} elseif ($cmd === 'list') {
    foreach (McpToken::all() as $t) {
        echo "{$t['id']}  token  {$t['label']}  created " . date('Y-m-d H:i', (int)$t['createdAt']) . "\n";
    }
    foreach (McpOAuth::grants() as $g) {
        echo "{$g['id']}  oauth  {$g['client']}  approved " . date('Y-m-d H:i', $g['createdAt']) . "\n";
    }
} elseif ($cmd === 'revoke' && isset($argv[2])) {
    echo (McpToken::revoke($argv[2]) || McpOAuth::revokeGrant($argv[2])) ? "Revoked.\n" : "No such token.\n";
} else {
    fwrite(STDERR, "Usage: php tools/mcp-token.php create [label] | list | revoke <id>\n");
    exit(1);
}
