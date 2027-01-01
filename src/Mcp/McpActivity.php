<?php

/**
 * Optional activity log of what Claude did through /mcp (policy "logActivity").
 * One JSON line per tool call in data/mcp/activity.jsonl: time, connection id,
 * tool, exam id and submission id (only when they are well-formed ids), and
 * whether it worked. Never names, answers, scores or comments.
 */
final class McpActivity
{
    private const MAX_BYTES = 1048576; // rotated to activity.1.jsonl past 1 MB

    private static function file(): string
    {
        return Config::dataDir() . '/mcp/activity.jsonl';
    }

    public static function log(string $tokenId, string $tool, array $args, bool $ok, string $note = ''): void
    {
        if (!McpPolicies::enabled('logActivity')) {
            return;
        }
        $id = fn(string $k): ?string => is_string($args[$k] ?? null) && preg_match('/^[a-z0-9_-]{1,64}$/i', $args[$k]) ? $args[$k] : null;
        $line = ['ts' => time(), 'token' => $tokenId, 'tool' => $tool, 'examId' => $id('examId'), 'submissionId' => $id('submissionId'), 'ok' => $ok];
        if ($note !== '') {
            $line['note'] = mb_substr($note, 0, 200);
        }
        $path = self::file();
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0770, true);
        }
        if (is_file($path) && filesize($path) > self::MAX_BYTES) {
            @rename($path, dirname($path) . '/activity.1.jsonl');
        }
        @file_put_contents($path, json_encode($line, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    }

    /** @return list<array<string,mixed>> newest first */
    public static function recent(int $limit = 100): array
    {
        $path = self::file();
        if (!is_file($path)) {
            return [];
        }
        $lines = array_slice(file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -max(1, $limit));
        $out = [];
        foreach (array_reverse($lines) as $l) {
            $d = json_decode($l, true);
            if (is_array($d)) {
                $out[] = $d;
            }
        }
        return $out;
    }
}
