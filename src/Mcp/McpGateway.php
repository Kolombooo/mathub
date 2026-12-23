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
        foreach (Exams::allExams() as $exam) {
            $stats = Exams::submissionStats($exam['id']);
            $out[] = [
                'examId' => (string)$exam['id'],
                'title' => (string)$exam['title'],
                'kind' => (string)($exam['kind'] ?? 'written'),
                'variants' => array_values($exam['variantKeys'] ?? ['A']),
                'maxScore' => round(Exams::maxScore($exam), 2),
                'toMark' => $stats['toMark'],
                'marked' => $stats['marked'],
                'working' => $stats['working'],
                'stagedDrafts' => McpDrafts::count((string)$exam['id']),
            ];
        }
        return $out;
    }

    /** The marking scheme: questions with their correct answers. */
    public static function assignment(string $examId, ?string $variant = null): ?array
    {
        $exam = Exams::getExam($examId, $variant);
        if ($exam === null) {
            return null;
        }
        return [
            'examId' => (string)$exam['id'],
            'title' => (string)$exam['title'],
            'kind' => (string)($exam['kind'] ?? 'written'),
            'variant' => (string)$exam['variant'],
            'maxScore' => round(Exams::maxScore($exam), 2),
            'questions' => array_map([self::class, 'question'], $exam['questions']),
        ];
    }

    private static function question(array $q): array
    {
        $o = ['id' => (string)$q['id'], 'type' => (string)$q['type'], 'text' => (string)$q['text'], 'points' => (float)$q['points']];
        foreach (['description', 'language', 'starter'] as $k) {
            if (isset($q[$k]) && is_string($q[$k])) {
                $o[$k] = $q[$k];
            }
        }
        if (isset($q['options']) && is_array($q['options'])) {
            $o['options'] = array_map(fn($x) => ['id' => (string)$x['id'], 'text' => (string)$x['text'], 'correct' => !empty($x['correct'])], $q['options']);
        }
        if (isset($q['accepted']) && is_array($q['accepted'])) {
            $o['accepted'] = array_map('strval', $q['accepted']);
        }
        if (isset($q['tolerance'])) {
            $o['tolerance'] = (float)$q['tolerance'];
        }
        if (isset($q['pairs']) && is_array($q['pairs'])) {
            $o['pairs'] = array_map(fn($x) => ['id' => (string)$x['id'], 'left' => (string)$x['left'], 'right' => (string)$x['right']], $q['pairs']);
        }
        return $o;
    }

    /** @return list<array<string,mixed>> */
    public static function listSubmissions(string $examId, string $status): array
    {
        $out = [];
        foreach (Exams::listSubmissions($examId) as $sub) {
            if ($status !== 'any' && ($sub['status'] ?? '') !== $status) {
                continue;
            }
            $out[] = [
                'submissionId' => (string)$sub['id'],
                'variant' => $sub['variant'] ?? null,
                'status' => (string)$sub['status'],
                'submittedAt' => $sub['submittedAt'] ?? null,
                'late' => !empty($sub['late']),
                'hasStagedMarks' => McpDrafts::get($examId, (string)$sub['id']) !== null,
            ];
        }
        // Anonymous order: by submission time, not by name.
        usort($out, fn($a, $b) => (int)$a['submittedAt'] <=> (int)$b['submittedAt']);
        return $out;
    }

    /** One submission: answers and existing marks, no identity. */
    public static function submission(string $examId, string $sid): ?array
    {
        $sub = Exams::getSubmission($examId, $sid);
        if ($sub === null) {
            return null;
        }
        $exam = Exams::getExam($examId, $sub['variant'] ?? null);
        $answers = [];
        $files = [];
        foreach ((array)($sub['answers'] ?? []) as $qid => $a) {
            if (is_array($a) && isset($a['file'])) {
                $files[(string)$qid] = (string)$a['file'];
                $a = ['file' => (string)$a['file']];
            }
            $answers[(string)$qid] = $a;
        }
        $draft = McpDrafts::get($examId, $sid);
        return [
            'submissionId' => (string)$sub['id'],
            'examId' => $examId,
            'variant' => $sub['variant'] ?? null,
            'status' => (string)$sub['status'],
            'submittedAt' => $sub['submittedAt'] ?? null,
            'late' => !empty($sub['late']),
            'maxScore' => $exam === null ? null : round(Exams::maxScore($exam), 2),
            'questions' => $exam === null ? [] : array_map([self::class, 'question'], $exam['questions']),
            'answers' => (object)$answers,
            'files' => (object)$files,
            'autoScores' => (object)(array)($sub['autoScores'] ?? []),
            'teacherScores' => (object)(array)($sub['scores'] ?? []),
            'stagedMarks' => $draft === null ? null : ['scores' => (object)$draft['scores'], 'comment' => (string)$draft['comment']],
        ];
    }

    /** A drawing the student submitted, as raw PNG/JPEG bytes (inline-safe image types only). */
    public static function image(string $examId, string $sid, string $file): ?array
    {
        $f = Exams::submissionFile($examId, $sid, $file);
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
    public static function stage(string $examId, string $sid, array $scores, string $comment, array $rationale, string $tokenId): array
    {
        $sub = Exams::getSubmission($examId, $sid);
        if ($sub === null) {
            throw new InvalidArgumentException('Unknown submission.');
        }
        if (($sub['status'] ?? '') !== 'submitted') {
            throw new InvalidArgumentException('Only submissions that are waiting to be marked (status "submitted") can receive staged marks.');
        }
        $exam = Exams::getExam($examId, $sub['variant'] ?? null);
        $points = [];
        foreach ($exam['questions'] ?? [] as $q) {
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
            if ($v < 0 || $v > $points[$qid]) {
                throw new InvalidArgumentException("Score for $qid must be between 0 and {$points[$qid]}.");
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
        return McpDrafts::put($examId, $sid, $clean, mb_substr($comment, 0, 5000), $why, $tokenId);
    }
}
