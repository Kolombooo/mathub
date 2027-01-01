<?php

use ZipStream\ZipStream;

/**
 * Streams a ZIP of everything MatHub stores (content/ and data/) straight to the
 * client; nothing is written to disk. Restoring is copying the two folders back.
 * Access tokens and OAuth state are left out: they are credentials, and Claude can
 * simply be connected again.
 */
final class Backup
{
    /** Paths (relative to data/) that are never put in a backup. */
    private const SKIP_DATA = ['mcp/tokens.json', 'mcp/oauth.json', 'mcp/oauth_secret', 'mcp/throttle.json'];
    /** Folders (relative to data/) that are never put in a backup: live sessions hold the unlocked student-records key. */
    private const SKIP_DIRS = ['sessions/', 'throttle/', 'migrations/'];

    public const DEFAULT_REMINDER_DAYS = 30;

    private static function statePath(): string
    {
        return Config::dataDir() . '/backup.json';
    }

    private static function state(): array
    {
        $raw = is_file(self::statePath()) ? json_decode((string)file_get_contents(self::statePath()), true) : null;
        return is_array($raw) ? $raw : [];
    }

    private static function saveState(array $state): void
    {
        $tmp = self::statePath() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT));
        rename($tmp, self::statePath());
    }

    /**
     * Last download time and the reminder interval. `due` is true when a reminder is on (days > 0)
     * and the last backup is older than that (or there never was one but the site has existed that long).
     *
     * @return array{lastAt:?int, days:int, due:bool, ageDays:?int}
     */
    public static function reminder(): array
    {
        $st = self::state();
        $days = array_key_exists('days', $st) ? max(0, min(3650, (int)$st['days'])) : self::DEFAULT_REMINDER_DAYS;
        $last = isset($st['lastAt']) && (int)$st['lastAt'] > 0 ? (int)$st['lastAt'] : null;
        $since = $last ?? (isset($st['since']) ? (int)$st['since'] : null);
        if ($since === null) { // first look: start counting now, so a new site is not nagged on day one
            $st['since'] = time();
            self::saveState($st);
            $since = $st['since'];
        }
        $age = (int)floor((time() - $since) / 86400);
        return ['lastAt' => $last, 'days' => $days, 'due' => $days > 0 && $age >= $days, 'ageDays' => $last === null ? null : $age];
    }

    public static function setReminderDays(int $days): void
    {
        $st = self::state();
        $st['days'] = max(0, min(3650, $days));
        self::saveState($st);
    }

    public static function markDone(): void
    {
        $st = self::state();
        $st['lastAt'] = time();
        self::saveState($st);
    }

    public static function filename(): string
    {
        return 'mathub-backup-' . date('Y-m-d-His') . '.zip';
    }

    /** Files of one root as [archive path => disk path], skipping locks, temp files and .htaccess. */
    private static function files(string $root, string $dir, array $skip): \Generator
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            if (!$f->isFile() || $f->isLink()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
            $name = basename($rel);
            if ($name === '.htaccess' || str_ends_with($name, '.lock') || str_ends_with($name, '.tmp') || in_array($rel, $skip, true) || self::skippedDir($root, $rel)) {
                continue;
            }
            yield $root . '/' . $rel => $f->getPathname();
        }
    }

    private static function skippedDir(string $root, string $rel): bool
    {
        if ($root !== 'data') {
            return false;
        }
        foreach (self::SKIP_DIRS as $d) {
            if (str_starts_with($rel, $d)) {
                return true;
            }
        }
        return false;
    }

    public static function stream(): void
    {
        $zip = new ZipStream(outputName: self::filename(), sendHttpHeaders: true, enableZip64: true, flushOutput: true);
        $zip->addFile('README.txt', "MatHub backup, " . date('Y-m-d H:i') . "\n\n"
            . "content/  classes, topics, materials, uploads and encrypted student records\n"
            . "data/     account, papers, assignments, submissions, Claude drafts\n\n"
            . "To restore, stop the site and copy these two folders back into the folders MATHUB_CONTENT_DIR\n"
            . "and MATHUB_DATA_DIR point to (the Docker volumes mathub_content and mathub_data).\n"
            . "Student records stay encrypted: you still need the teacher password or the recovery code.\n"
            . "This file contains the password hash and the wrapped record key: keep it private.\n"
            . "Claude connections are not included; connect Claude again after restoring.\n");
        foreach ([['content', Config::contentDir(), []], ['data', Config::dataDir(), self::SKIP_DATA]] as [$root, $dir, $skip]) {
            foreach (self::files($root, $dir, $skip) as $name => $path) {
                $zip->addFileFromPath($name, $path);
            }
        }
        $zip->finish();
    }
}
