<?php

/**
 * Teacher accounts (data/users.json). Each account has a username (fixed once created), a password
 * and a display name. The first account, "teacher", is the superuser: only it manages the other accounts.
 *
 * File shape: {"users": [{"username","name","password_hash","role": "superuser"|"teacher"}]}.
 * The old single-account shape {"username","password_hash"} is upgraded on first read.
 */
final class Auth
{
    public const ROLE_SUPER = 'superuser';
    public const ROLE_TEACHER = 'teacher';
    /** The documented first-run password. The student-records key is not created while it is in use. */
    public const DEFAULT_PASSWORD = 'changeme';

    public static function ensureUserExists(): void
    {
        if (!is_dir(Config::dataDir())) {
            mkdir(Config::dataDir(), 0775, true);
        }
        if (!is_file(Config::usersFile())) {
            // Default credentials; teacher should change the password after first login.
            self::save([[
                'username' => 'teacher',
                'name' => 'Teacher',
                'password_hash' => password_hash(self::DEFAULT_PASSWORD, PASSWORD_DEFAULT),
                'role' => self::ROLE_SUPER,
            ]]);
        }
    }

    /** @return list<array{username:string,name:string,password_hash:string,role:string}> */
    private static function all(): array
    {
        self::ensureUserExists();
        $raw = json_decode((string)file_get_contents(Config::usersFile()), true);
        if (!is_array($raw)) {
            return [];
        }
        if (!isset($raw['users'])) { // legacy single account becomes the superuser
            $users = [[
                'username' => (string)($raw['username'] ?? 'teacher'),
                'name' => (string)($raw['name'] ?? ($raw['username'] ?? 'Teacher')),
                'password_hash' => (string)($raw['password_hash'] ?? ''),
                'role' => self::ROLE_SUPER,
            ]];
            self::save($users);
            return $users;
        }
        return array_values(array_filter($raw['users'], 'is_array'));
    }

    private static function save(array $users): void
    {
        $file = Config::usersFile();
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode(['users' => array_values($users)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $file);
    }

    private static function find(string $username): ?array
    {
        foreach (self::all() as $u) {
            if (strcasecmp((string)$u['username'], $username) === 0) {
                return $u;
            }
        }
        return null;
    }

    private static function startSession(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['authenticated'] = true;
        $_SESSION['username'] = $user['username'];
    }

    public static function attempt(string $username, string $password): bool
    {
        $user = self::find($username);
        // Verify against a dummy hash for unknown users so the timing doesn't reveal which names exist.
        static $dummy = null;
        $dummy ??= password_hash('x', PASSWORD_DEFAULT);
        $hash = $user['password_hash'] ?? $dummy;
        if (!password_verify($password, $hash) || $user === null) {
            return false;
        }
        self::startSession($user);
        return true;
    }

    /** Checks credentials without touching the session or the student-records key. */
    public static function verifyCredentials(string $username, string $password): bool
    {
        $user = self::find($username);
        return $user !== null && password_verify($password, (string)$user['password_hash']);
    }

    /** The logged-in account, or null (also null when it was deleted while logged in). */
    public static function currentUser(): ?array
    {
        if (empty($_SESSION['authenticated'])) {
            return null;
        }
        return self::find((string)($_SESSION['username'] ?? ''));
    }

    public static function isLoggedIn(): bool
    {
        return self::currentUser() !== null;
    }

    public static function isSuperuser(): bool
    {
        return (self::currentUser()['role'] ?? '') === self::ROLE_SUPER;
    }

    public static function username(): string
    {
        return (string)(self::currentUser()['username'] ?? '');
    }

    public static function name(): string
    {
        $u = self::currentUser();
        return $u === null ? '' : self::label($u);
    }

    /** Display name of any account by username (falls back to the username, e.g. for a deleted account). */
    public static function nameOf(string $username): string
    {
        $u = self::find($username);
        return $u === null ? $username : self::label($u);
    }

    private static function label(array $u): string
    {
        return trim((string)($u['name'] ?? '')) !== '' ? (string)$u['name'] : (string)$u['username'];
    }

    /** Accounts without password hashes. */
    public static function listUsers(): array
    {
        return array_map(fn($u) => [
            'username' => $u['username'],
            'name' => self::label($u),
            'superuser' => ($u['role'] ?? '') === self::ROLE_SUPER,
        ], self::all());
    }

    public static function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    /** Renames an account (the username never changes). Returns false for an unknown account. */
    public static function setName(string $username, string $name): bool
    {
        return self::mutate($username, function (array $u) use ($name): array {
            $u['name'] = mb_substr(trim($name), 0, 80);
            return $u;
        });
    }

    /** Creates a teacher account. Throws StorageException with a user-facing message. */
    public static function create(string $username, string $name, string $password): void
    {
        $username = strtolower(trim($username));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,31}$/', $username)) {
            throw new StorageException(I18n::ui('Username: 2-32 letters, digits, dots, dashes or underscores.'));
        }
        if (strlen($password) < 8) {
            throw new StorageException(I18n::ui('New password must be at least 8 characters.'));
        }
        if (self::find($username) !== null) {
            throw new StorageException(I18n::ui('This username is already taken.'));
        }
        $users = self::all();
        $users[] = [
            'username' => $username,
            'name' => mb_substr(trim($name), 0, 80) ?: $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => self::ROLE_TEACHER,
        ];
        self::save($users);
    }

    /** Removes a teacher account; the superuser cannot be removed. */
    public static function delete(string $username): bool
    {
        $user = self::find($username);
        if ($user === null || ($user['role'] ?? '') === self::ROLE_SUPER) {
            return false;
        }
        self::save(array_filter(self::all(), fn($u) => $u['username'] !== $user['username']));
        return true;
    }

    /** Sets another account's password without the old one (superuser action). */
    public static function setPassword(string $username, string $newPassword): bool
    {
        return self::mutate($username, function (array $u) use ($newPassword): array {
            $u['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
            return $u;
        });
    }

    private static function mutate(string $username, callable $fn): bool
    {
        $found = false;
        $users = array_map(function ($u) use ($username, $fn, &$found) {
            if (strcasecmp((string)$u['username'], $username) === 0) {
                $found = true;
                return $fn($u);
            }
            return $u;
        }, self::all());
        if ($found) {
            self::save($users);
        }
        return $found;
    }

    /** Sets the superuser's password after a verified recovery code, and logs them in. */
    public static function resetPassword(string $newPassword): void
    {
        foreach (self::all() as $u) {
            if (($u['role'] ?? '') === self::ROLE_SUPER) {
                self::setPassword($u['username'], $newPassword);
                self::startSession($u);
                return;
            }
        }
    }

    /** True while the logged-in account still uses the documented default password (read-only check). */
    public static function usesDefaultPassword(): bool
    {
        $u = self::currentUser();
        return $u !== null && password_verify(self::DEFAULT_PASSWORD, (string)$u['password_hash']);
    }

    public static function changePassword(string $currentPassword, string $newPassword): bool
    {
        $u = self::currentUser();
        if ($u === null || !password_verify($currentPassword, (string)$u['password_hash'])) {
            return false;
        }
        return self::setPassword($u['username'], $newPassword);
    }
}
