<?php

/**
 * MCP Policies: the teacher's switches for what Claude may do through /mcp.
 *
 * One registry (DEFINITIONS) describes every policy: its type, default and
 * display text. Adding a policy means adding one entry here, reading it with
 * McpPolicies::get() where it matters, and adding its Czech text to
 * frontend/src/cs.ts; the Settings page, the API and validation pick it up by
 * themselves. Only values that differ from the default are stored
 * (data/mcp/policies.json), so a new policy never needs a migration.
 *
 * The MCP side only reads policies. They are changed by the teacher through
 * the dashboard API, never through a tool.
 */
final class McpPolicies
{
    /**
     * id => [type, default, group, label, description (+ min/max for int)]. Types: bool, int.
     * Keep label/description in English; the SPA translates them (cs.ts).
     * Groups show in this order in Settings.
     *
     * @var array<string,array<string,mixed>>
     */
    private const DEFINITIONS = [
        'stageOnMarked' => [
            'type' => 'bool',
            'default' => false,
            'group' => 'Marking',
            'label' => 'Allow changes to marked submissions',
            'description' => 'Claude may suggest new marks for submissions you have already marked, but only after it has asked you in the chat and you agreed. The suggestion is a draft like any other: nothing changes until you load and save it in the marking screen.',
        ],
        'requireRationale' => [
            'type' => 'bool',
            'default' => false,
            'group' => 'Marking',
            'label' => 'Require a reason for every mark',
            'description' => 'Claude must give a one-line reason for each question it scores, so you can see why it chose each mark. Drafts without reasons are refused.',
        ],
        'allowBonusPoints' => [
            'type' => 'bool',
            'default' => false,
            'group' => 'Marking',
            'label' => 'Allow bonus points',
            'description' => 'Claude may suggest more points than a question is worth. Off: a draft above the question\'s maximum is refused.',
        ],
        'maxDraftsPerDay' => [
            'type' => 'int',
            'default' => 0,
            'min' => 0,
            'max' => 10000,
            'group' => 'Limits',
            'label' => 'Maximum drafts per day',
            'description' => 'How many drafts one connection may stage in 24 hours. 0 means no limit.',
        ],
        'maxDraftCharacters' => [
            'type' => 'int',
            'default' => 0,
            'min' => 0,
            'max' => 100000,
            'group' => 'Limits',
            'label' => 'Maximum draft text per call',
            'description' => 'Most characters of comments and reasons in one draft. A longer draft is refused, not cut. 0 means no limit.',
        ],
        'hideWorking' => [
            'type' => 'bool',
            'default' => false,
            'group' => 'What Claude can see',
            'label' => 'Hide unfinished submissions',
            'description' => 'Claude cannot list or open submissions the student is still working on.',
        ],
        'allowNameSearch' => [
            'type' => 'bool',
            'default' => true,
            'group' => 'What Claude can see',
            'label' => 'Allow finding a submission by student name',
            'description' => 'Claude can look a submission up by a student\'s name. The name is only used for the search and is never returned. Off: only the submission id works.',
        ],
        'allowDrawings' => [
            'type' => 'bool',
            'default' => true,
            'group' => 'What Claude can see',
            'label' => 'Allow reading drawings',
            'description' => 'Claude can view the drawings students submitted.',
        ],
        'showCorrectAnswers' => [
            'type' => 'bool',
            'default' => true,
            'group' => 'What Claude can see',
            'label' => 'Show correct answers to Claude',
            'description' => 'Claude sees the marking scheme: correct options, accepted answers and automatic scores. Off: it sees the questions and the answers only.',
        ],
        'logActivity' => [
            'type' => 'bool',
            'default' => false,
            'group' => 'Accountability',
            'label' => 'Log MCP activity',
            'description' => 'Keep a list of what Claude does (which tool, which assignment and submission, and whether it worked). It never contains student names or answers.',
        ],
    ];

    private static function file(): string
    {
        return Config::dataDir() . '/mcp/policies.json';
    }

    /** @return array<string,mixed> stored overrides only */
    private static function stored(): array
    {
        $path = self::file();
        if (!is_file($path)) {
            return [];
        }
        $d = json_decode((string)file_get_contents($path), true);
        return is_array($d) ? $d : [];
    }

    /** Current value of one policy (its default when never changed). */
    public static function get(string $id): mixed
    {
        if (!isset(self::DEFINITIONS[$id])) {
            throw new InvalidArgumentException("Unknown MCP policy: $id");
        }
        $stored = self::stored();
        $clean = array_key_exists($id, $stored) ? self::clean($id, $stored[$id]) : null;
        return $clean ?? self::DEFINITIONS[$id]['default'];
    }

    public static function enabled(string $id): bool
    {
        return self::get($id) === true;
    }

    public static function int(string $id): int
    {
        return (int)self::get($id);
    }

    /** @return array<string,mixed> every policy with its current value */
    public static function values(): array
    {
        $out = [];
        foreach (array_keys(self::DEFINITIONS) as $id) {
            $out[$id] = self::get($id);
        }
        return $out;
    }

    /** @return list<array<string,mixed>> what the settings page renders */
    public static function describe(): array
    {
        $out = [];
        foreach (self::DEFINITIONS as $id => $def) {
            $out[] = ['id' => $id, 'value' => self::get($id)] + $def;
        }
        return $out;
    }

    /**
     * Applies a patch of known policies; unknown ids and invalid values are errors.
     *
     * @param array<string,mixed> $patch
     * @return array<string,mixed> the values after the change
     */
    public static function update(array $patch): array
    {
        $stored = self::stored();
        foreach ($patch as $id => $value) {
            $id = (string)$id;
            if (!isset(self::DEFINITIONS[$id])) {
                throw new StorageException('Unknown policy.');
            }
            $clean = self::clean($id, $value);
            if ($clean === null) {
                throw new StorageException('Invalid value for this policy.');
            }
            if ($clean === self::DEFINITIONS[$id]['default']) {
                unset($stored[$id]);
            } else {
                $stored[$id] = $clean;
            }
        }
        $path = self::file();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode((object)$stored, JSON_PRETTY_PRINT), LOCK_EX) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new StorageException('Could not save the policies.');
        }
        return self::values();
    }

    private static function clean(string $id, mixed $v): mixed
    {
        switch (self::DEFINITIONS[$id]['type']) {
            case 'bool':
                return is_bool($v) ? $v : null;
            case 'int':
                $def = self::DEFINITIONS[$id];
                return is_int($v) && $v >= $def['min'] && $v <= $def['max'] ? $v : null;
        }
        return null;
    }
}
