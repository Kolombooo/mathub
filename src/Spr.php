<?php

/**
 * Student progress records (SPR): private per-class student lists and
 * per-student records, encrypted at rest.
 *
 * Key design (envelope encryption):
 *  - A random 32-byte master key encrypts all SPR data (libsodium secretbox).
 *  - The master key is stored only wrapped: once by a key derived from the
 *    teacher's password (Argon2id) and once by a key derived from a one-time
 *    recovery code. Changing the password just re-wraps the master key.
 *  - The unwrapped master key lives in the server-side PHP session from login
 *    until logout.
 *
 * Per class, everything (names, records) is one encrypted blob in
 * content/<class>/spr.enc, so it is renamed/deleted together with the class.
 */
final class Spr
{
    private const SESSION_KEY = 'spr_key';
    private const SESSION_RECOVERY = 'spr_recovery_pending';

    public static function keysFile(): string
    {
        return Config::dataDir() . '/spr_keys.json';
    }

    private static function dataFile(string $classSlug): string
    {
        return Config::contentDir() . '/' . $classSlug . '/spr.enc';
    }

    // ---------- Session state ----------

    public static function isUnlocked(): bool
    {
        return isset($_SESSION[self::SESSION_KEY]) && is_string($_SESSION[self::SESSION_KEY]);
    }

    private static function masterKey(): string
    {
        if (!self::isUnlocked()) {
            throw new StorageException(I18n::ui('Student records are locked. Log out and log in again to unlock them.'));
        }
        return $_SESSION[self::SESSION_KEY];
    }

    public static function pendingRecoveryCode(): ?string
    {
        $code = $_SESSION[self::SESSION_RECOVERY] ?? null;
        return is_string($code) ? $code : null;
    }

    public static function clearPendingRecoveryCode(): void
    {
        unset($_SESSION[self::SESSION_RECOVERY]);
    }

    // ---------- Key management ----------

    /**
     * Called right after a successful password login. Creates the master key on
     * first use (and queues the recovery code for one-time display), otherwise
     * unwraps it into the session. Returns true if a recovery code is waiting.
     */
    public static function unlockOnLogin(string $password, string $username = '', bool $super = true): bool
    {
        $keys = self::loadKeys();
        if (!$super) {
            // A teacher account has its own password-wrapped copy of the master key (made by the superuser).
            $wrap = $keys['users'][$username] ?? null;
            if (is_array($wrap)) {
                $master = self::unwrap($wrap, self::passwordKey($password, $wrap));
                if ($master !== null) {
                    $_SESSION[self::SESSION_KEY] = $master;
                }
            }
            return false;
        }
        if ($keys === null) {
            // While the well-known first-run password is in use anybody could be logging in: do not mint the key
            // (and its recovery code) for them. It is created at the first real password (see newadmin.php).
            if ($password === Auth::DEFAULT_PASSWORD) {
                return false;
            }
            $master = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
            $recovery = self::newRecoveryCode();
            self::saveKeys($master, $password, $recovery);
            $_SESSION[self::SESSION_KEY] = $master;
            $_SESSION[self::SESSION_RECOVERY] = $recovery;
            return true;
        }
        $master = self::unwrap($keys['password'], self::passwordKey($password, $keys['password']));
        if ($master !== null) {
            $_SESSION[self::SESSION_KEY] = $master;
        }
        return self::pendingRecoveryCode() !== null;
    }

    /** Re-wraps the master key after a password change. $current must already be verified. */
    public static function changePassword(string $current, string $new, string $username = '', bool $super = true): void
    {
        $keys = self::loadKeys();
        if ($keys === null) {
            return;
        }
        $wrap = $super ? $keys['password'] : ($keys['users'][$username] ?? null);
        if (!is_array($wrap)) {
            return;
        }
        $master = self::unwrap($wrap, self::passwordKey($current, $wrap));
        if ($master === null) {
            return;
        }
        if ($super) {
            $keys['password'] = self::wrapWithPassword($master, $new);
        } else {
            $keys['users'][$username] = self::wrapWithPassword($master, $new);
        }
        self::writeKeys($keys);
        $_SESSION[self::SESSION_KEY] = $master;
    }

    /** Issues a fresh recovery code (the old one stops working). Requires an unlocked session. */
    public static function regenerateRecoveryCode(): string
    {
        $master = self::masterKey();
        $keys = self::loadKeys();
        if ($keys === null) {
            throw new StorageException(I18n::ui('Student records are locked. Log out and log in again to unlock them.'));
        }
        $recovery = self::newRecoveryCode();
        $keys['recovery'] = self::wrapWithRecovery($master, $recovery);
        self::writeKeys($keys);
        $_SESSION[self::SESSION_RECOVERY] = $recovery;
        return $recovery;
    }

    /**
     * Forgotten-password flow: unlocks with the recovery code and re-wraps the
     * master key under $newPassword. Returns false for a wrong code.
     */
    public static function recover(string $code, string $newPassword): bool
    {
        $keys = self::loadKeys();
        if ($keys === null) {
            return false;
        }
        $master = self::unwrap($keys['recovery'], self::recoveryKey($code));
        if ($master === null) {
            return false;
        }
        $keys['password'] = self::wrapWithPassword($master, $newPassword);
        self::writeKeys($keys);
        $_SESSION[self::SESSION_KEY] = $master;
        return true;
    }

    /**
     * Gives a teacher account access to the student records (or sets their new password after a reset).
     * Needs the superuser's unlocked session, which holds the master key.
     */
    public static function grantUser(string $username, string $password): void
    {
        $master = self::masterKey();
        $keys = self::loadKeys();
        if ($keys === null) {
            return;
        }
        $keys['users'][$username] = self::wrapWithPassword($master, $password);
        self::writeKeys($keys);
    }

    public static function revokeUser(string $username): void
    {
        $keys = self::loadKeys();
        if ($keys !== null && isset($keys['users'][$username])) {
            unset($keys['users'][$username]);
            self::writeKeys($keys);
        }
    }

    public static function hasKeys(): bool
    {
        return self::loadKeys() !== null;
    }

    private static function newRecoveryCode(): string
    {
        return implode('-', str_split(strtoupper(bin2hex(random_bytes(16))), 4));
    }

    private static function recoveryKey(string $code): string
    {
        $normalized = strtolower(preg_replace('/[^0-9a-fA-F]/', '', $code));
        return sodium_crypto_generichash('mathub-spr-recovery|' . $normalized, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    /** @param array{salt: string, ops: int, mem: int, nonce: string, box: string} $wrap */
    private static function passwordKey(string $password, array $wrap): string
    {
        return sodium_crypto_pwhash(
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
            $password,
            base64_decode($wrap['salt']),
            (int)$wrap['ops'],
            (int)$wrap['mem'],
            SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
        );
    }

    private static function wrapWithPassword(string $master, string $password): array
    {
        $wrap = [
            'salt' => base64_encode(random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES)),
            'ops' => SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE,
            'mem' => SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE,
        ];
        return $wrap + self::seal($master, self::passwordKey($password, $wrap));
    }

    private static function wrapWithRecovery(string $master, string $code): array
    {
        return self::seal($master, self::recoveryKey($code));
    }

    private static function saveKeys(string $master, string $password, string $recovery): void
    {
        self::writeKeys([
            'version' => 1,
            'password' => self::wrapWithPassword($master, $password),
            'recovery' => self::wrapWithRecovery($master, $recovery),
        ]);
    }

    private static function loadKeys(): ?array
    {
        $file = self::keysFile();
        if (!is_file($file)) {
            return null;
        }
        $keys = json_decode((string)file_get_contents($file), true);
        return is_array($keys) && isset($keys['password'], $keys['recovery']) ? $keys : null;
    }

    private static function writeKeys(array $keys): void
    {
        $file = self::keysFile();
        self::atomicWrite($file, json_encode($keys, JSON_PRETTY_PRINT));
    }

    // ---------- Primitive encryption ----------

    /** @return array{nonce: string, box: string} */
    private static function seal(string $plain, string $key): array
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return [
            'nonce' => base64_encode($nonce),
            'box' => base64_encode(sodium_crypto_secretbox($plain, $nonce, $key)),
        ];
    }

    private static function unwrap(array $wrap, string $key): ?string
    {
        $nonce = base64_decode((string)($wrap['nonce'] ?? ''), true);
        $box = base64_decode((string)($wrap['box'] ?? ''), true);
        if ($nonce === false || $box === false || strlen($nonce) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open($box, $nonce, $key);
        return $plain === false ? null : $plain;
    }

    private static function atomicWrite(string $file, string $contents): void
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $contents);
        @chmod($tmp, 0600);
        rename($tmp, $file);
    }

    // ---------- Class data ----------

    /** @return array{students: list<array{id: string, name: string}>, records: list<array{id: string, student: string, text: string, ts: int}>} */
    private static function load(string $classSlug): array
    {
        $empty = ['students' => [], 'records' => [], 'synced' => []];
        $file = self::dataFile($classSlug);
        if (!is_file($file)) {
            return $empty;
        }
        $blob = base64_decode((string)file_get_contents($file), true);
        $nonceLen = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if ($blob === false || strlen($blob) <= $nonceLen) {
            throw new StorageException(I18n::ui('Student data could not be decrypted.'));
        }
        $plain = sodium_crypto_secretbox_open(substr($blob, $nonceLen), substr($blob, 0, $nonceLen), self::masterKey());
        if ($plain === false) {
            throw new StorageException(I18n::ui('Student data could not be decrypted.'));
        }
        $data = json_decode($plain, true);
        return is_array($data) ? $data + $empty : $empty;
    }

    private static function save(string $classSlug, array $data): void
    {
        $dir = Config::contentDir() . '/' . $classSlug;
        if (!is_dir($dir)) {
            throw new StorageException(I18n::ui('Class not found.'));
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox(
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $nonce,
            self::masterKey()
        );
        self::atomicWrite(self::dataFile($classSlug), base64_encode($nonce . $cipher));
    }

    /** Runs $fn(data) -> data under an exclusive lock so concurrent requests can't lose updates. */
    private static function mutate(string $classSlug, callable $fn): mixed
    {
        $dir = Config::contentDir() . '/' . $classSlug;
        if (!is_dir($dir)) {
            throw new StorageException(I18n::ui('Class not found.'));
        }
        $lock = fopen($dir . '/.spr.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            $data = self::load($classSlug);
            $result = $fn($data);
            self::save($classSlug, $data);
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // ---------- Students ----------

    /** @return list<array{id: string, name: string}> sorted by name */
    public static function listStudents(string $classSlug): array
    {
        $students = self::load($classSlug)['students'];
        usort($students, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $students;
    }

    public static function getStudent(string $classSlug, string $id): ?array
    {
        foreach (self::load($classSlug)['students'] as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }
        return null;
    }

    /**
     * One name per line. Names already in the class (case-insensitive) and
     * repeats within the paste are skipped.
     *
     * @return array{added: int, skipped: int}
     */
    public static function addStudents(string $classSlug, string $lines): array
    {
        $names = [];
        foreach (preg_split('/\R/u', $lines) as $line) {
            $name = trim(preg_replace('/\s+/u', ' ', $line));
            if ($name !== '') {
                $names[] = mb_substr($name, 0, 120);
            }
        }
        return self::mutate($classSlug, function (array &$data) use ($names) {
            $seen = [];
            foreach ($data['students'] as $s) {
                $seen[mb_strtolower($s['name'])] = true;
            }
            $added = 0;
            $skipped = 0;
            foreach ($names as $name) {
                $key = mb_strtolower($name);
                if (isset($seen[$key])) {
                    $skipped++;
                    continue;
                }
                $seen[$key] = true;
                $data['students'][] = ['id' => bin2hex(random_bytes(6)), 'name' => $name];
                $added++;
            }
            return ['added' => $added, 'skipped' => $skipped];
        });
    }

    public static function renameStudent(string $classSlug, string $id, string $newName): void
    {
        $newName = mb_substr(trim(preg_replace('/\s+/u', ' ', $newName)), 0, 120);
        if ($newName === '') {
            throw new StorageException(I18n::ui('Student name cannot be empty.'));
        }
        self::mutate($classSlug, function (array &$data) use ($id, $newName) {
            foreach ($data['students'] as $s) {
                if ($s['id'] !== $id && mb_strtolower($s['name']) === mb_strtolower($newName)) {
                    throw new StorageException(I18n::ui('A student with this name already exists.'));
                }
            }
            foreach ($data['students'] as &$s) {
                if ($s['id'] === $id) {
                    $s['name'] = $newName;
                }
            }
        });
    }

    /** Deletes the student and all their records. */
    public static function deleteStudent(string $classSlug, string $id): void
    {
        self::mutate($classSlug, function (array &$data) use ($id) {
            $data['students'] = array_values(array_filter($data['students'], fn($s) => $s['id'] !== $id));
            $data['records'] = array_values(array_filter($data['records'], fn($r) => $r['student'] !== $id));
        });
    }

    // ---------- Name matching ----------

    /** Lowercase ASCII words of a name: diacritics stripped, anything but letters/digits is a separator. */
    public static function nameTokens(string $name): array
    {
        $name = mb_strtolower($name);
        if (class_exists('Normalizer')) {
            $name = preg_replace('/\p{Mn}+/u', '', Normalizer::normalize($name, Normalizer::FORM_D));
        }
        // Covers what has no decomposition (or when intl is missing): Czech/Slovak/Polish/German extras.
        $name = strtr($name, [
            'á' => 'a', 'ä' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'ë' => 'e', 'í' => 'i', 'ľ' => 'l', 'ĺ' => 'l',
            'ł' => 'l', 'ň' => 'n', 'ń' => 'n', 'ó' => 'o', 'ö' => 'o', 'ô' => 'o', 'ř' => 'r', 'ŕ' => 'r', 'š' => 's', 'ś' => 's',
            'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ü' => 'u', 'ý' => 'y', 'ž' => 'z', 'ź' => 'z', 'ż' => 'z', 'ß' => 'ss', 'ą' => 'a', 'ę' => 'e',
        ]);
        preg_match_all('/[a-z0-9]+/', $name, $m);
        return $m[0];
    }

    /** Edit distance where swapping two neighbouring letters (a typo like "Jna") costs 1. */
    private static function editDistance(string $a, string $b): int
    {
        $la = strlen($a);
        $lb = strlen($b);
        $d = [];
        for ($i = 0; $i <= $la; $i++) {
            $d[$i][0] = $i;
        }
        for ($j = 0; $j <= $lb; $j++) {
            $d[0][$j] = $j;
        }
        for ($i = 1; $i <= $la; $i++) {
            for ($j = 1; $j <= $lb; $j++) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
                }
            }
        }
        return $d[$la][$lb];
    }

    private static function wordSimilarity(string $a, string $b): float
    {
        $max = max(strlen($a), strlen($b));
        return $max === 0 ? 1.0 : 1 - self::editDistance($a, $b) / $max;
    }

    /**
     * 0..1 similarity of two names, ignoring case, diacritics and word order ("Novák Jan" = "Jan Novak").
     * Each word of the shorter name is matched to its most similar still-unused word of the longer one;
     * unmatched words count as 0, so "Jan" alone scores lower than "Jan Novák".
     */
    public static function nameSimilarity(string $typed, string $candidate): float
    {
        $t = self::nameTokens($typed);
        $c = self::nameTokens($candidate);
        if (!$t || !$c) {
            return 0.0;
        }
        [$short, $long] = count($t) <= count($c) ? [$t, $c] : [$c, $t];
        $sum = 0.0;
        foreach ($short as $w) {
            $best = -1.0;
            $bestKey = null;
            foreach ($long as $k => $v) {
                $sim = self::wordSimilarity($w, $v);
                if ($sim > $best) {
                    $best = $sim;
                    $bestKey = $k;
                }
            }
            $sum += max(0.0, $best);
            unset($long[$bestKey]);
        }
        $words = max(count($t), count($c));
        $perWord = $sum / $words;
        // Also compare the words glued together, so "JanNovak" or "Jan  Novák" still line up.
        $whole = self::wordSimilarity(implode('', $t), implode('', $c));
        return max($perWord, $whole * 0.95);
    }

    /**
     * Class students whose names are most like what was typed, best first. Needs the unlocked key.
     *
     * @return list<array{class: string, classTitle: string, id: string, name: string, score: float}>
     */
    public static function suggestStudents(string $typedName, int $limit = 3, float $minScore = 0.5): array
    {
        $out = [];
        foreach (self::rosterOptions() as $c) {
            foreach ($c['students'] as $s) {
                $score = self::nameSimilarity($typedName, $s['name']);
                if ($score >= $minScore) {
                    $out[] = ['class' => $c['slug'], 'classTitle' => $c['title'], 'id' => $s['id'], 'name' => $s['name'], 'score' => round($score, 3)];
                }
            }
        }
        usort($out, fn($a, $b) => $b['score'] <=> $a['score'] ?: strcasecmp($a['name'], $b['name']));
        return array_slice($out, 0, $limit);
    }

    // ---------- Exam submissions -> records ----------

    /** @return list<array{slug: string, title: string, students: list<array{id: string, name: string}>}> classes with at least one student */
    public static function rosterOptions(): array
    {
        $out = [];
        foreach (Storage::listClasses() as $c) {
            $students = self::listStudents($c['slug']);
            if ($students) {
                $out[] = ['slug' => $c['slug'], 'title' => $c['title'], 'students' => $students];
            }
        }
        return $out;
    }

    /**
     * Finished roster-exam submissions of this class that should be filed as records (pure read).
     *
     * @return array<string, array{student: string, text: string, ts: int}>
     */
    private static function pendingSubmissions(string $classSlug): array
    {
        $pending = [];
        foreach (Assignments::assignmentsForClass($classSlug) as $assignment) {
            $roster = Assignments::rosterOf($assignment);
            foreach (Assignments::listSubmissions($assignment['id']) as $sub) {
                $class = $sub['studentClass'] ?? $roster['class'];
                if ($class !== $classSlug || empty($sub['studentId']) || ($sub['status'] ?? '') === 'working') {
                    continue;
                }
                $pending[$assignment['id'] . '/' . $sub['id']] = [
                    'student' => (string)$sub['studentId'],
                    'text' => self::submissionText($assignment, $sub),
                    'ts' => (int)($sub['submittedAt'] ?? time()),
                ];
            }
        }
        return $pending;
    }

    /**
     * Like syncAssignments(), but writes only when a submission is really waiting to be filed. The
     * /newadmin student list uses this so that merely opening a page never rewrites the
     * encrypted file (syncAssignments() re-encrypts it on every call).
     */
    public static function syncAssignmentsIfPending(string $classSlug): int
    {
        $pending = self::pendingSubmissions($classSlug);
        if (!$pending) {
            return 0;
        }
        $data = self::load($classSlug);
        $ids = array_column($data['students'], 'id');
        foreach ($pending as $key => $rec) {
            if (!isset($data['synced'][$key]) && in_array($rec['student'], $ids, true)) {
                return self::syncAssignments($classSlug);
            }
        }
        return 0;
    }

    /**
     * Files finished exam submissions of this class' roster exams as records. Students
     * submit without a session, so the server cannot write encrypted data then; this runs
     * while the teacher is unlocked. Each submission is handled once (`synced` keeps the
     * keys, so a record the teacher deleted does not come back). Returns the number added.
     */
    public static function syncAssignments(string $classSlug): int
    {
        $pending = self::pendingSubmissions($classSlug);
        if (!$pending) {
            return 0;
        }
        return (int)self::mutate($classSlug, function (array &$data) use ($pending) {
            $ids = array_column($data['students'], 'id');
            $added = 0;
            foreach ($pending as $key => $rec) {
                if (isset($data['synced'][$key])) {
                    continue;
                }
                if (!in_array($rec['student'], $ids, true)) {
                    continue; // student was removed from the class: nothing to file (retried harmlessly)
                }
                $data['synced'][$key] = true;
                $data['records'][] = ['id' => bin2hex(random_bytes(6)), 'src' => $key] + $rec;
                $added++;
            }
            return $added;
        });
    }

    private static function submissionText(array $assignment, array $sub): string
    {
        $text = I18n::ui('Submitted assignment "{title}".', ['title' => $assignment['title']]);
        if (($sub['status'] ?? '') === 'marked') {
            $max = Assignments::maxScore(Assignments::getAssignment($assignment['id'], $sub['variant'] ?? null) ?? $assignment);
            $text .= ' ' . I18n::ui('Score: {score} / {max}.', ['score' => round(Assignments::totalScore($sub), 2), 'max' => round($max, 2)]);
        }
        return $text;
    }

    /**
     * Teacher action (needs the unlocked key): attaches a finished submission, of any exam, to a
     * class student, or with $class = null detaches it. Re-assigning moves the record: it is
     * moved to the new student (and class).
     */
    public static function assignSubmission(string $assignmentId, string $sid, ?string $class, ?string $studentId): void
    {
        $sub = Assignments::getSubmission($assignmentId, $sid);
        $assignment = $sub === null ? null : Assignments::getAssignment($assignmentId, $sub['variant'] ?? null);
        if ($sub === null || $assignment === null) {
            throw new StorageException(I18n::ui('Unknown submission.'));
        }
        if (($sub['status'] ?? '') === 'working') {
            throw new StorageException(I18n::ui('An unfinished attempt cannot be assigned to a student yet.'));
        }
        if ($class === null) {
            $studentId = null;
        } else {
            if ($studentId === null || !Storage::classExists($class) || self::getStudent($class, $studentId) === null) {
                throw new StorageException(I18n::ui('Choose a class and a student.'));
            }
        }
        $key = $assignmentId . '/' . $sid;
        $text = self::submissionText($assignment, $sub);
        $prevClass = $sub['studentClass'] ?? (Assignments::rosterOf($assignment)['class'] ?? null);
        $drop = fn(array &$data) => $data['records'] = array_values(array_filter($data['records'], fn($r) => ($r['src'] ?? null) !== $key));

        if ($prevClass !== null && $prevClass !== $class && Storage::classExists($prevClass)) {
            self::mutate($prevClass, function (array &$data) use ($drop, $key) {
                $drop($data);
                unset($data['synced'][$key]);
            });
        }
        if ($class !== null) {
            self::mutate($class, function (array &$data) use ($key, $studentId, $text, $sub) {
                foreach ($data['records'] as &$r) {
                    if (($r['src'] ?? null) === $key) {
                        $r['student'] = $studentId; // same record, new owner
                        $data['synced'][$key] = true;
                        return;
                    }
                }
                unset($r);
                $data['synced'][$key] = true;
                $data['records'][] = ['id' => bin2hex(random_bytes(6)), 'src' => $key, 'student' => $studentId, 'text' => $text, 'ts' => (int)($sub['submittedAt'] ?? time())];
            });
        }
        Assignments::setSubmissionStudent($assignmentId, $sid, $class, $studentId);
    }

    /**
     * Read-only: every record of a class (students must already be unlocked). Used by the
     * /newadmin overview; it never writes anything.
     *
     * @return list<array{id: string, student: string, text: string, ts: int, src?: string}>
     */
    public static function allRecords(string $classSlug): array
    {
        return self::load($classSlug)['records'];
    }

    // ---------- Records ----------

    /** @return list<array{id: string, student: string, text: string, ts: int, src?: string}> newest first */
    public static function listRecords(string $classSlug, string $studentId): array
    {
        $out = array_values(array_filter(
            self::load($classSlug)['records'],
            fn($r) => $r['student'] === $studentId
        ));
        usort($out, fn($a, $b) => $b['ts'] <=> $a['ts']);
        return $out;
    }

    public static function addRecord(string $classSlug, string $studentId, string $text): void
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '') {
            throw new StorageException(I18n::ui('Record text cannot be empty.'));
        }
        self::mutate($classSlug, function (array &$data) use ($studentId, $text) {
            if (!in_array($studentId, array_column($data['students'], 'id'), true)) {
                throw new StorageException(I18n::ui('Student not found.'));
            }
            $data['records'][] = [
                'id' => bin2hex(random_bytes(6)),
                'student' => $studentId,
                'text' => $text,
                'ts' => time(),
            ];
        });
    }

    /** Editing overwrites the timestamp with the edit time. */
    public static function editRecord(string $classSlug, string $recordId, string $text): void
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '') {
            throw new StorageException(I18n::ui('Record text cannot be empty.'));
        }
        self::mutate($classSlug, function (array &$data) use ($recordId, $text) {
            foreach ($data['records'] as &$r) {
                if ($r['id'] === $recordId) {
                    $r['text'] = $text;
                    $r['ts'] = time();
                }
            }
        });
    }

    public static function deleteRecord(string $classSlug, string $recordId): void
    {
        self::mutate($classSlug, function (array &$data) use ($recordId) {
            $data['records'] = array_values(array_filter($data['records'], fn($r) => $r['id'] !== $recordId));
        });
    }
}
