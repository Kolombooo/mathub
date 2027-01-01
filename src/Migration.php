<?php

/**
 * Migration: moves a whole MatHub (content/ and data/, including access tokens, OAuth state and the
 * wrapped student-record keys) to another instance.
 *
 * The export is ONE encrypted file. Layout: "MHMIG1" + Argon2id salt + libsodium secretstream header,
 * then length-prefixed secretstream chunks. The key comes from a passphrase the teacher chooses, so
 * the file is useless without it. The plaintext inside is a simple stream of entries
 * (no ZIP, so no extension is needed): 'F' + path + size + bytes ... 'E'.
 *
 * Importing is two steps. analyze() decrypts the file into a private staging folder and compares it
 * with this instance item by item (a class, a paper, an assignment with its submissions, the accounts
 * and keys ...). Items that only exist in the file are new, equal ones are ignored, different ones are
 * conflicts. apply() then takes the teacher's choice per conflict: keep the current item or take the
 * migrated one. Anything replaced is moved into data/migrations/undo-<time>/ first.
 */
final class Migration
{
    private const MAGIC = 'MHMIG1';
    private const CHUNK = 1048576;
    private const MANIFEST = 'mathub-migration.json';
    public const MIN_PASSPHRASE = 10;

    /** data/ entries that are never migrated (live state of this machine, or the migration's own files). */
    private const SKIP_DIRS = ['sessions', 'throttle', 'migrations'];
    private const SKIP_FILES = ['backup.json', 'mcp/throttle.json'];

    // ---- Paths -------------------------------------------------------------------------------------

    private static function root(string $which): string
    {
        return $which === 'content' ? Config::contentDir() : Config::dataDir();
    }

    private static function workDir(): string
    {
        $d = Config::dataDir() . '/migrations';
        if (!is_dir($d)) {
            @mkdir($d, 0700, true);
        }
        return $d;
    }

    private static function validId(string $id): bool
    {
        return (bool)preg_match('/^[a-f0-9]{24}$/', $id);
    }

    private static function stagingDir(string $id): string
    {
        return self::workDir() . '/staging-' . $id;
    }

    // ---- Walking files -----------------------------------------------------------------------------

    /** Files of content/ and data/ as [relative path (content/..., data/...) => disk path], without skipped ones. */
    private static function treeFiles(string $contentRoot, string $dataRoot): \Generator
    {
        foreach ([['content', $contentRoot], ['data', $dataRoot]] as [$name, $dir]) {
            if (!is_dir($dir)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY);
            foreach ($it as $f) {
                if (!$f->isFile() || $f->isLink()) {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
                $base = basename($rel);
                if ($base === '.htaccess' || str_ends_with($base, '.lock') || str_ends_with($base, '.tmp')) {
                    continue;
                }
                if ($name === 'data') {
                    $top = explode('/', $rel)[0];
                    if (in_array($top, self::SKIP_DIRS, true) || in_array($rel, self::SKIP_FILES, true) || ($top === $base && $base[0] === '.')) {
                        continue;
                    }
                }
                yield $name . '/' . $rel => $f->getPathname();
            }
        }
    }

    // ---- Encrypted stream --------------------------------------------------------------------------

    private static function deriveKey(string $passphrase, string $salt): string
    {
        return sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $passphrase, $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }

    /** Streams everything to the browser as one encrypted file. */
    public static function export(string $passphrase): void
    {
        if (mb_strlen($passphrase) < self::MIN_PASSPHRASE) {
            throw new StorageException(I18n::ui('The migration key must be at least {n} characters.', ['n' => self::MIN_PASSPHRASE]));
        }
        @set_time_limit(0);
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $key = self::deriveKey($passphrase, $salt);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        sodium_memzero($key);

        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="mathub-migration-' . date('Y-m-d-His') . '.mhmig"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        echo self::MAGIC . $salt . $header;

        $buf = '';
        $flush = function (bool $final) use (&$buf, &$state): void {
            while (strlen($buf) >= self::CHUNK || ($final && $buf !== '')) {
                $piece = substr($buf, 0, self::CHUNK);
                $buf = (string)substr($buf, strlen($piece));
                $last = $final && $buf === '';
                $c = sodium_crypto_secretstream_xchacha20poly1305_push($state, $piece, '', $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                echo pack('N', strlen($c)) . $c;
                flush();
            }
        };
        $entry = function (string $path, int $size) use (&$buf): void {
            $buf .= 'F' . pack('n', strlen($path)) . $path . pack('J', $size);
        };

        $manifest = json_encode(['format' => 1, 'app' => 'mathub', 'createdAt' => time(), 'host' => (string)($_SERVER['HTTP_HOST'] ?? '')]);
        $entry(self::MANIFEST, strlen($manifest));
        $buf .= $manifest;
        foreach (self::treeFiles(self::root('content'), self::root('data')) as $rel => $path) {
            $fh = @fopen($path, 'rb');
            if ($fh === false) {
                continue;
            }
            $size = (int)filesize($path);
            $entry($rel, $size);
            $left = $size;
            while ($left > 0) {
                $data = fread($fh, min(262144, $left));
                if ($data === false || $data === '') {
                    $buf .= str_repeat("\0", $left); // file shrank while reading: keep the stream consistent
                    break;
                }
                $left -= strlen($data);
                $buf .= $data;
                $flush(false);
            }
            fclose($fh);
        }
        $buf .= 'E';
        $flush(true);
    }

    // ---- Import, step 1: decrypt and compare -------------------------------------------------------

    /**
     * Decrypts $file into a staging folder and returns the report.
     *
     * @return array<string,mixed>
     */
    public static function analyze(string $file, string $passphrase): array
    {
        @set_time_limit(0);
        self::prune();
        $in = @fopen($file, 'rb');
        if ($in === false) {
            throw new StorageException(I18n::ui('The file could not be read.'));
        }
        $id = bin2hex(random_bytes(12));
        $stage = self::stagingDir($id);
        try {
            $head = (string)fread($in, strlen(self::MAGIC) + SODIUM_CRYPTO_PWHASH_SALTBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $hl = strlen(self::MAGIC) + SODIUM_CRYPTO_PWHASH_SALTBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
            if (strlen($head) !== $hl || !str_starts_with($head, self::MAGIC)) {
                throw new StorageException(I18n::ui('This is not a MatHub migration file.'));
            }
            $salt = substr($head, strlen(self::MAGIC), SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $hdr = substr($head, strlen(self::MAGIC) + SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $key = self::deriveKey($passphrase, $salt);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($hdr, $key);
            sodium_memzero($key);

            $buf = '';
            $eof = false;
            $seen = false;
            $need = function (int $n) use (&$buf, &$eof, &$state, &$seen, $in): string {
                while (strlen($buf) < $n && !$eof) {
                    $lenRaw = fread($in, 4);
                    if ($lenRaw === false || strlen($lenRaw) === 0) {
                        $eof = true;
                        break;
                    }
                    $len = strlen($lenRaw) === 4 ? (int)unpack('N', $lenRaw)[1] : 0;
                    if ($len < 17 || $len > self::CHUNK + 64) {
                        throw new StorageException(I18n::ui('The migration file is damaged.'));
                    }
                    $c = '';
                    while (strlen($c) < $len) {
                        $part = fread($in, $len - strlen($c));
                        if ($part === false || $part === '') {
                            throw new StorageException(I18n::ui('The migration file is damaged.'));
                        }
                        $c .= $part;
                    }
                    $r = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $c);
                    if ($r === false) {
                        throw new StorageException(!$seen ? I18n::ui('Wrong migration key, or not a MatHub migration file.') : I18n::ui('The migration file is damaged.'));
                    }
                    $seen = true;
                    $buf .= $r[0];
                    if ($r[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                        $eof = true;
                    }
                }
                if (strlen($buf) < $n) {
                    throw new StorageException(I18n::ui('The migration file is damaged.'));
                }
                $out = substr($buf, 0, $n);
                $buf = (string)substr($buf, $n);
                return $out;
            };

            @mkdir($stage, 0700, true);
            $manifest = null;
            $files = 0;
            $done = false;
            while (!$done) {
                $type = $need(1);
                if ($type === 'E') {
                    $done = true;
                    break;
                }
                if ($type !== 'F') {
                    throw new StorageException(I18n::ui('The migration file is damaged.'));
                }
                $plen = (int)unpack('n', $need(2))[1];
                $path = $need($plen);
                $size = (int)unpack('J', $need(8))[1];
                if ($path === self::MANIFEST) {
                    $manifest = json_decode($need($size), true);
                    continue;
                }
                $target = self::safeTarget($stage, $path);
                if ($target === null) {
                    throw new StorageException(I18n::ui('The migration file is damaged.'));
                }
                if (!is_dir(dirname($target))) {
                    mkdir(dirname($target), 0700, true);
                }
                $out = fopen($target, 'wb');
                $left = $size;
                while ($left > 0) {
                    $part = $need(min(262144, $left));
                    fwrite($out, $part);
                    $left -= strlen($part);
                }
                fclose($out);
                $files++;
            }
            if (!is_array($manifest) || ($manifest['app'] ?? '') !== 'mathub') {
                throw new StorageException(I18n::ui('This is not a MatHub migration file.'));
            }
        } catch (\Throwable $e) {
            fclose($in);
            self::rrmdir($stage);
            throw $e;
        }
        fclose($in);

        $report = self::compare($stage);
        $report['id'] = $id;
        $report['source'] = ['createdAt' => (int)($manifest['createdAt'] ?? 0), 'host' => (string)($manifest['host'] ?? ''), 'files' => $files];
        file_put_contents($stage . '/report.json', json_encode($report));
        return $report;
    }

    /** Staging path for an archive entry, or null when the name could escape the folder. */
    private static function safeTarget(string $stage, string $path): ?string
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/') || preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            return null;
        }
        if (!preg_match('#^(content|data)/#', $path)) {
            return null;
        }
        return $stage . '/' . $path;
    }

    public static function report(string $id): ?array
    {
        if (!self::validId($id)) {
            return null;
        }
        $f = self::stagingDir($id) . '/report.json';
        $r = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        return is_array($r) ? $r : null;
    }

    public static function discard(string $id): void
    {
        if (self::validId($id)) {
            self::rrmdir(self::stagingDir($id));
        }
    }

    /** Removes abandoned staging folders (1 hour) and old undo copies (30 days). */
    private static function prune(): void
    {
        foreach (glob(self::workDir() . '/staging-*', GLOB_ONLYDIR) ?: [] as $d) {
            if (filemtime($d) < time() - 3600) {
                self::rrmdir($d);
            }
        }
        foreach (glob(self::workDir() . '/undo-*', GLOB_ONLYDIR) ?: [] as $d) {
            if (filemtime($d) < time() - 30 * 86400) {
                self::rrmdir($d);
            }
        }
    }

    // ---- Items and comparison ----------------------------------------------------------------------

    /** @return array<string,string> relative path => disk path, for one root that is laid out as content/ + data/. */
    private static function indexOf(string $contentRoot, string $dataRoot): array
    {
        return iterator_to_array(self::treeFiles($contentRoot, $dataRoot));
    }

    /**
     * The things that can be chosen between. Each item lists the path prefixes it owns ("content/x/",
     * "data/exams/y/", or an exact file) and prefixes it leaves to another item.
     *
     * @param array<string,string> $a files of this instance
     * @param array<string,string> $b files of the migration
     * @return array<string,array{kind:string,label:string,own:string[],except:string[]}>
     */
    private static function defineItems(array $a, array $b): array
    {
        $items = [];
        $names = [];
        foreach ([$a, $b] as $idx) {
            foreach (array_keys($idx) as $p) {
                $parts = explode('/', $p);
                if ($parts[0] === 'content' && count($parts) > 2) {
                    $names['class:' . $parts[1]] = true;
                } elseif ($parts[0] === 'data' && count($parts) > 2 && $parts[1] === 'exam_contents') {
                    $names['paper:' . preg_replace('/\.json$/', '', $parts[2])] = true;
                } elseif ($parts[0] === 'data' && count($parts) > 3 && $parts[1] === 'exams') {
                    $names['assignment:' . $parts[2]] = true;
                } elseif ($parts[0] === 'data' && count($parts) > 4 && $parts[1] === 'mcp' && $parts[2] === 'drafts') {
                    $names['assignment:' . $parts[3]] = true;
                }
            }
        }
        ksort($names);
        foreach (array_keys($names) as $k) {
            [$kind, $name] = explode(':', $k, 2);
            if ($kind === 'class') {
                $items[$k] = ['kind' => 'class', 'label' => $name, 'own' => ['content/' . $name . '/'], 'except' => ['content/' . $name . '/spr.enc']];
            } elseif ($kind === 'paper') {
                $items[$k] = ['kind' => 'paper', 'label' => $name, 'own' => ['data/exam_contents/' . $name . '.json'], 'except' => []];
            } else {
                $items[$k] = ['kind' => 'assignment', 'label' => $name, 'own' => ['data/exams/' . $name . '/', 'data/mcp/drafts/' . $name . '/'], 'except' => []];
            }
        }
        // Accounts and keys travel together with the encrypted student records: the records only open with those keys.
        $records = ['data/users.json', 'data/spr_keys.json'];
        $recordFiles = [];
        foreach (array_keys($b) as $p) { // only the records that came with the migration: the ones it can replace
            if (preg_match('#^content/[^/]+/spr\.enc$#', $p)) {
                $recordFiles[$p] = true;
            }
        }
        $items['accounts'] = ['kind' => 'accounts', 'label' => '', 'own' => array_merge($records, array_keys($recordFiles)), 'except' => []];
        $items['studentAccounts'] = ['kind' => 'studentAccounts', 'label' => '', 'own' => ['data/accounts.json'], 'except' => []];
        $items['preferences'] = ['kind' => 'preferences', 'label' => '', 'own' => ['data/preferences.json'], 'except' => []];
        $items['connections'] = ['kind' => 'connections', 'label' => '', 'own' => ['data/mcp/tokens.json', 'data/mcp/oauth.json', 'data/mcp/oauth_secret'], 'except' => []];
        $items['audit'] = ['kind' => 'audit', 'label' => '', 'own' => ['data/audit.jsonl'], 'except' => []];
        $items['languages'] = ['kind' => 'languages', 'label' => '', 'own' => ['data/lang/'], 'except' => []];
        // Anything else at the top of data/ that nothing above covers.
        $covered = static function (string $p) use ($items): bool {
            foreach ($items as $it) {
                foreach ($it['own'] as $o) {
                    if ($p === $o || (str_ends_with($o, '/') && str_starts_with($p, $o))) {
                        return true;
                    }
                }
            }
            return false;
        };
        foreach ([$a, $b] as $idx) {
            foreach (array_keys($idx) as $p) {
                if (str_starts_with($p, 'data/') && !$covered($p) && !preg_match('#^data/(exams|exam_contents)/#', $p) && !str_starts_with($p, 'data/mcp/drafts/')) {
                    $items['other:' . $p] = ['kind' => 'other', 'label' => substr($p, 5), 'own' => [$p], 'except' => []];
                }
            }
        }
        return $items;
    }

    private static function matches(string $path, array $item): bool
    {
        foreach ($item['except'] as $e) {
            if ($path === $e) {
                return false;
            }
        }
        foreach ($item['own'] as $o) {
            if ($path === $o || (str_ends_with($o, '/') && str_starts_with($path, $o))) {
                return true;
            }
        }
        return false;
    }

    /** @return array{files:int,bytes:int,modified:int,hash:string,submissions:int} */
    private static function stats(array $index, array $item): array
    {
        $files = [];
        $bytes = 0;
        $mod = 0;
        $subs = 0;
        foreach ($index as $rel => $disk) {
            if (!self::matches($rel, $item)) {
                continue;
            }
            $files[$rel] = sha1_file($disk);
            $bytes += (int)filesize($disk);
            $mod = max($mod, (int)filemtime($disk));
            if (preg_match('#^data/exams/[^/]+/submissions/[^/]+\.json$#', $rel)) {
                $subs++;
            }
        }
        ksort($files);
        return ['files' => count($files), 'bytes' => $bytes, 'modified' => $mod, 'hash' => sha1(json_encode($files)), 'submissions' => $subs];
    }

    private static function labelFor(array $item, string $stage): string
    {
        if ($item['kind'] === 'class') {
            $name = $item['label'];
            foreach ([Config::contentDir() . '/' . $name . '/meta.json', $stage . '/content/' . $name . '/meta.json'] as $f) {
                $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
                if (is_array($j) && !empty($j['title'])) {
                    return (string)$j['title'];
                }
            }
        } elseif ($item['kind'] === 'paper') {
            foreach ([Config::dataDir() . '/exam_contents/' . $item['label'] . '.json', $stage . '/data/exam_contents/' . $item['label'] . '.json'] as $f) {
                $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
                if (is_array($j) && !empty($j['title'])) {
                    return (string)$j['title'];
                }
            }
        } elseif ($item['kind'] === 'assignment') {
            foreach ([Config::dataDir() . '/exams/' . $item['label'] . '/exam.json', $stage . '/data/exams/' . $item['label'] . '/exam.json'] as $f) {
                $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
                if (is_array($j) && !empty($j['title'])) {
                    return (string)$j['title'];
                }
            }
        }
        return (string)$item['label'];
    }

    /** All codes of the assignments in a data root: code => assignment id. */
    private static function codesIn(string $examsDir): array
    {
        $out = [];
        foreach (glob($examsDir . '/*/exam.json') ?: [] as $f) {
            $j = json_decode((string)file_get_contents($f), true);
            if (!is_array($j)) {
                continue;
            }
            $id = basename(dirname($f));
            $codes = is_array($j['codes'] ?? null) ? $j['codes'] : (isset($j['code']) ? [$j['code']] : []);
            foreach ($codes as $c) {
                if (is_string($c) && $c !== '') {
                    $out[Assignments::normalizeCode($c)] = $id;
                }
            }
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private static function compare(string $stage): array
    {
        $live = self::indexOf(Config::contentDir(), Config::dataDir());
        $mig = self::indexOf($stage . '/content', $stage . '/data');
        $items = self::defineItems($live, $mig);
        $rows = [];
        $sum = ['new' => 0, 'identical' => 0, 'conflict' => 0, 'onlyCurrent' => 0];
        $liveCodes = self::codesIn(Config::dataDir() . '/exams');
        $migCodes = self::codesIn($stage . '/data/exams');
        $warnings = [];
        $hasKeysHere = is_file(Config::dataDir() . '/spr_keys.json');
        foreach ($items as $key => $item) {
            $cur = self::stats($live, $item);
            $new = self::stats($mig, $item);
            if ($new['files'] === 0) {
                if ($cur['files'] > 0) {
                    $sum['onlyCurrent']++;
                }
                continue;
            }
            $status = $cur['files'] === 0 ? 'new' : ($cur['hash'] === $new['hash'] ? 'identical' : 'conflict');
            $sum[$status]++;
            if ($status === 'identical') {
                continue;
            }
            $notes = [];
            if ($item['kind'] === 'assignment') {
                foreach ($migCodes as $code => $aid) {
                    if ($aid === $item['label'] && isset($liveCodes[$code]) && $liveCodes[$code] !== $aid) {
                        $notes[] = 'code';
                    }
                }
            }
            if ($item['kind'] === 'class' && $status === 'new' && is_file($stage . '/content/' . $item['label'] . '/spr.enc')) {
                $notes[] = 'records-follow-accounts';
            }
            $rows[] = [
                'key' => $key,
                'kind' => $item['kind'],
                'label' => self::labelFor($item, $stage),
                'status' => $status,
                'default' => $status === 'conflict' && !($item['kind'] === 'accounts' && !$hasKeysHere) ? 'current' : 'migrated',
                'current' => $status === 'new' ? null : ['files' => $cur['files'], 'bytes' => $cur['bytes'], 'modified' => $cur['modified'], 'submissions' => $cur['submissions']],
                'migrated' => ['files' => $new['files'], 'bytes' => $new['bytes'], 'modified' => $new['modified'], 'submissions' => $new['submissions']],
                'notes' => $notes,
            ];
        }
        // Student records only open with the keys that belong to them.
        $accounts = null;
        foreach ($rows as $r) {
            if ($r['kind'] === 'accounts') {
                $accounts = $r;
            }
        }
        if ($accounts !== null && $accounts['status'] === 'conflict' && $hasKeysHere) {
            $warnings[] = 'keys-differ';
        }
        return ['items' => $rows, 'summary' => $sum, 'warnings' => $warnings];
    }

    // ---- Import, step 2: apply ---------------------------------------------------------------------

    /**
     * Applies the staged migration. $choices maps an item key to 'current' or 'migrated'; a conflict without
     * a choice keeps the current version. New items are always imported.
     *
     * @param array<string,string> $choices
     * @return array{imported:int,replaced:int,kept:int,undo:?string,accountsReplaced:bool,codesChanged:int,warnings:string[]}
     */
    public static function apply(string $id, array $choices): array
    {
        @set_time_limit(0);
        if (!self::validId($id) || !is_dir(self::stagingDir($id))) {
            throw new StorageException(I18n::ui('This import has expired. Upload the migration file again.'));
        }
        $lock = fopen(self::workDir() . '/apply.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new StorageException(I18n::ui('Another import is running.'));
        }
        try {
            $stage = self::stagingDir($id);
            $live = self::indexOf(Config::contentDir(), Config::dataDir());
            $mig = self::indexOf($stage . '/content', $stage . '/data');
            $items = self::defineItems($live, $mig);
            $undo = self::workDir() . '/undo-' . date('Ymd-His');
            $res = ['imported' => 0, 'replaced' => 0, 'kept' => 0, 'undo' => null, 'accountsReplaced' => false, 'codesChanged' => 0, 'warnings' => []];
            $touchedAssignments = [];
            $recordsChoice = null;

            foreach ($items as $key => $item) {
                $cur = self::stats($live, $item);
                $new = self::stats($mig, $item);
                if ($new['files'] === 0 || ($cur['files'] > 0 && $cur['hash'] === $new['hash'])) {
                    continue;
                }
                $conflict = $cur['files'] > 0;
                $choice = $conflict ? (($choices[$key] ?? 'current') === 'migrated' ? 'migrated' : 'current') : 'migrated';
                if ($item['kind'] === 'accounts') {
                    $recordsChoice = $choice;
                }
                if ($item['kind'] === 'accounts' && !$conflict) {
                    $choice = 'migrated';
                }
                if ($choice === 'current') {
                    $res['kept']++;
                    continue;
                }
                self::replace($item, $live, $mig, $undo);
                $conflict ? $res['replaced']++ : $res['imported']++;
                if ($item['kind'] === 'accounts') {
                    $res['accountsReplaced'] = true;
                }
                if ($item['kind'] === 'assignment') {
                    $touchedAssignments[] = $item['label'];
                }
            }

            // Student records of classes that came with the migration but whose keys were not taken cannot be opened.
            if ($recordsChoice === 'current') {
                foreach (array_keys($mig) as $p) {
                    if (preg_match('#^content/[^/]+/spr\.enc$#', $p)) {
                        $res['warnings'][] = 'records-skipped';
                        break;
                    }
                }
            }
            if ($recordsChoice === 'migrated') {
                foreach (array_keys($live) as $p) {
                    if (preg_match('#^content/[^/]+/spr\.enc$#', $p) && !isset($mig[$p])) {
                        $res['warnings'][] = 'records-unreadable';
                        break;
                    }
                }
            }

            // A code must stay unique: an imported assignment whose code another assignment already uses gets a new one.
            foreach ($touchedAssignments as $aid) {
                $res['codesChanged'] += self::fixCodes($aid);
            }
            if (is_dir($undo)) {
                $res['undo'] = basename($undo);
            }
            self::rrmdir($stage);
            return $res;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Replaces one item with its migrated version; the old files go to the undo folder. */
    private static function replace(array $item, array $live, array $mig, string $undo): void
    {
        foreach ($live as $rel => $disk) {
            // Accounts/keys: replace only what the migration also has; other records stay where they are.
            if (self::matches($rel, $item) && ($item['kind'] !== 'accounts' || isset($mig[$rel]))) {
                self::stash($rel, $disk, $undo);
            }
        }
        foreach ($mig as $rel => $disk) {
            if (!self::matches($rel, $item)) {
                continue;
            }
            [$root, $sub] = explode('/', $rel, 2);
            $target = self::root($root) . '/' . $sub;
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0775, true);
            }
            $tmp = $target . '.mh' . bin2hex(random_bytes(3)) . '.tmp';
            if (!copy($disk, $tmp) || !rename($tmp, $target)) {
                @unlink($tmp);
                throw new StorageException(I18n::ui('Could not write {file}.', ['file' => $rel]));
            }
        }
    }

    /** Moves a live file out of the way (into the undo folder, same relative path). */
    private static function stash(string $rel, string $disk, string $undo): void
    {
        $dest = $undo . '/' . $rel;
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0700, true);
        }
        if (!@rename($disk, $dest)) { // content/ and data/ may be different volumes
            if (!copy($disk, $dest)) {
                throw new StorageException(I18n::ui('Could not write {file}.', ['file' => $rel]));
            }
            unlink($disk);
        }
    }

    /** Gives an imported assignment new codes where another assignment already uses them. @return int codes changed */
    private static function fixCodes(string $aid): int
    {
        $file = Config::dataDir() . '/exams/' . $aid . '/exam.json';
        $raw = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (!is_array($raw)) {
            return 0;
        }
        $others = [];
        foreach (self::codesIn(Config::dataDir() . '/exams') as $code => $owner) {
            if ($owner !== $aid) {
                $others[$code] = true;
            }
        }
        $codes = is_array($raw['codes'] ?? null) ? $raw['codes'] : [];
        $changed = 0;
        foreach ($codes as $k => $c) {
            if (is_string($c) && isset($others[Assignments::normalizeCode($c)])) {
                $codes[$k] = '';
                $changed++;
            }
        }
        if ($changed > 0) {
            $raw['codes'] = $codes;
            $raw['code'] = '';
            $tmp = $file . '.' . bin2hex(random_bytes(3)) . '.tmp';
            file_put_contents($tmp, json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            rename($tmp, $file);
            Assignments::assignCodes($aid);
        }
        return $changed;
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
