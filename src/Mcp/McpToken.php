<?php

/**
 * Bearer tokens for the MCP endpoint (/mcp). Only a SHA-256 hash is stored, in
 * data/mcp/tokens.json; the plain token is shown once, when it is created with
 * `php tools/mcp-token.php create`. A token can do exactly what the MCP tools
 * allow (read exams and submissions, stage draft marks), nothing else.
 */
final class McpToken
{
    private static function file(): string
    {
        return Config::dataDir() . '/mcp/tokens.json';
    }

    /** @return list<array{id:string,label:string,hash:string,createdAt:int,lastUsedAt:?int}> */
    public static function all(): array
    {
        $data = is_file(self::file()) ? json_decode((string)file_get_contents(self::file()), true) : null;
        return is_array($data) ? array_values($data) : [];
    }

    private static function save(array $tokens): void
    {
        $dir = dirname(self::file());
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $tmp = self::file() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode(array_values($tokens), JSON_PRETTY_PRINT), LOCK_EX);
        chmod($tmp, 0660);
        rename($tmp, self::file());
    }

    /** @return array{id:string,token:string} the plain token is returned only here */
    public static function create(string $label): array
    {
        $token = 'mhk_' . bin2hex(random_bytes(24));
        $id = bin2hex(random_bytes(4));
        $tokens = self::all();
        $tokens[] = ['id' => $id, 'label' => mb_substr(trim($label), 0, 80), 'hash' => hash('sha256', $token), 'createdAt' => time(), 'lastUsedAt' => null];
        self::save($tokens);
        return ['id' => $id, 'token' => $token];
    }

    public static function revoke(string $id): bool
    {
        $tokens = self::all();
        $kept = array_values(array_filter($tokens, fn($t) => $t['id'] !== $id));
        if (count($kept) === count($tokens)) {
            return false;
        }
        self::save($kept);
        return true;
    }

    /** Remembers when a token was last used (written at most every 5 minutes). */
    public static function touch(string $id): void
    {
        $tokens = self::all();
        foreach ($tokens as &$t) {
            if ($t['id'] === $id && time() - (int)($t['lastUsedAt'] ?? 0) > 300) {
                $t['lastUsedAt'] = time();
                self::save($tokens);
                return;
            }
        }
    }

    /** Token id when the bearer token is valid, else null. */
    public static function verify(?string $bearer): ?string
    {
        if ($bearer === null || !preg_match('/^mhk_[a-f0-9]{48}$/', $bearer)) {
            return null;
        }
        $hash = hash('sha256', $bearer);
        $found = null;
        foreach (self::all() as $t) {
            if (hash_equals((string)$t['hash'], $hash)) {
                $found = (string)$t['id'];
            }
        }
        return $found;
    }
}
