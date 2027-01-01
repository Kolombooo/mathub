<?php

/**
 * Optional student accounts (data/accounts.json). Off until the teacher enables it in Settings → Accounts.
 *
 * An account is an email plus either a password (stored only as a salted Argon2id/bcrypt hash) or, later,
 * one or more OAuth identities (`oauth`: [{provider, subject}], reserved: nothing creates them yet).
 * There is no email verification. The teacher links an account to a class student ({class, studentId}:
 * the opaque ids of the encrypted student list, never a name), which is how the account finds its
 * assignments (roster snapshots) and its marked submissions (submission.studentClass/studentId).
 *
 * Classes in `gatedClasses` can only be worked on while logged in: the student is then taken from the
 * account, not chosen from the roster.
 */
final class Accounts
{
    private const MAX_ACCOUNTS = 5000;
    private const MAX_FAILURES = 8;
    private const BLOCK_SECONDS = 900;

    private static function file(): string
    {
        return Config::dataDir() . '/accounts.json';
    }

    private static function blank(): array
    {
        return ['enabled' => false, 'registrationOpen' => true, 'defaultPassword' => '', 'gatedClasses' => [], 'accounts' => [], 'throttle' => []];
    }

    private static function read(): array
    {
        $data = is_file(self::file()) ? json_decode((string)file_get_contents(self::file()), true) : null;
        return is_array($data) ? $data + self::blank() : self::blank();
    }

    /** Locked read-modify-write; `$fn(&$data)` returns the value to give back. */
    private static function mutate(callable $fn): mixed
    {
        if (!is_dir(Config::dataDir())) {
            @mkdir(Config::dataDir(), 0775, true);
        }
        $lock = fopen(self::file() . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new StorageException(I18n::ui('Could not save. Try again.'));
        }
        try {
            $data = self::read();
            $result = $fn($data);
            $tmp = self::file() . '.' . bin2hex(random_bytes(4)) . '.tmp';
            file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            @chmod($tmp, 0640);
            rename($tmp, self::file());
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // ---------- Settings ----------

    public static function isEnabled(): bool
    {
        return !empty(self::read()['enabled']);
    }

    public static function setEnabled(bool $enabled): void
    {
        self::mutate(function (array &$d) use ($enabled) {
            $d['enabled'] = $enabled;
        });
    }

    /** The default password the teacher hands out ('' = none). Students still using it must change it. */
    /** Whether students may create accounts themselves. When closed they can only log in to accounts the teacher made. */
    public static function registrationOpen(): bool
    {
        return !empty(self::read()['registrationOpen']);
    }

    public static function setRegistrationOpen(bool $open): void
    {
        self::mutate(function (array &$d) use ($open) {
            $d['registrationOpen'] = $open;
        });
    }

    public static function defaultPassword(): string
    {
        return (string)(self::read()['defaultPassword'] ?? '');
    }

    public static function setDefaultPassword(string $password): void
    {
        if ($password !== '' && mb_strlen($password) < 8) {
            throw new StorageException(I18n::ui('Password must be at least 8 characters.'));
        }
        if (strlen($password) > 200) {
            throw new StorageException(I18n::ui('Password is too long.'));
        }
        self::mutate(function (array &$d) use ($password) {
            $d['defaultPassword'] = $password;
        });
    }

    /** True when this plain password equals the configured default password. */
    public static function isDefaultPassword(string $password): bool
    {
        $default = self::defaultPassword();
        return $default !== '' && hash_equals($default, $password);
    }

    /** @return list<string> class slugs that can only be used while logged in (stale slugs dropped) */
    public static function gatedClasses(): array
    {
        $out = [];
        foreach (self::read()['gatedClasses'] as $slug) {
            if (is_string($slug) && Storage::classExists($slug)) {
                $out[] = $slug;
            }
        }
        return $out;
    }

    public static function setClassGated(string $classSlug, bool $gated): void
    {
        if (!Storage::classExists($classSlug)) {
            throw new StorageException(I18n::ui('Class not found.'));
        }
        self::mutate(function (array &$d) use ($classSlug, $gated) {
            $list = array_values(array_filter((array)$d['gatedClasses'], fn($s) => $s !== $classSlug));
            if ($gated) {
                $list[] = $classSlug;
            }
            $d['gatedClasses'] = $list;
        });
    }

    /** True when this assignment belongs to a class that requires an account (and accounts are on). */
    public static function gates(array $assignment): bool
    {
        $class = Assignments::rosterOf($assignment)['class'] ?? null;
        $data = self::read();
        return !empty($data['enabled']) && $class !== null && in_array($class, (array)$data['gatedClasses'], true);
    }

    // ---------- Accounts ----------

    /** @return list<array> every account, newest first (includes the hash: do not send it to a client) */
    public static function all(): array
    {
        $accounts = array_values(array_filter(self::read()['accounts'], 'is_array'));
        usort($accounts, fn($a, $b) => (int)($b['createdAt'] ?? 0) <=> (int)($a['createdAt'] ?? 0));
        return $accounts;
    }

    public static function get(string $id): ?array
    {
        foreach (self::read()['accounts'] as $a) {
            if (($a['id'] ?? null) === $id) {
                return $a;
            }
        }
        return null;
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private static function hash(string $password): string
    {
        return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    }

    /** @return string account id */
    public static function register(string $email, string $password): string
    {
        $email = self::normalizeEmail($email);
        if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new StorageException(I18n::ui('Enter a valid email address.'));
        }
        if (mb_strlen($password) < 8) {
            throw new StorageException(I18n::ui('Password must be at least 8 characters.'));
        }
        if (strlen($password) > 200) {
            throw new StorageException(I18n::ui('Password is too long.'));
        }
        $hash = self::hash($password); // slow on purpose, done outside the lock
        $id = bin2hex(random_bytes(10));
        self::mutate(function (array &$d) use ($email, $hash, $id) {
            foreach ($d['accounts'] as $a) {
                if (($a['email'] ?? '') === $email) {
                    throw new StorageException(I18n::ui('An account with this email already exists.'));
                }
            }
            if (count($d['accounts']) >= self::MAX_ACCOUNTS) {
                throw new StorageException(I18n::ui('Registration is closed.'));
            }
            $d['accounts'][] = [
                'id' => $id,
                'email' => $email,
                'passwordHash' => $hash,
                'oauth' => [], // reserved: [{provider, subject}] once OAuth sign-in exists
                'createdAt' => time(),
                'lastLoginAt' => null,
                'link' => null, // {class, studentId} set by the teacher
            ];
        });
        return $id;
    }

    /** Checks email + password. Returns the account id, or null (also while the address is blocked). */
    public static function verify(string $email, string $password): ?string
    {
        $email = self::normalizeEmail($email);
        // Two counters: this email from this address (a student's own typos, and a guesser at their address), and this
        // email from anywhere at a 5x higher limit (a guess spread over many addresses). Failures of a stranger at
        // another address therefore cannot lock a student out of their own account at school.
        $key = hash('sha256', $email . '|' . ClientIp::get());
        $keys = [$key => self::MAX_FAILURES, hash('sha256', $email) => self::MAX_FAILURES * 5];
        $data = self::read();
        foreach ($keys as $k => $max) {
            if ((int)($data['throttle'][$k]['until'] ?? 0) > time()) {
                return null;
            }
        }
        $account = null;
        foreach ($data['accounts'] as $a) {
            if (($a['email'] ?? '') === $email) {
                $account = $a;
            }
        }
        // Always run one password_verify so an unknown email costs the same time as a wrong password.
        static $dummy = null;
        $dummy ??= password_hash('x', PASSWORD_DEFAULT);
        $hash = (string)($account['passwordHash'] ?? '');
        $ok = password_verify($password, $hash !== '' ? $hash : $dummy) && $account !== null && $hash !== '';
        $id = $ok ? (string)$account['id'] : null;
        self::mutate(function (array &$d) use ($key, $keys, $id, $password) {
            if ($id === null) {
                foreach ($keys as $k => $max) {
                    $t = $d['throttle'][$k] ?? ['n' => 0, 'until' => 0];
                    $t['n'] = (int)$t['n'] + 1;
                    if ($t['n'] >= $max) {
                        $t = ['n' => 0, 'until' => time() + self::BLOCK_SECONDS];
                    }
                    $d['throttle'][$k] = $t;
                }
                foreach ($d['throttle'] as $k => $v) { // keep the map small
                    if ((int)($v['until'] ?? 0) < time() - 86400 && (int)($v['n'] ?? 0) === 0) {
                        unset($d['throttle'][$k]);
                    }
                }
                return;
            }
            unset($d['throttle'][$key]); // the address-wide counter is left alone so a guesser cannot reset it by logging in elsewhere
            foreach ($d['accounts'] as &$a) {
                if ($a['id'] === $id) {
                    $a['lastLoginAt'] = time();
                    if (password_needs_rehash((string)$a['passwordHash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
                        $a['passwordHash'] = self::hash($password);
                    }
                }
            }
        });
        if ($id === null) {
            usleep(500000);
        }
        return $id;
    }

    public static function delete(string $id): void
    {
        self::mutate(function (array &$d) use ($id) {
            $d['accounts'] = array_values(array_filter($d['accounts'], fn($a) => ($a['id'] ?? null) !== $id));
        });
    }

    /** Ties the account to a student of a class (ids only), or with nulls removes the tie. */
    public static function link(string $id, ?string $class, ?string $studentId, ?string $name = null): void
    {
        self::mutate(function (array &$d) use ($id, $class, $studentId) {
            foreach ($d['accounts'] as &$a) {
                if (($a['id'] ?? null) === $id) {
                    $a['link'] = ($class !== null && $studentId !== null) ? ['class' => $class, 'studentId' => $studentId, 'name' => $name] : null;
                    return;
                }
            }
            throw new StorageException(I18n::ui('Account not found.'));
        });
    }

    /** Teacher-set password (replaces the old one). */
    public static function setPassword(string $id, string $password): void
    {
        if (mb_strlen($password) < 8) {
            throw new StorageException(I18n::ui('Password must be at least 8 characters.'));
        }
        if (strlen($password) > 200) {
            throw new StorageException(I18n::ui('Password is too long.'));
        }
        $hash = self::hash($password);
        self::mutate(function (array &$d) use ($id, $hash) {
            foreach ($d['accounts'] as &$a) {
                if (($a['id'] ?? null) === $id) {
                    $a['passwordHash'] = $hash;
                    return;
                }
            }
            throw new StorageException(I18n::ui('Account not found.'));
        });
    }

    /** Student-chosen password change; needs the current password. Clears the "must change" flag. */
    public static function changePassword(string $id, string $current, string $new, string $repeat): void
    {
        $account = self::get($id);
        if ($account === null || !password_verify($current, (string)($account['passwordHash'] ?? ''))) {
            usleep(500000);
            throw new StorageException(I18n::ui('The current password is wrong.'));
        }
        if ($new !== $repeat) {
            throw new StorageException(I18n::ui('The passwords do not match.'));
        }
        if (self::isDefaultPassword($new)) {
            throw new StorageException(I18n::ui('Choose a password different from the default one.'));
        }
        self::setPassword($id, $new);
        unset($_SESSION['account_must_change']);
    }

    // ---------- Session ----------

    /** `$password` is the plain password just used; when it is the default one the student must change it. */
    public static function login(string $id, string $password = ''): void
    {
        session_regenerate_id(true); // keeps $_SESSION (unlocked assignments), changes the id
        $_SESSION['account_id'] = $id;
        unset($_SESSION['account_must_change']);
        if ($password !== '' && self::isDefaultPassword($password)) {
            $_SESSION['account_must_change'] = true;
        }
    }

    public static function mustChangePassword(): bool
    {
        return !empty($_SESSION['account_must_change']) && self::current() !== null;
    }

    public static function logout(): void
    {
        unset($_SESSION['account_id'], $_SESSION['account_must_change']);
        session_regenerate_id(true);
    }

    /** The logged-in student account, or null (also when accounts were switched off or the account deleted). */
    public static function current(): ?array
    {
        if (empty($_SESSION['account_id']) || !self::isEnabled()) {
            return null;
        }
        return self::get((string)$_SESSION['account_id']);
    }

    // ---------- What an account sees ----------

    /** The roster entry ({id, name}) this account has in the assignment, or null. */
    public static function memberOf(array $account, array $assignment): ?array
    {
        $link = $account['link'] ?? null;
        $roster = Assignments::rosterOf($assignment);
        if (!is_array($link) || $roster === null || $roster['class'] !== ($link['class'] ?? null)) {
            return null;
        }
        foreach ($roster['students'] as $s) {
            if ($s['id'] === ($link['studentId'] ?? null)) {
                return $s + ['class' => $roster['class']];
            }
        }
        return null;
    }

    /**
     * The published assignments the account is part of, each with its latest attempt:
     * `status` is none | working | submitted | marked; score and max only when marked.
     *
     * @return list<array>
     */
    public static function assignmentsFor(array $account): array
    {
        $link = $account['link'] ?? null;
        if (!is_array($link)) {
            return [];
        }
        $out = [];
        foreach (Assignments::listAssignments(true) as $a) {
            $member = self::memberOf($account, $a);
            if ($member === null) {
                continue;
            }
            $mine = null;
            foreach (Assignments::listSubmissions($a['id']) as $sub) {
                if (($sub['studentId'] ?? null) === $member['id'] && ($sub['studentClass'] ?? $member['class']) === $member['class']
                    && ($mine === null || (int)$sub['startedAt'] > (int)$mine['startedAt'])) {
                    $mine = $sub;
                }
            }
            $row = [
                'id' => $a['id'],
                'title' => $a['title'],
                'type' => Assignments::typeOf($a),
                'dueAt' => Assignments::typeOf($a) === 'homework' ? ($a['dueAt'] ?? null) : null,
                'status' => $mine === null ? 'none' : (string)($mine['status'] ?? 'working'),
                'submittedAt' => $mine['submittedAt'] ?? null,
                'markedAt' => $mine['markedAt'] ?? null,
                'score' => null,
                'max' => null,
                'percent' => null,
            ];
            if ($mine !== null && ($mine['status'] ?? '') === 'marked') {
                $full = Assignments::getAssignment($a['id'], $mine['variant'] ?? null);
                $max = $full !== null ? Assignments::maxScore($full) : 0.0;
                $row['score'] = Assignments::totalScore($mine);
                $row['max'] = $max;
                $row['percent'] = $max > 0 ? (int)round($row['score'] / $max * 100) : null;
            }
            $out[] = $row;
        }
        usort($out, fn($x, $y) => strcasecmp($x['title'], $y['title']));
        return $out;
    }
}
