<?php

/**
 * OAuth 2.1 authorization server for the MCP endpoint: dynamic client registration (RFC 7591),
 * authorization code + PKCE (S256 only), public clients, rotating refresh tokens.
 *
 * Everything is stored in data/mcp/oauth.json; codes and tokens only as SHA-256 hashes.
 * An access token proves "the teacher approved this client for the MCP tools" and nothing else:
 * it is accepted by /mcp only, and carries no session, no login and no student-records key.
 */
final class McpOAuth
{
    public const ACCESS_TTL = 3600;
    public const REFRESH_TTL = 2592000; // 30 days
    private const CODE_TTL = 300;
    private const MAX_CLIENTS = 100;

    private static function file(): string
    {
        return Config::dataDir() . '/mcp/oauth.json';
    }

    private static function empty(): array
    {
        return ['clients' => [], 'codes' => [], 'access' => [], 'refresh' => [], 'families' => []];
    }

    /** Locked read-modify-write; $fn gets the state by reference and may return a value. */
    private static function update(callable $fn)
    {
        $dir = dirname(self::file());
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $lock = fopen(self::file() . '.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            $state = self::read();
            $result = $fn($state);
            $now = time();
            foreach (['codes', 'access', 'refresh'] as $k) {
                $state[$k] = array_filter($state[$k], fn($x) => (int)$x['exp'] > $now);
            }
            $tmp = self::file() . '.' . bin2hex(random_bytes(4)) . '.tmp';
            file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT));
            chmod($tmp, 0660);
            rename($tmp, self::file());
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function read(): array
    {
        $d = is_file(self::file()) ? json_decode((string)file_get_contents(self::file()), true) : null;
        return is_array($d) ? $d + self::empty() : self::empty();
    }

    private static function h(string $v): string
    {
        return hash('sha256', $v);
    }

    /** Public base URL (issuer). Set MATHUB_PUBLIC_URL behind a proxy; otherwise derived from the request. */
    public static function baseUrl(): string
    {
        $fixed = getenv('MATHUB_PUBLIC_URL');
        if (is_string($fixed) && $fixed !== '') {
            return rtrim($fixed, '/');
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        return ($https ? 'https' : 'http') . '://' . preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    }

    // ---------- Clients ----------

    /** Redirect URIs must be https, or http on loopback (native clients). No fragments. */
    public static function validRedirectUri(string $uri): bool
    {
        $p = parse_url($uri);
        if ($p === false || empty($p['scheme']) || empty($p['host']) || isset($p['fragment']) || isset($p['user'])) {
            return false;
        }
        if ($p['scheme'] === 'https') {
            return true;
        }
        return $p['scheme'] === 'http' && in_array($p['host'], ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** @return array{client_id:string} */
    public static function register(string $name, array $redirectUris): array
    {
        $id = 'mhc_' . bin2hex(random_bytes(12));
        $name = mb_substr(trim(strip_tags($name)), 0, 80) ?: 'MCP client';
        self::update(function (array &$s) use ($id, $name, $redirectUris) {
            if (count($s['clients']) >= self::MAX_CLIENTS) {
                // Make room by dropping the oldest client that nobody ever approved; one in use is never evicted,
                // so a flood of registrations cannot cut off the real connection.
                $used = array_column($s['families'], 'client');
                uasort($s['clients'], fn($a, $b) => $a['createdAt'] <=> $b['createdAt']);
                $dropped = false;
                foreach (array_keys($s['clients']) as $cid) {
                    if (!in_array($cid, $used, true)) {
                        unset($s['clients'][$cid]);
                        $dropped = true;
                        break;
                    }
                }
                if (!$dropped) {
                    throw new RuntimeException('Too many registered clients.');
                }
            }
            $s['clients'][$id] = ['name' => $name, 'redirectUris' => array_values($redirectUris), 'createdAt' => time()];
        });
        return ['client_id' => $id];
    }

    public static function client(string $id): ?array
    {
        $c = self::read()['clients'][$id] ?? null;
        return is_array($c) ? $c : null;
    }

    // ---------- Authorization codes ----------

    public static function issueCode(string $clientId, string $redirectUri, string $challenge): string
    {
        $code = bin2hex(random_bytes(24));
        self::update(function (array &$s) use ($code, $clientId, $redirectUri, $challenge) {
            $s['codes'][self::h($code)] = ['client' => $clientId, 'redirectUri' => $redirectUri, 'challenge' => $challenge, 'exp' => time() + self::CODE_TTL];
        });
        return $code;
    }

    /** @return array{access_token:string,token_type:string,expires_in:int,refresh_token:string,scope:string}|null */
    public static function exchangeCode(string $clientId, string $code, string $redirectUri, string $verifier): ?array
    {
        return self::update(function (array &$s) use ($clientId, $code, $redirectUri, $verifier) {
            $key = self::h($code);
            $c = $s['codes'][$key] ?? null;
            unset($s['codes'][$key]); // single use, even when the checks below fail
            if ($c === null || $c['client'] !== $clientId || $c['redirectUri'] !== $redirectUri || (int)$c['exp'] < time()) {
                return null;
            }
            if (!preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)) {
                return null;
            }
            $calc = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if (!hash_equals($c['challenge'], $calc)) {
                return null;
            }
            $family = bin2hex(random_bytes(6));
            $s['families'][$family] = ['client' => $clientId, 'createdAt' => time()];
            return self::mint($s, $family, $clientId);
        });
    }

    /** Rotating refresh: the old refresh token dies; presenting a used one revokes the whole grant. */
    public static function refresh(string $clientId, string $refreshToken): ?array
    {
        return self::update(function (array &$s) use ($clientId, $refreshToken) {
            $key = self::h($refreshToken);
            $r = $s['refresh'][$key] ?? null;
            if ($r === null || $r['client'] !== $clientId || (int)$r['exp'] < time()) {
                return null;
            }
            if (!empty($r['used'])) {
                self::dropFamily($s, $r['family']);
                return null;
            }
            $s['refresh'][$key]['used'] = true;
            $s['refresh'][$key]['exp'] = time() + 3600; // keep briefly to detect replay
            return self::mint($s, $r['family'], $clientId);
        });
    }

    private static function mint(array &$s, string $family, string $clientId): array
    {
        $access = 'mha_' . bin2hex(random_bytes(24));
        $refresh = 'mhr_' . bin2hex(random_bytes(24));
        $s['access'][self::h($access)] = ['family' => $family, 'client' => $clientId, 'exp' => time() + self::ACCESS_TTL];
        $s['refresh'][self::h($refresh)] = ['family' => $family, 'client' => $clientId, 'exp' => time() + self::REFRESH_TTL];
        return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => 'mathub:grade'];
    }

    private static function dropFamily(array &$s, string $family): void
    {
        foreach (['access', 'refresh'] as $k) {
            $s[$k] = array_filter($s[$k], fn($x) => $x['family'] !== $family);
        }
        unset($s['families'][$family]);
    }

    // ---------- Use and management ----------

    /** Token id ("oauth:<family>") when the access token is valid, else null. */
    public static function verifyAccess(?string $bearer): ?string
    {
        if ($bearer === null || !preg_match('/^mha_[a-f0-9]{48}$/', $bearer)) {
            return null;
        }
        $a = self::read()['access'][self::h($bearer)] ?? null;
        return $a !== null && (int)$a['exp'] > time() ? 'oauth:' . $a['family'] : null;
    }

    /** Remembers when an approval was last used (written at most every 5 minutes). */
    public static function touch(string $family): void
    {
        $f = self::read()['families'][$family] ?? null;
        if ($f === null || time() - (int)($f['lastUsedAt'] ?? 0) <= 300) {
            return;
        }
        self::update(function (array &$s) use ($family) {
            if (isset($s['families'][$family])) {
                $s['families'][$family]['lastUsedAt'] = time();
            }
        });
    }

    /** @return list<array{id:string,client:string,createdAt:int,lastUsedAt:?int}> */
    public static function grants(): array
    {
        $s = self::read();
        $out = [];
        foreach ($s['families'] as $id => $f) {
            $out[] = ['id' => (string)$id, 'client' => (string)($s['clients'][$f['client']]['name'] ?? $f['client']), 'createdAt' => (int)$f['createdAt'], 'lastUsedAt' => isset($f['lastUsedAt']) ? (int)$f['lastUsedAt'] : null];
        }
        return $out;
    }

    public static function revokeGrant(string $family): bool
    {
        return (bool)self::update(function (array &$s) use ($family) {
            $had = isset($s['families'][$family]);
            self::dropFamily($s, $family);
            return $had;
        });
    }

    // ---------- Stateless form signing (no session on the consent page) ----------

    private static function secret(): string
    {
        $f = Config::dataDir() . '/mcp/oauth_secret';
        if (!is_file($f)) {
            if (!is_dir(dirname($f))) {
                mkdir(dirname($f), 0770, true);
            }
            file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);
            chmod($f, 0660);
        }
        return (string)file_get_contents($f);
    }

    public static function sign(array $params): string
    {
        $exp = time() + 900;
        ksort($params);
        return $exp . '.' . hash_hmac('sha256', $exp . json_encode($params), self::secret());
    }

    public static function checkSignature(array $params, string $sig): bool
    {
        [$exp, $mac] = array_pad(explode('.', $sig, 2), 2, '');
        if (!ctype_digit($exp) || (int)$exp < time()) {
            return false;
        }
        ksort($params);
        return hash_equals(hash_hmac('sha256', $exp . json_encode($params), self::secret()), $mac);
    }

    /** Failed-password throttle: 8 failures per 15 minutes per client address. */
    public static function throttled(string $ip, bool $recordFailure = false): bool
    {
        $f = Config::dataDir() . '/mcp/throttle.json';
        if (!is_dir(dirname($f))) {
            mkdir(dirname($f), 0770, true);
        }
        $fh = fopen($f, 'c+');
        flock($fh, LOCK_EX);
        $d = json_decode((string)stream_get_contents($fh), true);
        $d = is_array($d) ? $d : [];
        $now = time();
        $key = hash('sha256', $ip);
        $d = array_filter($d, fn($list) => array_filter($list, fn($t) => $t > $now - 900));
        $list = array_values(array_filter($d[$key] ?? [], fn($t) => $t > $now - 900));
        if ($recordFailure) {
            $list[] = $now;
        }
        $d[$key] = $list;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($d));
        flock($fh, LOCK_UN);
        fclose($fh);
        return count($list) >= 8;
    }
}
