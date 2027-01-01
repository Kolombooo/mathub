<?php

/**
 * Staged marks. The MCP server can only write here, never to a submission.
 * A draft is one file per submission in data/mcp/drafts/<exam>/<sid>.json. The
 * teacher sees it in the marking screen, loads it into the form, and saves with
 * the normal marking flow; only then do marks reach the submission.
 */
final class McpDrafts
{
    private static function path(string $assignmentId, string $sid): ?string
    {
        if (!Assignments::validId($assignmentId) || !preg_match('/^[a-f0-9]{20}$/', $sid)) {
            return null;
        }
        return Config::dataDir() . '/mcp/drafts/' . $assignmentId . '/' . $sid . '.json';
    }

    public static function get(string $assignmentId, string $sid): ?array
    {
        $path = self::path($assignmentId, $sid);
        if ($path === null || !is_file($path)) {
            return null;
        }
        $d = json_decode((string)file_get_contents($path), true);
        return is_array($d) ? $d : null;
    }

    /** @param array<string,float|int> $scores @param array<string,string> $rationale @param array<string,string> $qComments per-task feedback comments */
    public static function put(string $assignmentId, string $sid, array $scores, string $comment, array $rationale, string $tokenId, bool $onMarked = false, array $qComments = []): array
    {
        $path = self::path($assignmentId, $sid);
        if ($path === null) {
            throw new StorageException('Invalid submission.');
        }
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $draft = ['scores' => $scores, 'comment' => $comment, 'rationale' => $rationale, 'createdAt' => time(), 'tokenId' => $tokenId, 'onMarked' => $onMarked, 'qComments' => (object)$qComments];
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new StorageException('Could not stage marks.');
        }
        return $draft;
    }

    public static function delete(string $assignmentId, string $sid): void
    {
        $path = self::path($assignmentId, $sid);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    public static function count(string $assignmentId): int
    {
        return Assignments::validId($assignmentId) ? count(glob(Config::dataDir() . '/mcp/drafts/' . $assignmentId . '/*.json') ?: []) : 0;
    }
}
