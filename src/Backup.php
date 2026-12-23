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
    private const SKIP_DATA = ['mcp/tokens.json', 'mcp/oauth.json'];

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
            if ($name === '.htaccess' || str_ends_with($name, '.lock') || str_ends_with($name, '.tmp') || in_array($rel, $skip, true)) {
                continue;
            }
            yield $root . '/' . $rel => $f->getPathname();
        }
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
