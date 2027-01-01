<?php

/**
 * The only door between the MCP server and MatHub's data.
 *
 * STUDENT RECORDS ARE OUT OF REACH, by construction:
 *  - This class reads exams, papers and submissions through Exams only. It does
 *    not use Spr (the encrypted student records), Storage (class folders),
 *    Auth or the PHP session. The /mcp route does not even start a session, and
 *    the records need the teacher's session key to decrypt anyway.
 *  - Everything that leaves is built from an allowlist of fields. A submission's
 *    name, student id, class, roster assignment, events and chats are never
 *    copied; a submission is identified by its random id only.
 *  - Exam rosters (student names stored in exam.json) are never copied either.
 * tests/mcp_isolation.php checks all of this; keep it green.
 */
final class McpGateway
{
    /** @return list<array<string,mixed>> */
    public static function listAssignments(): array
    {
        $out = [];
        foreach (Assignments::allAssignments() as $assignment) {
            $stats = Assignments::submissionStats($assignment['id']);
            $out[] = [
                'examId' => (string)$assignment['id'],
                'title' => (string)$assignment['title'],
                'kind' => (string)($assignment['kind'] ?? 'written'),
                'type' => Assignments::typeOf($assignment),
                'variants' => array_values($assignment['variantKeys'] ?? ['A']),
                'maxScore' => round(Assignments::maxScore($assignment), 2),
                'toMark' => $stats['toMark'],
                'marked' => $stats['marked'],
                'working' => $stats['working'],
                'stagedDrafts' => McpDrafts::count((string)$assignment['id']),
            ];
        }
        return $out;
    }

    /** The marking scheme: questions with their correct answers. */
    public static function assignment(string $assignmentId, ?string $variant = null): ?array
    {
        $assignment = Assignments::getAssignment($assignmentId, $variant);
        if ($assignment === null) {
            return null;
        }
        return [
            'examId' => (string)$assignment['id'],
            'title' => (string)$assignment['title'],
            'kind' => (string)($assignment['kind'] ?? 'written'),
                'type' => Assignments::typeOf($assignment),
            'variant' => (string)$assignment['variant'],
            'maxScore' => round(Assignments::maxScore($assignment), 2),
            'questions' => self::questions($assignment['questions']),
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function questions(array $questions): array
    {
        $scheme = McpPolicies::enabled('showCorrectAnswers');
        return array_map(fn(array $q) => self::question($q, $scheme), $questions);
    }

    /** $scheme false (policy showCorrectAnswers off): no correct options, accepted answers, tolerance or pairing. */
    private static function question(array $q, bool $scheme = true): array
    {
        $o = ['id' => (string)$q['id'], 'type' => (string)$q['type'], 'text' => (string)$q['text'], 'points' => (float)$q['points']];
        foreach (['description', 'language', 'starter'] as $k) {
            if (isset($q[$k]) && is_string($q[$k])) {
                $o[$k] = $q[$k];
            }
        }
        if (isset($q['options']) && is_array($q['options'])) {
            $o['options'] = array_map(fn($x) => ['id' => (string)$x['id'], 'text' => (string)$x['text']] + ($scheme ? ['correct' => !empty($x['correct'])] : []), $q['options']);
        }
        if ($scheme && isset($q['accepted']) && is_array($q['accepted'])) {
            $o['accepted'] = array_map('strval', $q['accepted']);
        }
        if ($scheme && isset($q['tolerance'])) {
            $o['tolerance'] = (float)$q['tolerance'];
        }
        if (isset($q['pairs']) && is_array($q['pairs'])) {
            if ($scheme) {
                $o['pairs'] = array_map(fn($x) => ['id' => (string)$x['id'], 'left' => (string)$x['left'], 'right' => (string)$x['right']], $q['pairs']);
            } else {
                $rights = array_map(fn($x) => (string)$x['right'], $q['pairs']);
                sort($rights);
                $o['pairs'] = ['left' => array_map(fn($x) => ['id' => (string)$x['id'], 'left' => (string)$x['left']], $q['pairs']), 'rightChoices' => $rights];
            }
        }
        return $o;
    }

    /** @return list<array<string,mixed>> */
    public static function listSubmissions(string $assignmentId, string $status): array
    {
        $out = [];
        foreach (Assignments::listSubmissions($assignmentId) as $sub) {
            if ($status !== 'any' && ($sub['status'] ?? '') !== $status) {
                continue;
            }
            if (self::hidden($sub)) {
                continue;
            }
            $out[] = [
                'submissionId' => (string)$sub['id'],
                'variant' => $sub['variant'] ?? null,
                'status' => (string)$sub['status'],
                'submittedAt' => $sub['submittedAt'] ?? null,
                'late' => !empty($sub['late']),
                'hasStagedMarks' => McpDrafts::get($assignmentId, (string)$sub['id']) !== null,
            ];
        }
        // Anonymous order: by submission time, not by name.
        usort($out, fn($a, $b) => (int)$a['submittedAt'] <=> (int)$b['submittedAt']);
        return $out;
    }

    /** Policy hideWorking: attempts the student has not handed in are not shown. */
    private static function hidden(array $sub): bool
    {
        return ($sub['status'] ?? '') === 'working' && McpPolicies::enabled('hideWorking');
    }

    /**
     * Looks up attempts across all assignments by submission id or by a student's name. The name is only
     * a search key: Assignments resolves it and hands back ids, so no name ever passes through this class
     * or into the response. Each hit carries the same anonymous summary as list_submissions.
     *
     * @return list<array<string,mixed>>
     */
    public static function find(string $query): array
    {
        $out = [];
        foreach (Assignments::findSubmissionRefs($query) as [$assignmentId, $sid]) {
            $sub = Assignments::getSubmission($assignmentId, $sid);
            $assignment = Assignments::getAssignment($assignmentId);
            if ($sub === null || $assignment === null || self::hidden($sub)) {
                continue;
            }
            $out[] = [
                'examId' => $assignmentId,
                'examTitle' => (string)$assignment['title'],
                'submissionId' => (string)$sub['id'],
                'variant' => $sub['variant'] ?? null,
                'status' => (string)($sub['status'] ?? 'submitted'),
                'submittedAt' => $sub['submittedAt'] ?? null,
                'late' => !empty($sub['late']),
                'hasStagedMarks' => McpDrafts::get($assignmentId, (string)$sub['id']) !== null,
            ];
        }
        return $out;
    }

    /** One submission: answers and existing marks, no identity. */
    public static function submission(string $assignmentId, string $sid): ?array
    {
        $sub = Assignments::getSubmission($assignmentId, $sid);
        if ($sub === null || self::hidden($sub)) {
            return null;
        }
        $assignment = Assignments::getAssignment($assignmentId, $sub['variant'] ?? null);
        $scheme = McpPolicies::enabled('showCorrectAnswers');
        $drawings = McpPolicies::enabled('allowDrawings');
        $answers = [];
        $files = [];
        foreach ((array)($sub['answers'] ?? []) as $qid => $a) {
            if (is_array($a) && isset($a['file'])) {
                if ($drawings) {
                    $files[(string)$qid] = (string)$a['file'];
                    $a = ['file' => (string)$a['file']];
                } else {
                    $a = ['drawing' => 'not available: the teacher has not allowed reading drawings'];
                }
            }
            $answers[(string)$qid] = $a;
        }
        $draft = McpDrafts::get($assignmentId, $sid);
        return [
            'submissionId' => (string)$sub['id'],
            'examId' => $assignmentId,
            'variant' => $sub['variant'] ?? null,
            'status' => (string)$sub['status'],
            'submittedAt' => $sub['submittedAt'] ?? null,
            'late' => !empty($sub['late']),
            'maxScore' => $assignment === null ? null : round(Assignments::maxScore($assignment), 2),
            'questions' => $assignment === null ? [] : self::questions($assignment['questions']),
            'answers' => (object)$answers,
            'files' => (object)$files,
            // Automatic scores say which answers were right, so they follow the marking scheme policy.
            'autoScores' => (object)($scheme ? (array)($sub['autoScores'] ?? []) : []),
            'teacherScores' => (object)(array)($sub['scores'] ?? []),
            'teacherComment' => (string)($sub['comment'] ?? ''),
            'teacherTaskComments' => (object)(array)($sub['qComments'] ?? []),
            'stagedMarks' => $draft === null ? null : [
                'scores' => (object)$draft['scores'],
                'comment' => (string)$draft['comment'],
                'taskComments' => (object)(array)($draft['qComments'] ?? []),
            ],
        ];
    }

    /** A drawing the student submitted, as raw PNG/JPEG bytes (inline-safe image types only). */
    public static function image(string $assignmentId, string $sid, string $file): ?array
    {
        $sub = Assignments::getSubmission($assignmentId, $sid);
        if ($sub === null || self::hidden($sub) || !McpPolicies::enabled('allowDrawings')) {
            return null;
        }
        $f = Assignments::submissionFile($assignmentId, $sid, $file);
        if ($f === null || !$f['inline'] || filesize($f['path']) > 5 * 1024 * 1024) {
            return null;
        }
        $mime = $f['ext'] === 'jpg' ? 'image/jpeg' : 'image/' . $f['ext'];
        return ['mime' => $mime, 'data' => base64_encode((string)file_get_contents($f['path']))];
    }

    /**
     * Validates and stages marks. Never touches the submission file.
     *
     * @param array<string,mixed> $scores qid => points
     * @param array<string,mixed> $rationale qid => short reason
     */
    public static function stage(string $assignmentId, string $sid, array $scores, string $comment, array $rationale, string $tokenId, bool $teacherConfirmed = false, array $taskComments = []): array
    {
        $sub = Assignments::getSubmission($assignmentId, $sid);
        if ($sub === null || self::hidden($sub)) {
            throw new InvalidArgumentException('Unknown submission.');
        }
        $status = (string)($sub['status'] ?? '');
        $onMarked = $status === 'marked';
        if ($onMarked) {
            // Policy "stageOnMarked": off by default. Even when on, the agent must say the teacher agreed in chat.
            if (!McpPolicies::enabled('stageOnMarked')) {
                throw new InvalidArgumentException('This submission is already marked. The teacher has not allowed changes to marked submissions (MCP Policies in MatHub settings).');
            }
            if (!$teacherConfirmed) {
                throw new InvalidArgumentException('This submission is already marked. Tell the teacher what you would change and why, and only after they agree call stage_marks again with teacherConfirmed: true.');
            }
        } elseif ($status !== 'submitted') {
            throw new InvalidArgumentException('Only submissions that are waiting to be marked (status "submitted") can receive staged marks.');
        }
        $assignment = Assignments::getAssignment($assignmentId, $sub['variant'] ?? null);
        $points = [];
        foreach ($assignment['questions'] ?? [] as $q) {
            $points[(string)$q['id']] = (float)$q['points'];
        }
        $clean = [];
        foreach ($scores as $qid => $v) {
            $qid = (string)$qid;
            if (!isset($points[$qid])) {
                throw new InvalidArgumentException("Unknown question id: $qid");
            }
            if (!is_int($v) && !is_float($v)) {
                throw new InvalidArgumentException("Score for $qid must be a number.");
            }
            $v = round((float)$v, 2);
            $max = McpPolicies::enabled('allowBonusPoints') ? 10000.0 : $points[$qid];
            if ($v < 0 || $v > $max) {
                throw new InvalidArgumentException("Score for $qid must be between 0 and {$points[$qid]}" . ($max > $points[$qid] ? ' (bonus points are allowed, but not that many).' : '.'));
            }
            $clean[$qid] = $v;
        }
        if ($clean === []) {
            throw new InvalidArgumentException('No scores given.');
        }
        $why = [];
        foreach ($rationale as $qid => $text) {
            if (isset($points[(string)$qid]) && is_string($text)) {
                $why[(string)$qid] = mb_substr($text, 0, 1000);
            }
        }
        $notes = [];
        foreach ($taskComments as $qid => $text) {
            if (!isset($points[(string)$qid])) {
                throw new InvalidArgumentException("Unknown question id in taskComments: $qid");
            }
            if (is_string($text) && trim($text) !== '') {
                $notes[(string)$qid] = mb_substr(trim($text), 0, 5000);
            }
        }
        if (McpPolicies::enabled('requireRationale')) {
            $missing = array_values(array_filter(array_keys($clean), fn($qid) => trim($why[$qid] ?? '') === ''));
            if ($missing) {
                throw new InvalidArgumentException('The teacher requires a reason for every mark. Add a one-line rationale for: ' . implode(', ', $missing));
            }
        }
        $limit = McpPolicies::int('maxDraftCharacters');
        if ($limit > 0) {
            $size = mb_strlen($comment) + array_sum(array_map('mb_strlen', $why)) + array_sum(array_map('mb_strlen', $notes));
            if ($size > $limit) {
                throw new InvalidArgumentException("This draft has $size characters of comments and reasons; the teacher allows at most $limit per call. Shorten it.");
            }
        }
        $perDay = McpPolicies::int('maxDraftsPerDay');
        if ($perDay > 0 && Throttle::exceeded('mcp-stage-day', $tokenId, $perDay, 86400)) {
            throw new InvalidArgumentException("The daily limit of $perDay drafts for this connection is used up. Try again tomorrow or ask the teacher to raise it.");
        }
        $draft = McpDrafts::put($assignmentId, $sid, $clean, mb_substr($comment, 0, 5000), $why, $tokenId, $onMarked, $notes);
        if ($perDay > 0) {
            Throttle::record('mcp-stage-day', $tokenId, 86400);
        }
        return $draft;
    }
}
