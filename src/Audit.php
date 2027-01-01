<?php

/**
 * Append-only audit log of teacher changes: settings, classes, students, assignments, papers, accounts.
 *
 * One JSON object per line in data/audit.jsonl. Written by src/routes/newadmin.php for every
 * successful non-GET API call (see `Audit::before` / `Audit::after`). Only ids, slugs, titles and
 * the NAMES of changed fields are stored: never passwords, keys, student names or record text,
 * because the student list is encrypted at rest and this file is not.
 */
final class Audit
{
    public const KINDS = ['setting', 'class', 'student', 'assignment', 'paper', 'account'];
    private const DEDUPE_SECONDS = 300;

    public static function file(): string
    {
        return Config::dataDir() . '/audit.jsonl';
    }

    /** Call before a mutating request runs: remembers the title of the thing about to change (it may be gone afterwards). */
    public static function before(string $method, array $api): array
    {
        $ctx = ['title' => ''];
        try {
            $a0 = $api[0] ?? '';
            if ($a0 === 'classes' && isset($api[1])) {
                $ctx['title'] = (string)Storage::getClassTitle($api[1]);
            } elseif ($a0 === 'assignments' && isset($api[1]) && $api[1] !== 'options') {
                $ctx['title'] = (string)(Assignments::getAssignment($api[1])['title'] ?? '');
            } elseif ($a0 === 'papers' && isset($api[1])) {
                $ctx['title'] = (string)(Assignments::getContent($api[1])['title'] ?? '');
            } elseif ($a0 === 'teachers' && isset($api[1])) {
                $ctx['title'] = strtolower($api[1]);
            }
        } catch (\Throwable $e) {
            // Labels are best effort; never block the request.
        }
        return $ctx;
    }

    /** Call with the request that just succeeded; records it when it is an audited change. */
    public static function after(string $method, array $api, array $in, $out, array $ctx): void
    {
        try {
            $e = self::describe($method, $api, $in, $out, (string)($ctx['title'] ?? ''));
            if ($e !== null) {
                self::write($e);
            }
        } catch (\Throwable $e) {
            // The log must never break a request.
        }
    }

    /** @return array{kind:string,verb:string,target:string,label:string,detail:string}|null */
    private static function describe(string $method, array $api, array $in, $out, string $title): ?array
    {
        $n = count($api);
        $a0 = $api[0] ?? '';
        $a1 = $api[1] ?? '';
        $fields = static function (array $in, array $skip = []): string {
            $keys = array_values(array_diff(array_keys($in), $skip, ['csrf_token']));
            return implode(', ', array_map('strval', $keys));
        };
        $made = static fn(string $kind, string $verb, string $target, string $label, string $detail = ''): array
            => ['kind' => $kind, 'verb' => $verb, 'target' => $target, 'label' => $label, 'detail' => $detail];
        $outArr = is_array($out) ? $out : [];

        // Settings
        if ($a0 === 'preferences' && $method === 'PUT') {
            return $made('setting', 'update', 'preferences', 'Preferences', $fields($in));
        }
        if ($a0 === 'accounts' && $n === 2 && $a1 === 'settings' && $method === 'PUT') {
            if (array_key_exists('registrationOpen', $in) && !array_key_exists('enabled', $in)) {
                return $made('setting', 'update', 'accounts.registration', 'Student registration', !empty($in['registrationOpen']) ? 'open' : 'closed');
            }
            return $made('setting', 'update', 'accounts.enabled', 'Student accounts', !empty($in['enabled']) ? 'on' : 'off');
        }
        if ($a0 === 'accounts' && $n === 2 && $a1 === 'default-password' && $method === 'PUT') {
            return $made('setting', 'update', 'accounts.defaultPassword', 'Default student password');
        }
        if ($a0 === 'accounts' && $n === 3 && $a1 === 'classes' && $method === 'PUT') {
            return $made('setting', 'update', 'accounts.class', $api[2], !empty($in['requireLogin']) ? 'login required' : 'login not required');
        }
        if ($a0 === 'languages' && $n === 2 && ($method === 'PUT' || $method === 'DELETE')) {
            return $made('setting', 'update', 'language.' . $a1, $a1, $method === 'DELETE' ? 'reset to default' : 'edited');
        }
        if ($a0 === 'storage' && $a1 === 'backup-reminder' && $method === 'PUT') {
            return $made('setting', 'update', 'backupReminder', 'Backup reminder', (string)(int)($in['days'] ?? 0) . ' days');
        }
        if ($a0 === 'migration' && $a1 === 'export' && $method === 'POST') {
            return $made('setting', 'update', 'migration', 'Migration', 'exported');
        }
        if ($a0 === 'migration' && $a1 === 'import' && $n === 3 && $method === 'POST') {
            return $made('setting', 'update', 'migration', 'Migration', 'imported: ' . (int)($outArr['imported'] ?? 0) . ' new, ' . (int)($outArr['replaced'] ?? 0) . ' replaced, ' . (int)($outArr['kept'] ?? 0) . ' kept');
        }
        if ($a0 === 'mcp' && $a1 === 'tokens' && $method === 'POST') {
            return $made('setting', 'update', 'mcp', 'Claude connection', 'token created');
        }
        if ($a0 === 'mcp' && $a1 === 'policies' && $method === 'PUT') {
            return $made('setting', 'update', 'mcp.policies', 'MCP Policies', implode(', ', array_map('strval', array_keys(is_array($in['policies'] ?? null) ? $in['policies'] : []))));
        }
        if ($a0 === 'mcp' && $a1 === 'connections' && $method === 'DELETE') {
            return $made('setting', 'update', 'mcp', 'Claude connection', 'revoked');
        }
        if ($a0 === 'recovery-code' && $a1 === 'regenerate' && $method === 'POST') {
            return $made('setting', 'update', 'recoveryCode', 'Recovery code', 'regenerated');
        }

        // Classes
        if ($a0 === 'classes' && $n === 1 && $method === 'POST') {
            return $made('class', 'create', (string)($outArr['slug'] ?? ''), (string)($in['title'] ?? ''));
        }
        if ($a0 === 'classes' && $n === 2 && $method === 'PUT') {
            return $made('class', 'update', $a1, $title, $fields($in));
        }
        if ($a0 === 'classes' && $n === 2 && $method === 'DELETE') {
            return $made('class', 'delete', $a1, $title);
        }

        // Students (ids only, never names)
        if ($a0 === 'classes' && ($api[2] ?? '') === 'students') {
            if ($n === 3 && $method === 'POST') {
                return $made('student', 'create', $a1, $title, (string)(int)($outArr['added'] ?? $outArr['count'] ?? 0) . ' added');
            }
            if ($n === 4 && $method === 'PUT') {
                return $made('student', 'update', $a1 . '/' . $api[3], $title, 'renamed');
            }
            if ($n === 4 && $method === 'DELETE') {
                return $made('student', 'delete', $a1 . '/' . $api[3], $title);
            }
            if (($api[4] ?? '') === 'records' && in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
                $what = ['POST' => 'record added', 'PUT' => 'record edited', 'DELETE' => 'record deleted'][$method];
                return $made('student', 'update', $a1 . '/' . $api[3], $title, $what);
            }
        }

        // Assignments
        if ($a0 === 'assignments') {
            if ($n === 1 && $method === 'POST') {
                return $made('assignment', 'create', (string)($outArr['id'] ?? ''), (string)($in['title'] ?? ''), (string)($in['type'] ?? 'exam'));
            }
            if ($n === 2 && $method === 'PUT') {
                return $made('assignment', 'update', $a1, $title, $fields($in));
            }
            if ($n === 2 && $method === 'DELETE') {
                return $made('assignment', 'delete', $a1, $title);
            }
            if ($n === 3 && $api[2] === 'publish' && $method === 'POST') {
                return $made('assignment', 'update', $a1, $title, !empty($in['published']) ? 'published' : 'unpublished');
            }
            if ($n === 3 && $api[2] === 'paper' && $method === 'POST') {
                return $made('assignment', 'update', $a1, $title, 'paper attached');
            }
        }

        // Papers
        if ($a0 === 'papers') {
            if ($n === 1 && $method === 'POST') {
                return $made('paper', 'create', (string)($outArr['id'] ?? ''), (string)($in['title'] ?? ''), (string)($in['kind'] ?? 'written'));
            }
            if ($n === 2 && $method === 'PUT') {
                return $made('paper', 'update', $a1, $title, 'variant ' . (string)($in['variant'] ?? 'A'));
            }
            if ($n === 2 && $method === 'DELETE') {
                return $made('paper', 'delete', $a1, $title);
            }
            if ($n === 3 && $api[2] === 'duplicate' && $method === 'POST') {
                return $made('paper', 'create', (string)($outArr['id'] ?? ''), (string)($in['title'] ?? ($title . ' (copy)')), 'copy of ' . $a1);
            }
            if ($n === 3 && $api[2] === 'variants' && $method === 'POST') {
                return $made('paper', 'update', $a1, $title, 'variant ' . (string)($outArr['variant'] ?? '') . ' added');
            }
            if ($n === 4 && $api[2] === 'variants' && $method === 'DELETE') {
                return $made('paper', 'update', $a1, $title, 'variant ' . $api[3] . ' deleted');
            }
            if ($n === 5 && $api[2] === 'variants' && $api[4] === 'import' && $method === 'POST') {
                return $made('paper', 'update', $a1, $title, 'variant ' . $api[3] . ' imported');
            }
        }

        // Accounts: teachers and student accounts (no passwords, no emails)
        if ($a0 === 'account' && $a1 === 'password' && $method === 'POST') {
            return $made('account', 'update', 'teacher.' . (string)Auth::username(), (string)Auth::username(), 'password changed');
        }
        if ($a0 === 'account' && $a1 === 'profile' && $method === 'PUT') {
            return $made('account', 'update', 'teacher.' . (string)Auth::username(), (string)Auth::username(), 'name changed');
        }
        if ($a0 === 'teachers') {
            if ($n === 1 && $method === 'POST') {
                $u = strtolower(trim((string)($in['username'] ?? '')));
                return $made('account', 'create', 'teacher.' . $u, $u, 'teacher');
            }
            if ($n === 2 && $method === 'PUT') {
                $d = [];
                if (trim((string)($in['name'] ?? '')) !== '') {
                    $d[] = 'name';
                }
                if ((string)($in['password'] ?? '') !== '') {
                    $d[] = 'password';
                }
                return $made('account', 'update', 'teacher.' . strtolower($a1), strtolower($a1), implode(', ', $d));
            }
            if ($n === 2 && $method === 'DELETE') {
                return $made('account', 'delete', 'teacher.' . strtolower($a1), strtolower($a1), 'teacher');
            }
        }
        if ($a0 === 'accounts') {
            if ($n === 2 && $a1 === 'import' && $method === 'POST') {
                return $made('account', 'create', 'student-accounts', 'Student accounts', 'imported');
            }
            if ($n === 2 && !in_array($a1, ['settings', 'default-password', 'auto-assign'], true) && $method === 'DELETE') {
                return $made('account', 'delete', 'student.' . $a1, $a1, 'student account');
            }
            if ($n === 3 && $api[2] === 'password' && $method === 'PUT') {
                return $made('account', 'update', 'student.' . $a1, $a1, 'password changed');
            }
            if ($n === 3 && $api[2] === 'link' && $method === 'PUT') {
                return $made('account', 'update', 'student.' . $a1, $a1, empty($in['class']) ? 'unlinked' : 'linked');
            }
        }
        return null;
    }

    private static function write(array $e): void
    {
        $entry = [
            'ts' => time(),
            'user' => (string)Auth::username(),
            'kind' => $e['kind'],
            'verb' => $e['verb'],
            'action' => $e['kind'] . '.' . $e['verb'],
            'target' => mb_substr($e['target'], 0, 200),
            'label' => mb_substr($e['label'], 0, 200),
            'detail' => mb_substr($e['detail'], 0, 300),
        ];
        $path = self::file();
        if (!is_dir(dirname($path))) {
            return;
        }
        $fh = @fopen($path, 'c+');
        if (!$fh) {
            return;
        }
        if (flock($fh, LOCK_EX)) {
            // Autosave-style updates: do not repeat the same entry within a few minutes.
            if ($e['verb'] === 'update') {
                $last = self::lastLine($fh);
                if ($last && ($last['action'] ?? '') === $entry['action'] && ($last['user'] ?? '') === $entry['user']
                    && ($last['target'] ?? '') === $entry['target'] && ($last['detail'] ?? '') === $entry['detail']
                    && $entry['ts'] - (int)($last['ts'] ?? 0) < self::DEDUPE_SECONDS) {
                    flock($fh, LOCK_UN);
                    fclose($fh);
                    return;
                }
            }
            fseek($fh, 0, SEEK_END);
            fwrite($fh, json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            fflush($fh);
            flock($fh, LOCK_UN);
        }
        fclose($fh);
    }

    private static function lastLine($fh): ?array
    {
        $size = fstat($fh)['size'] ?? 0;
        if ($size <= 0) {
            return null;
        }
        $len = min($size, 4096);
        fseek($fh, $size - $len);
        $lines = array_values(array_filter(explode("\n", (string)fread($fh, $len)), fn($l) => trim($l) !== ''));
        $row = $lines ? json_decode((string)end($lines), true) : null;
        return is_array($row) ? $row : null;
    }

    /**
     * Newest first. Filters: kind (one of KINDS), user, q (substring of label/target/detail); the SPA filters client-side with DataTable. Reads at most the last 4 MB.
     *
     * @return array{entries: array<int,array>, total: int}
     */
    public static function read(int $limit = 100, int $offset = 0, string $kind = '', string $user = '', string $q = ''): array
    {
        $path = self::file();
        if (!is_file($path)) {
            return ['entries' => [], 'total' => 0];
        }
        $size = (int)filesize($path);
        $fh = fopen($path, 'rb');
        if (!$fh) {
            return ['entries' => [], 'total' => 0];
        }
        $max = 4 * 1024 * 1024;
        if ($size > $max) {
            fseek($fh, $size - $max);
            fgets($fh); // drop the partial first line
        }
        $rows = [];
        $q = mb_strtolower($q);
        while (($line = fgets($fh)) !== false) {
            $r = json_decode($line, true);
            if (!is_array($r)) {
                continue;
            }
            if ($kind !== '' && ($r['kind'] ?? '') !== $kind) {
                continue;
            }
            if ($user !== '' && ($r['user'] ?? '') !== $user) {
                continue;
            }
            if ($q !== '' && !str_contains(mb_strtolower(($r['label'] ?? '') . ' ' . ($r['target'] ?? '') . ' ' . ($r['detail'] ?? '') . ' ' . ($r['user'] ?? '')), $q)) {
                continue;
            }
            $rows[] = $r;
        }
        fclose($fh);
        $rows = array_reverse($rows);
        return ['entries' => array_slice($rows, max(0, $offset), max(1, min(5000, $limit))), 'total' => count($rows)];
    }
}
