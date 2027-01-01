<?php

final class Assignments
{
    public const TYPES = ['radio', 'checkbox', 'select', 'short_text', 'number', 'long_text', 'match', 'draw', 'code', 'essay'];

    /**
     * Exam content kinds. `written` = the classic question types, `code` = a list
     * of coding assignments (one `code` question each), `essay` = one long-form
     * document (a single `essay` question). The kind is chosen when the content
     * is created.
     */
    public const KINDS = ['written', 'code', 'essay'];
    /** Essay answers are HTML (see cleanEssayHtml); pasted pictures are inline data URIs. */
    public const MAX_ESSAY_BYTES = 8 * 1024 * 1024;
    public const CODE_LANGUAGES = ['python', 'javascript'];
    public const MAX_CODE_CHARS = 100000;
    /** Per-student server draft of code answers (autosave); see saveDraft(). */
    private const DRAFT_MIN_INTERVAL_SEC = 1;

    /** Event types the teacher should see in red. */
    public const FLAG_TYPES = ['left_page', 'fullscreen_exit', 'page_closed', 'page_reopened', 'heartbeat_lost', 'guard_missing', 'late_submit', 'paste_blocked'];
    /** Events the browser may report on its own while the page is going away. */
    public const BEACON_TYPES = ['page_closed'];
    /**
     * Event types only the server may create (server clock, tamper-resistant).
     * Anything the client submits with one of these types is discarded.
     */
    public const SERVER_TYPES = ['page_closed', 'heartbeat_lost', 'guard_missing', 'late_submit', 'unlocked'];
    public const DEFAULT_SETTINGS = ['monitor' => true, 'fullscreen' => true, 'timeLimitMin' => 0];
    /** exam = timed and guarded (the original behaviour); classwork = open until unpublished; homework = has a due date. */
    public const TYPES_OF_ASSIGNMENT = ['exam', 'classwork', 'homework'];
    public const MAX_EXTRA_MIN = 600;

    /** The exam page pings the server this often (seconds); see exam.js. */
    public const HEARTBEAT_SEC = 10;
    /** Silence longer than this is recorded as `heartbeat_lost`. */
    public const HEARTBEAT_GAP_SEC = 45;
    /** A working student whose browser has been silent this long is shown as Idle. */
    public const IDLE_AFTER_SEC = 600;
    /** Slack on the time limit for slow connections / clock skew before a submission counts as late. */
    public const TIME_GRACE_SEC = 60;
    private const MAX_EVENTS = 1000;

    public const MAX_FILE_BYTES = 10 * 1024 * 1024;
    private const INLINE_IMAGE_EXT = ['png', 'jpg', 'jpeg', 'gif', 'webp'];

    // ---------- Paths / ids ----------

    public static function validId(string $id): bool
    {
        return (bool)preg_match('/^[a-z0-9][a-z0-9-]{0,80}$/', $id);
    }

    private static function assignmentsRoot(): string
    {
        return Config::dataDir() . '/exams';
    }

    private static function assignmentDir(string $assignmentId): ?string
    {
        return self::validId($assignmentId) ? self::assignmentsRoot() . '/' . $assignmentId : null;
    }

    private static function newId(): string
    {
        return bin2hex(random_bytes(6));
    }

    private static function readJson(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string)file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    private static function writeJson(string $path, array $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        // Write to a temp file and rename: readers never see a half-written file.
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new StorageException('Could not write ' . basename($path));
        }
    }

    // ---------- Exam content (the teacher's question library) ----------
    //
    // An ExamContent is a titled series of questions stored once in
    // data/exam_contents/<id>.json. An Exam (below) points at exactly one.

    private static function contentsDir(): string
    {
        return Config::dataDir() . '/exam_contents';
    }

    public static function listContents(): array
    {
        $out = [];
        foreach (glob(self::contentsDir() . '/*.json') ?: [] as $file) {
            $c = self::readJson($file);
            if ($c !== null && isset($c['id'])) {
                $out[] = self::normalizeContent($c);
            }
        }
        usort($out, fn($a, $b) => strcasecmp($a['title'] ?? '', $b['title'] ?? ''));
        return $out;
    }

    public static function getContent(string $id): ?array
    {
        if (!self::validId($id)) {
            return null;
        }
        $c = self::readJson(self::contentsDir() . '/' . $id . '.json');
        return $c === null ? null : self::normalizeContent($c);
    }

    /**
     * Gives a stored content its in-memory shape. Variants live under `variants`
     * as [{key: 'A', questions: [...]}, ...]; content written before variants
     * existed has only `questions`, which becomes variant A. `questions` on the
     * result always mirrors the first variant, so code that ignores variants
     * keeps working.
     */
    private static function normalizeContent(array $c): array
    {
        $c['kind'] = self::kindOf($c);
        $variants = [];
        foreach ((array)($c['variants'] ?? []) as $v) {
            $key = is_array($v) ? (string)($v['key'] ?? '') : '';
            if (preg_match('/^[A-Z]$/', $key) && !isset($variants[$key])) {
                $variants[$key] = ['key' => $key, 'questions' => self::knownQuestions($v['questions'] ?? [])];
            }
        }
        if (!$variants) {
            $variants['A'] = ['key' => 'A', 'questions' => self::knownQuestions($c['questions'] ?? [])];
        }
        ksort($variants);
        $c['variants'] = array_values($variants);
        $c['questions'] = $c['variants'][0]['questions'];
        return $c;
    }

    /** Variant letters of a content, in order. */
    public static function variantKeys(array $content): array
    {
        return array_map(fn($v) => $v['key'], $content['variants'] ?? [['key' => 'A']]);
    }

    /** Questions of one variant (the first variant when $key is unknown or null). */
    public static function variantQuestions(array $content, ?string $key): array
    {
        foreach ($content['variants'] as $v) {
            if ($v['key'] === $key) {
                return $v['questions'];
            }
        }
        return $content['variants'][0]['questions'];
    }

    public static function resolveVariant(array $content, ?string $key): string
    {
        $keys = self::variantKeys($content);
        return in_array($key, $keys, true) ? $key : $keys[0];
    }

    private static function writeContent(array $c): void
    {
        $c['questions'] = $c['variants'][0]['questions']; // mirror for older readers
        self::writeJson(self::contentsDir() . '/' . $c['id'] . '.json', $c);
    }

    /**
     * Where Pyodide (Python in the browser) is loaded from. Pinned to one release so
     * an upstream update cannot change behaviour mid-exam. Override with the
     * MATHUB_PYODIDE_URL environment variable (must end in "/") to self-host.
     */
    public static function pyodideBase(): string
    {
        $url = (string)getenv('MATHUB_PYODIDE_URL');
        return $url !== '' ? rtrim($url, '/') . '/' : 'https://cdn.jsdelivr.net/pyodide/v314.0.8/full/';
    }

    /** Drops questions of types that no longer exist (e.g. the removed file upload). */
    private static function knownQuestions($questions): array
    {
        return array_values(array_filter((array)$questions, fn($q) => is_array($q) && in_array($q['type'] ?? '', self::TYPES, true)));
    }

    public static function kindOf(array $content): string
    {
        return in_array($content['kind'] ?? '', self::KINDS, true) ? $content['kind'] : 'written';
    }

    /** Question types a content of this kind may contain. */
    public static function typesForKind(string $kind): array
    {
        if ($kind === 'code') {
            return ['code'];
        }
        if ($kind === 'essay') {
            return ['essay'];
        }
        return array_values(array_diff(self::TYPES, ['code', 'essay']));
    }

    public static function createContent(string $title, array $questions = [], string $kind = 'written'): string
    {
        $kind = in_array($kind, self::KINDS, true) ? $kind : 'written';
        $title = trim($title);
        if ($title === '') {
            throw new StorageException(I18n::ui('Paper title cannot be empty.'));
        }
        $base = Storage::slugify($title);
        $id = $base;
        $i = 2;
        while (is_file(self::contentsDir() . '/' . $id . '.json')) {
            $id = $base . '-' . $i++;
        }
        self::writeJson(self::contentsDir() . '/' . $id . '.json', [
            'id' => $id,
            'title' => mb_substr($title, 0, 200),
            'createdAt' => time(),
            'updatedAt' => time(),
            'kind' => $kind,
            'variants' => [['key' => 'A', 'questions' => $questions]],
            'questions' => $questions,
        ]);
        return $id;
    }

    /** Cleans questions from the editor or an import for a content of this kind. */
    public static function cleanQuestionsForKind(string $kind, array $rawQuestions): array
    {
        $allowed = self::typesForKind($kind);
        $questions = array_values(array_filter(
            self::normalizeQuestions($rawQuestions),
            fn($q) => in_array($q['type'], $allowed, true)
        ));
        return $kind === 'essay' ? array_slice($questions, 0, 1) : $questions; // one document per exam
    }

    /** Copies a content with all its variants. */
    public static function duplicateContent(array $content, string $title): string
    {
        $id = self::createContent($title, $content['questions'], $content['kind']);
        $copy = self::getContent($id);
        $copy['variants'] = $content['variants'];
        self::writeContent($copy);
        return $id;
    }

    public static function saveContent(string $id, string $title, array $rawQuestions, ?string $variant = null): void
    {
        $c = self::getContent($id);
        if ($c === null) {
            throw new StorageException(I18n::ui('Paper not found.'));
        }
        $title = trim($title);
        if ($title === '') {
            throw new StorageException(I18n::ui('Paper title cannot be empty.'));
        }
        $c['title'] = mb_substr($title, 0, 200);
        $variant = self::resolveVariant($c, $variant);
        $questions = self::cleanQuestionsForKind($c['kind'], $rawQuestions);
        foreach ($c['variants'] as &$v) {
            if ($v['key'] === $variant) {
                $v['questions'] = $questions;
            }
        }
        unset($v);
        $c['updatedAt'] = time();
        self::writeContent($c);
    }

    /**
     * Adds the next free letter as a variant. $copyFrom = a variant letter to
     * duplicate, or null to start empty. Every exam already using this content
     * gets a code for the new variant. Returns the new letter.
     */
    public static function addVariant(string $id, ?string $copyFrom): string
    {
        $c = self::getContent($id);
        if ($c === null) {
            throw new StorageException(I18n::ui('Paper not found.'));
        }
        $keys = self::variantKeys($c);
        $new = null;
        foreach (range('A', 'Z') as $letter) {
            if (!in_array($letter, $keys, true)) {
                $new = $letter;
                break;
            }
        }
        if ($new === null) {
            throw new StorageException(I18n::ui('A paper can have at most 26 variants.'));
        }
        $questions = [];
        if ($copyFrom !== null && in_array($copyFrom, $keys, true)) {
            $questions = self::variantQuestions($c, $copyFrom);
        }
        $c['variants'][] = ['key' => $new, 'questions' => $questions];
        $c['updatedAt'] = time();
        self::writeContent($c);
        foreach (self::contentUsage($id) as $assignment) {
            self::assignCodes($assignment['id']);
        }
        return $new;
    }

    public static function deleteVariant(string $id, string $key): void
    {
        $c = self::getContent($id);
        if ($c === null || !in_array($key, self::variantKeys($c), true)) {
            throw new StorageException(I18n::ui('Variant not found.'));
        }
        if (count($c['variants']) < 2) {
            throw new StorageException(I18n::ui('The last variant cannot be deleted.'));
        }
        foreach (self::contentUsage($id) as $assignment) {
            foreach (self::listSubmissions($assignment['id']) as $sub) {
                if (self::resolveVariant($c, $sub['variant'] ?? null) === $key) {
                    throw new StorageException(I18n::ui('Students already submitted this variant, so it cannot be deleted.'));
                }
            }
        }
        $c['variants'] = array_values(array_filter($c['variants'], fn($v) => $v['key'] !== $key));
        $c['updatedAt'] = time();
        self::writeContent($c);
    }

    /** Variant questions as a portable JSON document (ids are not exported). */
    public static function exportVariant(array $content, string $key): array
    {
        $questions = array_map(function ($q) {
            unset($q['id']);
            foreach (['options', 'pairs'] as $list) {
                if (isset($q[$list])) {
                    $q[$list] = array_map(function ($x) { unset($x['id']); return $x; }, $q[$list]);
                }
            }
            return $q;
        }, self::variantQuestions($content, $key));
        return ['format' => 'mathub-questions', 'version' => 1, 'kind' => $content['kind'], 'questions' => $questions];
    }

    /**
     * Imports a JSON document into a variant: replaces its questions or appends.
     * Accepts the export format or a bare list of questions. Returns the number
     * of questions imported.
     */
    public static function importVariant(string $id, string $key, string $json, bool $replace): int
    {
        $c = self::getContent($id);
        if ($c === null || !in_array($key, self::variantKeys($c), true)) {
            throw new StorageException(I18n::ui('Variant not found.'));
        }
        $data = json_decode($json, true);
        $list = is_array($data) && isset($data['questions']) ? $data['questions'] : $data;
        if (!is_array($list) || !array_is_list($list)) {
            throw new StorageException(I18n::ui('This is not a valid questions file.'));
        }
        $imported = self::cleanQuestionsForKind($c['kind'], $list);
        if (!$imported) {
            throw new StorageException(I18n::ui('No questions of this assignment type were found in the file.'));
        }
        foreach ($c['variants'] as &$v) {
            if ($v['key'] === $key) {
                $merged = $replace ? $imported : array_merge($v['questions'], $imported);
                // Re-run so appended questions never collide with existing ids.
                $v['questions'] = self::cleanQuestionsForKind($c['kind'], $merged);
            }
        }
        unset($v);
        $c['updatedAt'] = time();
        self::writeContent($c);
        return count($imported);
    }

    /** Exams (any class) that use this content. */
    public static function contentUsage(string $contentId): array
    {
        return array_values(array_filter(self::allAssignments(), fn($e) => ($e['contentId'] ?? null) === $contentId));
    }

    public static function deleteContent(string $id): void
    {
        if (!self::validId($id) || self::getContent($id) === null) {
            return;
        }
        if (self::contentUsage($id)) {
            throw new StorageException(I18n::ui('This paper is used by an assignment. Detach or delete those assignments first.'));
        }
        @unlink(self::contentsDir() . '/' . $id . '.json');
    }

    public static function contentMaxScore(array $content): float
    {
        return array_sum(array_map(fn($q) => (float)$q['points'], $content['questions']));
    }

    // ---------- Exams ----------
    //
    // An Exam is global: it is not tied to a class, topic or lesson, only to
    // one ExamContent in the library. It has its own code. Students enter the code, then their name. The questions
    // come from exactly one ExamContent (`contentId`). Submissions and uploaded
    // files stay in the exam's folder.

    /** Raw exam.json as stored (no content merged in). */
    private static function rawAssignment(string $assignmentId): ?array
    {
        $dir = self::assignmentDir($assignmentId);
        return $dir === null ? null : self::readJson($dir . '/exam.json');
    }

    /**
     * Merges the exam's content into it, so callers can keep using
     * $assignment['questions']. Exams not yet migrated fall back to their own
     * embedded questions (read-only), so old data keeps working.
     */
    private static function hydrate(array $assignment, ?string $variant = null): array
    {
        $assignment['lang'] = isset($assignment['lang']) && I18n::isAvailable((string)$assignment['lang']) ? (string)$assignment['lang'] : I18n::defaultLang();
        $content = !empty($assignment['contentId']) ? self::getContent((string)$assignment['contentId']) : null;
        if ($content !== null) {
            $variant = self::resolveVariant($content, $variant);
            $assignment['questions'] = self::variantQuestions($content, $variant);
            $assignment['kind'] = $content['kind'];
            $assignment['contentTitle'] = $content['title'];
            $assignment['variantKeys'] = self::variantKeys($content);
        } else {
            $variant = 'A';
            $assignment['questions'] = !empty($assignment['contentId']) ? [] : self::knownQuestions($assignment['questions'] ?? []);
            $assignment['kind'] = $assignment['kind'] ?? 'written';
            $assignment['contentTitle'] = null;
            $assignment['variantKeys'] = ['A'];
        }
        // One code per variant. Exams from before variants have a single `code`, which belongs to the first variant.
        $codes = [];
        foreach ($assignment['variantKeys'] as $i => $key) {
            $code = (string)($assignment['codes'][$key] ?? ($i === 0 ? ($assignment['code'] ?? '') : ''));
            if ($code !== '') {
                $codes[$key] = $code;
            }
        }
        $assignment['codes'] = $codes;
        $assignment['variant'] = $variant;
        $assignment['code'] = $codes[$variant] ?? '';
        return $assignment;
    }

    public static function listAssignments(bool $publishedOnly = false): array
    {
        $root = self::assignmentsRoot();
        $out = [];
        foreach (is_dir($root) ? scandir($root) : [] as $entry) {
            if ($entry === '.' || $entry === '..' || !self::validId($entry)) {
                continue;
            }
            $assignment = self::getAssignment($entry);
            if ($assignment === null || ($publishedOnly && !self::isOpen($assignment))) {
                continue;
            }
            $out[] = $assignment;
        }
        usort($out, fn($a, $b) => ($b['createdAt'] ?? 0) <=> ($a['createdAt'] ?? 0));
        return $out;
    }

    /** Every exam. */
    public static function allAssignments(): array
    {
        return self::listAssignments();
    }

    /** $variant: the variant letter whose questions to load (default: the first). */
    public static function getAssignment(string $assignmentId, ?string $variant = null): ?array
    {
        $assignment = self::rawAssignment($assignmentId);
        return $assignment === null ? null : self::hydrate($assignment, $variant);
    }

    /** The exam as one student sees it: the variant their submission belongs to. */
    public static function getAssignmentForSubmission(string $assignmentId, string $sid): ?array
    {
        $sub = self::getSubmission($assignmentId, $sid);
        return self::getAssignment($assignmentId, $sub['variant'] ?? null);
    }

    /** Gives every variant of the exam's content a code (existing codes are kept). */
    public static function assignCodes(string $assignmentId): void
    {
        $raw = self::rawAssignment($assignmentId);
        if ($raw === null) {
            return;
        }
        $assignment = self::hydrate($raw);
        $codes = $assignment['codes'];
        $changed = false;
        foreach ($assignment['variantKeys'] as $key) {
            if (empty($codes[$key])) {
                $codes[$key] = self::generateCode(array_values($codes));
                $changed = true;
            }
        }
        if ($changed || ($raw['codes'] ?? null) !== $codes) {
            $raw['codes'] = $codes;
            $raw['code'] = $codes[$assignment['variantKeys'][0]];
            self::writeJson(self::assignmentDir($assignmentId) . '/exam.json', $raw);
        }
    }

    public static function normalizeCode(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($code)));
    }

    /** @param list<string> $avoid codes picked but not saved yet */
    public static function generateCode(array $avoid = []): string
    {
        // Unambiguous characters only (no 0/O, 1/I/L).
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (self::findByCode($code) !== null || in_array($code, $avoid, true));
        return $code;
    }

    /** Finds the exam a code belongs to (case-insensitive), whether published or not. The result is loaded for the variant the code belongs to. */
    public static function findByCode(string $code): ?array
    {
        $code = self::normalizeCode($code);
        if ($code === '') {
            return null;
        }
        foreach (self::allAssignments() as $assignment) {
            foreach ($assignment['codes'] as $key => $c) {
                if (self::normalizeCode((string)$c) === $code) {
                    return self::getAssignment($assignment['id'], (string)$key);
                }
            }
        }
        return null;
    }

    /** Ids that would collide with fixed /exams/<word> routes. */
    private const RESERVED_IDS = ['enter', 'code-runner', 'free', 'csrf'];

    public static function createAssignment(string $title, ?string $contentId, ?string $lang = null, string $type = 'exam', ?int $dueAt = null): string
    {
        $title = trim($title);
        if ($title === '') {
            throw new StorageException(I18n::ui('Assignment title cannot be empty.'));
        }
        if ($contentId !== null && $contentId !== '' && self::getContent($contentId) === null) {
            throw new StorageException(I18n::ui('Paper not found.'));
        }
        $base = Storage::slugify($title);
        $id = $base;
        $i = 2;
        while (in_array($id, self::RESERVED_IDS, true) || is_dir(self::assignmentsRoot() . '/' . $id)) {
            $id = $base . '-' . $i++;
        }
        self::writeJson(self::assignmentsRoot() . '/' . $id . '/exam.json', [
            'id' => $id,
            'title' => $title,
            'published' => false,
            'createdAt' => time(),
            'lang' => $lang !== null && I18n::isAvailable($lang) ? $lang : I18n::defaultLang(),
            'contentId' => $contentId !== '' ? $contentId : null,
            'code' => self::generateCode(),
            'settings' => new stdClass(),
            'type' => in_array($type, self::TYPES_OF_ASSIGNMENT, true) ? $type : 'exam',
            'dueAt' => $type === 'homework' && $dueAt !== null && $dueAt > 0 ? $dueAt : null,
        ]);
        self::assignCodes($id);
        return $id;
    }

    /** 'exam' (also for every assignment saved before types existed), 'classwork' or 'homework'. */
    public static function typeOf(array $assignment): string
    {
        $t = (string)($assignment['type'] ?? 'exam');
        return in_array($t, self::TYPES_OF_ASSIGNMENT, true) ? $t : 'exam';
    }

    // ---------- Schedule, grades, late penalty ----------

    /** Default grade scale (Czech 1-5): a grade is given from `min` percent upwards. */
    public const DEFAULT_GRADES = [['label' => '1', 'min' => 90], ['label' => '2', 'min' => 75], ['label' => '3', 'min' => 60], ['label' => '4', 'min' => 45], ['label' => '5', 'min' => 0]];

    /** @return array{enabled:bool, opensAt:?int, closesAt:?int} */
    public static function scheduleOf(array $assignment): array
    {
        $s = (array)($assignment['schedule'] ?? []);
        $at = fn($v) => is_numeric($v) && (int)$v > 0 ? (int)$v : null;
        return ['enabled' => !empty($s['enabled']), 'opensAt' => $at($s['opensAt'] ?? null), 'closesAt' => $at($s['closesAt'] ?? null)];
    }

    /** Where the schedule puts the assignment right now: 'open' | 'before' | 'after' ('open' when scheduling is off). */
    public static function scheduleState(array $assignment, ?int $now = null): string
    {
        $s = self::scheduleOf($assignment);
        $now ??= time();
        if (!$s['enabled']) {
            return 'open';
        }
        if ($s['opensAt'] !== null && $now < $s['opensAt']) {
            return 'before';
        }
        if ($s['closesAt'] !== null && $now >= $s['closesAt']) {
            return 'after';
        }
        return 'open';
    }

    /** Students can start it: published, and inside its schedule when one is switched on. */
    public static function isOpen(array $assignment, ?int $now = null): bool
    {
        return !empty($assignment['published']) && self::scheduleState($assignment, $now) === 'open';
    }

    public static function saveSchedule(string $assignmentId, array $in): void
    {
        $assignment = self::rawAssignment($assignmentId);
        if ($assignment === null) {
            throw new StorageException(I18n::ui('Assignment not found.'));
        }
        $s = ['enabled' => !empty($in['enabled']), 'opensAt' => null, 'closesAt' => null];
        foreach (['opensAt', 'closesAt'] as $k) {
            $v = $in[$k] ?? null;
            $s[$k] = is_numeric($v) && (int)$v > 0 ? (int)$v : null;
        }
        if ($s['enabled'] && $s['opensAt'] !== null && $s['closesAt'] !== null && $s['closesAt'] <= $s['opensAt']) {
            throw new StorageException(I18n::ui('The closing time must be after the opening time.'));
        }
        $assignment['schedule'] = $s;
        self::writeJson(self::assignmentDir($assignmentId) . '/exam.json', $assignment);
    }

    /** @return array{gradesEnabled:bool, grades:list<array{label:string,min:float}>, showPercent:bool, latePenaltyPct:float} */
    public static function gradingOf(array $assignment): array
    {
        $g = (array)($assignment['grading'] ?? []);
        $grades = [];
        foreach ((array)($g['grades'] ?? self::DEFAULT_GRADES) as $row) {
            if (is_array($row) && isset($row['label'], $row['min']) && trim((string)$row['label']) !== '' && is_numeric($row['min'])) {
                $grades[] = ['label' => mb_substr(trim((string)$row['label']), 0, 8), 'min' => max(0.0, min(100.0, (float)$row['min']))];
            }
        }
        $grades = array_slice($grades, 0, 12);
        usort($grades, fn($a, $b) => $b['min'] <=> $a['min']);
        return [
            'gradesEnabled' => !empty($g['gradesEnabled']),
            'grades' => $grades ?: self::DEFAULT_GRADES,
            'showPercent' => !array_key_exists('showPercent', $g) || !empty($g['showPercent']),
            'latePenaltyPct' => max(0.0, min(100.0, round((float)($g['latePenaltyPct'] ?? 0), 2))),
        ];
    }

    public static function saveGrading(string $assignmentId, array $in): void
    {
        $assignment = self::rawAssignment($assignmentId);
        if ($assignment === null) {
            throw new StorageException(I18n::ui('Assignment not found.'));
        }
        $assignment['grading'] = self::gradingOf(['grading' => $in]);
        self::writeJson(self::assignmentDir($assignmentId) . '/exam.json', $assignment);
    }

    /** The grade label for a percentage, or null when grades are off or none fits. */
    public static function gradeFor(array $grading, float $percent): ?string
    {
        if (empty($grading['gradesEnabled'])) {
            return null;
        }
        foreach ($grading['grades'] as $row) {
            if ($percent + 1e-9 >= $row['min']) {
                return $row['label'];
            }
        }
        return null;
    }

    /** Settings as the student runtime sees them: only exams are timed and guarded. */
    public static function settingsOf(array $assignment): array
    {
        $s = array_merge(self::DEFAULT_SETTINGS, array_intersect_key((array)($assignment['settings'] ?? []), self::DEFAULT_SETTINGS));
        if (self::typeOf($assignment) !== 'exam') {
            $s = ['monitor' => false, 'fullscreen' => false, 'timeLimitMin' => 0];
        }
        return $s;
    }

    /**
     * When this student's time runs out (unix seconds), or null when there is no limit. Limit + the
     * extra minutes given to everybody + the ones given to this student; an unlocked submission
     * (see unlockSubmission) can be pushed further by `reopenUntil`.
     */
    public static function deadlineAt(array $assignment, array $sub): ?int
    {
        $limit = (int)self::settingsOf($assignment)['timeLimitMin'];
        if ($limit <= 0) {
            return null;
        }
        $extra = (int)($assignment['extraMinutes'] ?? 0) + (int)($sub['extraMinutes'] ?? 0);
        return max((int)$sub['startedAt'] + ($limit + $extra) * 60, (int)($sub['reopenUntil'] ?? 0));
    }

    /** Adds (or, when negative, takes back) minutes for the whole exam. Only while a timed exam is published. */
    public static function addExtraTime(string $assignmentId, int $minutes): int
    {
        $assignment = self::rawAssignment($assignmentId);
        if ($assignment === null) {
            throw new StorageException(I18n::ui('Assignment not found.'));
        }
        if (self::typeOf($assignment) !== 'exam' || (int)self::settingsOf($assignment)['timeLimitMin'] <= 0 || empty($assignment['published'])) {
            throw new StorageException(I18n::ui('Extra time can only be given while a timed assignment is active.'));
        }
        $assignment['extraMinutes'] = max(0, min(self::MAX_EXTRA_MIN, (int)($assignment['extraMinutes'] ?? 0) + $minutes));
        self::writeJson(self::assignmentDir($assignmentId) . '/exam.json', $assignment);
        return (int)$assignment['extraMinutes'];
    }

    /** Adds minutes for one student who is still working. */
    public static function addExtraTimeFor(string $assignmentId, string $sid, int $minutes): int
    {
        $assignment = self::rawAssignment($assignmentId);
        if ($assignment === null) {
            throw new StorageException(I18n::ui('Assignment not found.'));
        }
        if (self::typeOf($assignment) !== 'exam' || (int)self::settingsOf($assignment)['timeLimitMin'] <= 0 || empty($assignment['published'])) {
            throw new StorageException(I18n::ui('Extra time can only be given while a timed assignment is active.'));
        }
        $total = 0;
        $saved = self::mutateSubmission($assignmentId, $sid, function (array $sub) use ($minutes, &$total): ?array {
            if (($sub['status'] ?? '') !== 'working') {
                return null;
            }
            $sub['extraMinutes'] = max(0, min(self::MAX_EXTRA_MIN, (int)($sub['extraMinutes'] ?? 0) + $minutes));
            $total = (int)$sub['extraMinutes'];
            return $sub;
        });
        if ($saved === null) {
            throw new StorageException(I18n::ui('This student is not working on it right now.'));
        }
        return $total;
    }

    public static function submissionCount(string $assignmentId): int
    {
        return count(self::listSubmissions($assignmentId));
    }

    /** Number of attempt files, without reading them (cheap enough for the hot start path). */
    public static function attemptCount(string $assignmentId): int
    {
        $dir = self::assignmentDir($assignmentId);
        return $dir === null ? 0 : count(glob($dir . '/submissions/*.json') ?: []);
    }

    /** @return array{total:int, working:int, toMark:int, marked:int, flagged:int} */
    public static function submissionStats(string $assignmentId): array
    {
        $st = ['total' => 0, 'working' => 0, 'toMark' => 0, 'marked' => 0, 'flagged' => 0];
        foreach (self::listSubmissions($assignmentId) as $sub) {
            $st['total']++;
            $status = $sub['status'] ?? 'submitted';
            if ($status === 'working') {
                $st['working']++;
            } elseif ($status === 'marked') {
                $st['marked']++;
            } else {
                $st['toMark']++;
            }
            if (self::flagSummary($sub)['count'] > 0) {
                $st['flagged']++;
            }
        }
        return $st;
    }

    /** Links an exam that has no content yet to one; later changes go through saveAssignment(). */
    public static function attachContent(string $assignmentId, string $contentId): void
    {
        $assignment = self::rawAssignment($assignmentId);
        if ($assignment === null) {
            throw new StorageException(I18n::ui('Assignment not found.'));
        }
        if (!empty($assignment['contentId'])) {
            throw new StorageException(I18n::ui('This assignment already has content.'));
        }
        if (self::getContent($contentId) === null) {
            throw new StorageException(I18n::ui('Paper not found.'));
        }
        $assignment['contentId'] = $contentId;
        self::writeJson(self::assignmentDir($assignmentId) . '/exam.json', $assignment);
        self::assignCodes($assignmentId);
    }

    /**
     * Updates an exam's own settings. Questions are NOT edited here: they
     * belong to the exam content.
     */
    public static function saveAssignment(string $assignmentId, string $title, bool $published, array $settings, string $lang, string $contentId, array $codes, ?string $type = null, ?int $dueAt = null): void
    {
        $assignment = self::rawAssignment($assignmentId);
        if ($assignment === null) {
            throw new StorageException(I18n::ui('Assignment not found.'));
        }
        $title = trim($title);
        if ($title === '') {
            throw new StorageException(I18n::ui('Assignment title cannot be empty.'));
        }
        if (!I18n::isAvailable($lang)) {
            throw new StorageException(I18n::ui('Unknown language.'));
        }
        $content = $contentId !== '' ? self::getContent($contentId) : null;
        if ($contentId !== '' && $content === null) {
            throw new StorageException(I18n::ui('Paper not found.'));
        }
        $keys = $content !== null ? self::variantKeys($content) : ['A'];
        $newCodes = [];
        foreach ($keys as $key) {
            $code = self::normalizeCode((string)($codes[$key] ?? ''));
            if ($code === '') {
                $code = self::generateCode(array_values($newCodes));
            }
            if (mb_strlen($code) < 4 || mb_strlen($code) > 40) {
                throw new StorageException(I18n::ui('The assignment code must be 4 to 40 characters.'));
            }
            if (in_array($code, $newCodes, true)) {
                throw new StorageException(I18n::ui('Each variant needs its own code.'));
            }
            $owner = self::findByCode($code);
            if ($owner !== null && $owner['id'] !== $assignmentId) {
                throw new StorageException(I18n::ui('That code is already used by another assignment.'));
            }
            $newCodes[$key] = $code;
        }
        $newContent = $contentId !== '' ? $contentId : null;
        if ($newContent !== ($assignment['contentId'] ?? null) && !empty($assignment['contentId']) && self::submissionCount($assignmentId) > 0) {
            throw new StorageException(I18n::ui('This assignment already has submissions, so its content cannot be changed. Create a new assignment instead.'));
        }
        if ($published && $newContent === null) {
            throw new StorageException(I18n::ui('Select a paper before publishing.'));
        }
        $newType = $type !== null && in_array($type, self::TYPES_OF_ASSIGNMENT, true) ? $type : self::typeOf($assignment);
        if ($newType !== self::typeOf($assignment) && self::submissionCount($assignmentId) > 0) {
            throw new StorageException(I18n::ui('This assignment already has submissions, so its type cannot be changed.'));
        }
        $newDue = $newType === 'homework' ? ($dueAt !== null && $dueAt > 0 ? $dueAt : ($type === null ? ($assignment['dueAt'] ?? null) : null)) : null;
        if ($published && $newType === 'homework' && $newDue === null) {
            throw new StorageException(I18n::ui('Set a due date before publishing homework.'));
        }
        $assignment['type'] = $newType;
        $assignment['dueAt'] = $newDue;
        $assignment['title'] = $title;
        $assignment['published'] = $published;
        $assignment['lang'] = $lang;
        unset($assignment['topic'], $assignment['material']);
        $assignment['contentId'] = $newContent;
        $assignment['codes'] = $newCodes;
        $assignment['code'] = $newCodes[$keys[0]];
        $assignment['settings'] = [
            'monitor' => !empty($settings['monitor']),
            'fullscreen' => !empty($settings['fullscreen']),
            'timeLimitMin' => max(0, min(1440, (int)($settings['timeLimitMin'] ?? 0))),
        ];
        self::writeJson(self::assignmentDir($assignmentId) . '/exam.json', $assignment);
    }

    public static function setPublished(string $assignmentId, bool $published): void
    {
        $assignment = self::rawAssignment($assignmentId);
        if ($assignment === null) {
            throw new StorageException(I18n::ui('Assignment not found.'));
        }
        if ($published && empty($assignment['contentId'])) {
            throw new StorageException(I18n::ui('Select a paper before publishing.'));
        }
        if ($published && self::typeOf($assignment) === 'homework' && empty($assignment['dueAt'])) {
            throw new StorageException(I18n::ui('Set a due date before publishing homework.'));
        }
        $assignment['published'] = $published;
        self::writeJson(self::assignmentDir($assignmentId) . '/exam.json', $assignment);
    }

    public static function deleteAssignment(string $assignmentId): void
    {
        $dir = self::assignmentDir($assignmentId);
        if ($dir !== null) {
            self::rrmdir($dir);
        }
    }

    // ---------- Roster (class members) ----------
    //
    // An exam is either free choice (students type any name; `roster` is null) or tied to
    // members of one class: `roster` = {class, students: [{id, name}]}. The student
    // list is encrypted in the SPR, but students must see names to pick from, so the teacher
    // (unlocked) snapshots the chosen names into exam.json when saving the exam. The `id` is the
    // opaque SPR student id; a submission remembers it and Spr::syncAssignments() later files it as a
    // record (the server cannot write to the encrypted data while no teacher is logged in).

    /** @return array{class: string, students: list<array{id: string, name: string}>}|null */
    public static function rosterOf(array $assignment): ?array
    {
        $r = $assignment['roster'] ?? null;
        if (!is_array($r) || empty($r['class']) || empty($r['students']) || !is_array($r['students'])) {
            return null;
        }
        $students = [];
        foreach ($r['students'] as $s) {
            if (is_array($s) && isset($s['id'], $s['name'])) {
                $students[] = ['id' => (string)$s['id'], 'name' => (string)$s['name']];
            }
        }
        if (!$students) {
            return null;
        }
        usort($students, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return ['class' => (string)$r['class'], 'students' => $students];
    }

    /** Sets (or, with null, clears) the exam's roster. */
    public static function setRoster(string $assignmentId, ?array $roster): void
    {
        $assignment = self::rawAssignment($assignmentId);
        if ($assignment === null) {
            throw new StorageException(I18n::ui('Assignment not found.'));
        }
        if ($roster === null) {
            unset($assignment['roster']);
        } else {
            $assignment['roster'] = ['class' => $roster['class'], 'students' => array_values($roster['students'])];
        }
        self::writeJson(self::assignmentDir($assignmentId) . '/exam.json', $assignment);
    }

    /** "Jan Novák" -> ["Jan", "Novák"]; one word -> [word, word] so both fields are filled. */
    public static function splitName(string $name): array
    {
        $parts = preg_split('/\s+/u', trim($name));
        if (count($parts) < 2) {
            return [mb_substr($parts[0], 0, 80), mb_substr($parts[0], 0, 80)];
        }
        $last = array_pop($parts);
        return [mb_substr(implode(' ', $parts), 0, 80), mb_substr($last, 0, 80)];
    }

    /** Exams whose roster belongs to this class. */
    public static function assignmentsForClass(string $classSlug): array
    {
        return array_values(array_filter(self::allAssignments(), fn($e) => (self::rosterOf($e)['class'] ?? null) === $classSlug));
    }

    // ---------- Migrations ----------

    /**
     * One-off, idempotent, non-destructive migrations (each guarded by a marker
     * file in the data dir):
     *  1. v2: exams that still carry their own questions get an ExamContent made
     *     from them (question ids kept) and a code of their own.
     *  2. global: exams used to live in data/exams/<class>/<exam>/ and belong to
     *     a lesson. They now live in data/exams/<exam>/ and belong to nothing but
     *     their content. Submissions, files and drafts move along untouched; the
     *     class language becomes the exam's own `lang`; topic/material are dropped.
     */
    public static function migrate(): void
    {
        $dataDir = Config::dataDir();
        $v2 = $dataDir . '/.exam_architecture_v2';
        $global = $dataDir . '/.exam_global_v3';
        if (is_file($v2) && is_file($global)) {
            return;
        }
        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0775, true);
        }
        $lock = fopen($dataDir . '/.exam_migrate.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return;
        }
        try {
            if (!is_file($global)) {
                self::flattenExams();
                file_put_contents($global, date('c'));
            }
            if (!is_file($v2)) {
                self::embedQuestionsIntoContents();
                file_put_contents($v2, date('c'));
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function embedQuestionsIntoContents(): void
    {
        $root = self::assignmentsRoot();
        foreach (is_dir($root) ? scandir($root) : [] as $assignmentId) {
            $assignment = self::validId($assignmentId) ? self::rawAssignment($assignmentId) : null;
            if ($assignment === null) {
                continue;
            }
            $changed = false;
            if (empty($assignment['contentId']) && is_array($assignment['questions'] ?? null)) {
                $assignment['contentId'] = self::createContent((string)($assignment['title'] ?? $assignmentId), $assignment['questions']);
                $changed = true;
            }
            if (empty($assignment['code'])) {
                $assignment['code'] = self::generateCode();
                $changed = true;
            }
            if ($changed) {
                // Content is already on disk before the exam points at it.
                self::writeJson(self::assignmentDir($assignmentId) . '/exam.json', $assignment);
            }
        }
    }

    /** data/exams/<class>/<exam>/ -> data/exams/<exam>/ (ids made unique when two classes used the same one). */
    private static function flattenExams(): void
    {
        $root = self::assignmentsRoot();
        if (!is_dir($root)) {
            return;
        }
        $stage = $root . '/.migrating';
        // A. Tag every nested exam with its class language, then park it in the staging folder.
        foreach (scandir($root) as $classSlug) {
            $classPath = $root . '/' . $classSlug;
            if ($classSlug[0] === '.' || !is_dir($classPath) || is_file($classPath . '/exam.json')) {
                continue; // staging folder, or already a flat exam
            }
            $lang = Storage::getClassLang($classSlug);
            foreach (scandir($classPath) as $assignmentId) {
                $examPath = $classPath . '/' . $assignmentId;
                if ($assignmentId[0] === '.' || !is_file($examPath . '/exam.json')) {
                    continue;
                }
                $assignment = self::readJson($examPath . '/exam.json') ?? [];
                $assignment['lang'] = $assignment['lang'] ?? $lang;
                unset($assignment['topic'], $assignment['material']);
                self::writeJson($examPath . '/exam.json', $assignment);
                if (!is_dir($stage)) {
                    mkdir($stage, 0775, true);
                }
                rename($examPath, $stage . '/' . $classSlug . '__' . $assignmentId);
            }
            @rmdir($classPath); // only if now empty
        }
        // B. Place each parked exam at the top level under a unique id.
        foreach (is_dir($stage) ? scandir($stage) : [] as $parked) {
            if ($parked === '.' || $parked === '..') {
                continue;
            }
            $assignment = self::readJson($stage . '/' . $parked . '/exam.json') ?? [];
            $base = (string)($assignment['id'] ?? substr($parked, (int)strpos($parked, '__') + 2));
            $id = $base;
            for ($n = 2; !self::validId($id) || in_array($id, self::RESERVED_IDS, true) || file_exists($root . '/' . $id); $n++) {
                $id = $base . '-' . $n;
            }
            if ($id !== ($assignment['id'] ?? null)) {
                $assignment['id'] = $id;
                self::writeJson($stage . '/' . $parked . '/exam.json', $assignment);
            }
            rename($stage . '/' . $parked, $root . '/' . $id);
        }
        @rmdir($stage);
    }

    /** Sanitises question definitions coming from the teacher's editor. */
    public static function normalizeQuestions(array $raw): array
    {
        $out = [];
        $seen = [];
        $uid = function (?string $id) use (&$seen): string {
            if ($id === null || !preg_match('/^[a-z0-9]{1,16}$/', $id) || isset($seen[$id])) {
                do {
                    $id = self::newId();
                } while (isset($seen[$id]));
            }
            $seen[$id] = true;
            return $id;
        };
        $str = fn($v, int $max = 5000): string => mb_substr(trim((string)$v), 0, $max);

        foreach ($raw as $q) {
            if (!is_array($q) || !in_array($q['type'] ?? '', self::TYPES, true)) {
                continue;
            }
            $type = $q['type'];
            $item = [
                'id' => $uid(isset($q['id']) ? (string)$q['id'] : null),
                'type' => $type,
                'text' => $str($q['text'] ?? ''),
                'points' => max(0.0, round((float)($q['points'] ?? 1), 2)),
            ];

            if (in_array($type, ['radio', 'checkbox', 'select'], true)) {
                $item['options'] = [];
                foreach ((array)($q['options'] ?? []) as $o) {
                    $text = $str($o['text'] ?? '', 500);
                    if ($text === '') {
                        continue;
                    }
                    $item['options'][] = [
                        'id' => $uid(isset($o['id']) ? (string)$o['id'] : null),
                        'text' => $text,
                        'correct' => !empty($o['correct']),
                    ];
                }
            } elseif ($type === 'short_text' || $type === 'number') {
                $accepted = [];
                foreach ((array)($q['accepted'] ?? []) as $a) {
                    $a = $str($a, 500);
                    if ($a === '') {
                        continue;
                    }
                    if ($type === 'number' && !is_numeric(str_replace(',', '.', $a))) {
                        continue;
                    }
                    $accepted[] = $a;
                }
                $item['accepted'] = array_values(array_unique($accepted));
                if ($type === 'number') {
                    $item['tolerance'] = max(0.0, (float)str_replace(',', '.', (string)($q['tolerance'] ?? 0)));
                }
            } elseif ($type === 'code') {
                // `text` is the assignment title (shown in the student's sidebar).
                $item['text'] = mb_substr($item['text'], 0, 200);
                $item['description'] = $str($q['description'] ?? '', 20000);
                $item['language'] = in_array($q['language'] ?? '', self::CODE_LANGUAGES, true) ? $q['language'] : 'python';
                $item['starter'] = mb_substr(str_replace("\r\n", "\n", (string)($q['starter'] ?? '')), 0, 50000);
                // Reserved: the guarded chatbot is not implemented yet; the flag is stored so
                // content written today keeps working once it is.
                $item['chat'] = !empty($q['chat']);
            } elseif ($type === 'essay') {
                // `text` is the prompt shown above the document.
                $item['text'] = $str($q['text'] ?? '', 5000);
            } elseif ($type === 'match') {
                $item['pairs'] = [];
                foreach ((array)($q['pairs'] ?? []) as $p) {
                    $l = $str($p['left'] ?? '', 500);
                    $r = $str($p['right'] ?? '', 500);
                    if ($l === '' || $r === '') {
                        continue;
                    }
                    $item['pairs'][] = [
                        'id' => $uid(isset($p['id']) ? (string)$p['id'] : null),
                        'left' => $l,
                        'right' => $r,
                    ];
                }
            }
            $out[] = $item;
        }
        return $out;
    }

    /** Exam as sent to students: no correct answers. */
    public static function publicAssignment(array $assignment): array
    {
        $questions = [];
        foreach ($assignment['questions'] as $q) {
            $p = ['id' => $q['id'], 'type' => $q['type'], 'text' => $q['text'], 'points' => $q['points']];
            if (isset($q['options'])) {
                $p['options'] = array_map(fn($o) => ['id' => $o['id'], 'text' => $o['text']], $q['options']);
            }
            if ($q['type'] === 'code') {
                $p['descriptionHtml'] = Markdown::toHtml((string)($q['description'] ?? ''));
                $p['language'] = $q['language'] ?? 'python';
                $p['starter'] = (string)($q['starter'] ?? '');
                $p['chat'] = !empty($q['chat']);
            }
            if (isset($q['pairs'])) {
                $p['lefts'] = array_map(fn($x) => ['id' => $x['id'], 'text' => $x['left']], $q['pairs']);
                $p['rights'] = array_map(fn($x) => ['id' => $x['id'], 'text' => $x['right']], $q['pairs']);
            }
            $questions[] = $p;
        }
        return [
            'id' => $assignment['id'],
            'title' => $assignment['title'],
            'kind' => $assignment['kind'] ?? 'written',
            'type' => self::typeOf($assignment),
            'dueAt' => self::typeOf($assignment) === 'homework' ? (int)($assignment['dueAt'] ?? 0) ?: null : null,
            'questions' => $questions,
            'settings' => self::settingsOf($assignment),
        ];
    }

    public static function maxScore(array $assignment): float
    {
        return array_sum(array_map(fn($q) => (float)$q['points'], $assignment['questions']));
    }

    // ---------- Submissions ----------

    public static function createSubmission(string $assignmentId, string $first, string $last, ?string $variant = null, ?array $student = null): string
    {
        $dir = self::assignmentDir($assignmentId);
        if ($student !== null) {
            // Class-member exams: the name comes from the roster snapshot, not from the student.
            [$first, $last] = self::splitName((string)$student['name']);
        }
        $first = mb_substr(trim($first), 0, 80);
        $last = mb_substr(trim($last), 0, 80);
        if ($dir === null || $first === '' || $last === '') {
            throw new StorageException(I18n::ui('Name and surname are required.'));
        }
        $sid = bin2hex(random_bytes(10));
        self::writeJson($dir . '/submissions/' . $sid . '.json', [
            'id' => $sid,
            'firstName' => $first,
            'lastName' => $last,
            // Opaque student id from the exam's roster (null = free choice). Spr::syncAssignments() turns it into a record.
            'studentId' => $student !== null ? (string)$student['id'] : null,
            'studentClass' => $student['class'] ?? null,
            'variant' => $variant,
            'status' => 'working',
            'startedAt' => time(),
            'submittedAt' => null,
            'answers' => new stdClass(),
            'scores' => new stdClass(),
            'comment' => '',
            // Reserved for the guarded chatbot: { questionId: [ {role, text, at}, ... ] }
            'chats' => new stdClass(),
            'events' => [],
        ]);
        return $sid;
    }

    /** Records which class student a submission belongs to; nulls clear it. Works for any exam. */
    public static function setSubmissionStudent(string $assignmentId, string $sid, ?string $class, ?string $studentId): void
    {
        $saved = self::mutateSubmission($assignmentId, $sid, function (array $sub) use ($class, $studentId): array {
            $sub['studentId'] = $studentId;
            $sub['studentClass'] = $class;
            return $sub;
        });
        if ($saved === null) {
            throw new StorageException(I18n::ui('Unknown submission.'));
        }
    }

    private static function validSid(string $sid): bool
    {
        return (bool)preg_match('/^[a-f0-9]{20}$/', $sid);
    }

    /**
     * Finds attempts across every assignment by submission id or by the student's name (case and
     * accent insensitive, every word of the query must appear in the name). Returns ids only
     * ([assignmentId, sid] pairs, at most 20) so callers that must stay anonymous (MCP) never see a name.
     *
     * @return list<array{0:string,1:string}>
     */
    public static function findSubmissionRefs(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        $fold = fn(string $x): string => I18n::fold($x);
        $isId = self::validSid(mb_strtolower($query));
        $words = array_values(array_filter(preg_split('/\s+/u', $fold($query)) ?: []));
        $out = [];
        foreach (self::allAssignments() as $assignment) {
            foreach (self::listSubmissions($assignment['id']) as $sub) {
                $hit = false;
                if ($isId) {
                    $hit = $sub['id'] === mb_strtolower($query);
                } else {
                    $name = $fold(trim((string)($sub['firstName'] ?? '') . ' ' . (string)($sub['lastName'] ?? '')));
                    $hit = $words !== [] && array_reduce($words, fn($ok, $w) => $ok && str_contains($name, $w), true);
                }
                if ($hit) {
                    $out[] = [(string)$assignment['id'], (string)$sub['id']];
                    if (count($out) >= 20) {
                        return $out;
                    }
                }
            }
        }
        return $out;
    }

    public static function getSubmission(string $assignmentId, string $sid): ?array
    {
        $dir = self::assignmentDir($assignmentId);
        if ($dir === null || !self::validSid($sid)) {
            return null;
        }
        return self::readJson($dir . '/submissions/' . $sid . '.json');
    }

    /**
     * Atomic read-modify-write of one submission. Takes an exclusive lock, re-reads
     * the file, calls $fn($sub) and saves what it returns (return null to leave the
     * file untouched). Everything that changes a submission that may be written
     * concurrently (beacons, heartbeats, submit, teacher marking) goes through here,
     * so no update can overwrite another. Exceptions thrown by $fn propagate
     * (the lock is released). Returns the saved submission, or null.
     */
    public static function mutateSubmission(string $assignmentId, string $sid, callable $fn): ?array
    {
        $dir = self::assignmentDir($assignmentId);
        if ($dir === null || !self::validSid($sid)) {
            return null;
        }
        $path = $dir . '/submissions/' . $sid . '.json';
        if (!is_file($path)) {
            return null;
        }
        $lock = fopen($path . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new StorageException(I18n::ui('Invalid submission.'));
        }
        try {
            $sub = self::readJson($path);
            if ($sub === null) {
                return null;
            }
            $new = $fn($sub);
            if (!is_array($new)) {
                return null;
            }
            self::writeJson($path, $new);
            return $new;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function serverEvent(string $type, array $detail, int $at): array
    {
        return ['type' => $type, 'at' => $at, 'detail' => json_encode($detail), 'server' => true];
    }

    public static function saveSubmission(string $assignmentId, array $sub): void
    {
        $dir = self::assignmentDir($assignmentId);
        if ($dir === null || !self::validSid((string)$sub['id'])) {
            throw new StorageException(I18n::ui('Invalid submission.'));
        }
        self::writeJson($dir . '/submissions/' . $sub['id'] . '.json', $sub);
    }

    public static function listSubmissions(string $assignmentId): array
    {
        $dir = self::assignmentDir($assignmentId);
        if ($dir === null || !is_dir($dir . '/submissions')) {
            return [];
        }
        $out = [];
        foreach (glob($dir . '/submissions/*.json') as $file) {
            $sub = self::readJson($file);
            if ($sub !== null) {
                $out[] = $sub;
            }
        }
        usort($out, fn($a, $b) => strcasecmp($a['lastName'] . $a['firstName'], $b['lastName'] . $b['firstName']));
        return $out;
    }

    public static function deleteSubmission(string $assignmentId, string $sid): void
    {
        $dir = self::assignmentDir($assignmentId);
        if ($dir === null || !self::validSid($sid)) {
            return;
        }
        @unlink($dir . '/submissions/' . $sid . '.json');
        @unlink($dir . '/submissions/' . $sid . '.json.lock');
        @unlink($dir . '/drafts/' . $sid . '.json');
        self::rrmdir($dir . '/files/' . $sid);
    }

    public static function totalScore(array $sub): float
    {
        return array_sum(array_map('floatval', array_filter((array)$sub['scores'], fn($v) => $v !== null)));
    }

    /**
     * Applies marks staged by Claude to a submitted (not yet marked) attempt and marks it,
     * exactly like loading the draft in the marking screen and pressing Mark. The draft only
     * overlays the existing (automatic) scores. Returns false, changing nothing, when the
     * attempt is not waiting to be marked or some question would stay unscored.
     *
     * @param array<string,mixed> $draftScores
     */
    public static function markFromDraft(string $assignmentId, string $sid, array $draftScores, string $draftComment, array $signature = [], array $draftQComments = []): bool
    {
        $assignment = self::getAssignmentForSubmission($assignmentId, $sid);
        if ($assignment === null) {
            return false;
        }
        $done = false;
        self::mutateSubmission($assignmentId, $sid, function (array $sub) use ($assignment, $draftScores, $draftComment, $draftQComments, $signature, &$done): ?array {
            if (($sub['status'] ?? '') !== 'submitted') {
                return null;
            }
            $scores = [];
            foreach ($assignment['questions'] as $q) {
                $id = $q['id'];
                $v = $draftScores[$id] ?? null;
                if (is_numeric($v)) {
                    $scores[$id] = round((float)$v, 2);
                } elseif (isset($sub['scores'][$id]) && is_numeric($sub['scores'][$id])) {
                    $scores[$id] = round((float)$sub['scores'][$id], 2);
                } else {
                    return null; // would leave a question unscored
                }
            }
            $sub['scores'] = $scores;
            if (trim($draftComment) !== '') {
                $sub['comment'] = mb_substr($draftComment, 0, 5000);
            }
            foreach ($assignment['questions'] as $q) {
                $c = $draftQComments[$q['id']] ?? null;
                if (is_string($c) && trim($c) !== '') {
                    $sub['qComments'][$q['id']] = mb_substr(trim($c), 0, 5000);
                }
            }
            $sub['status'] = 'marked';
            $sub['markedAt'] = time();
            $sub = $signature + $sub;
            $done = true;
            return $sub;
        });
        return $done;
    }

    /**
     * Per-question statistics over the submitted and marked attempts, per variant: average
     * score, how many left it blank or are still unscored, how often each option was chosen
     * and the most common wrong typed answers. For the teacher only (it shows correct answers).
     */
    public static function questionStats(string $assignmentId): array
    {
        $base = self::getAssignment($assignmentId);
        if ($base === null) {
            return [];
        }
        $keys = $base['variantKeys'];
        $byVariant = array_fill_keys($keys, []);
        foreach (self::listSubmissions($assignmentId) as $sub) {
            if (!in_array($sub['status'] ?? '', ['submitted', 'marked'], true)) {
                continue;
            }
            $byVariant[self::resolveVariant(['variants' => array_map(fn($k) => ['key' => $k], $keys)], $sub['variant'] ?? null)][] = $sub;
        }
        $out = [];
        foreach ($keys as $key) {
            $subs = $byVariant[$key];
            $questions = [];
            foreach ((self::getAssignment($assignmentId, $key)['questions'] ?? []) as $q) {
                $id = $q['id'];
                $pts = (float)$q['points'];
                $answered = 0;
                $scored = 0;
                $sum = 0.0;
                $full = 0;
                $choices = [];
                foreach ($q['options'] ?? [] as $o) {
                    $choices[$o['id']] = ['text' => $o['text'], 'correct' => !empty($o['correct']), 'count' => 0];
                }
                $wrong = [];
                foreach ($subs as $sub) {
                    $a = $sub['answers'][$id] ?? null;
                    $blank = $a === null || $a === '' || $a === [] || (is_string($a) && trim(strip_tags($a)) === '');
                    $score = $sub['scores'][$id] ?? null;
                    if (!$blank) {
                        $answered++;
                        foreach ((array)(is_array($a) ? $a : [$a]) as $pick) {
                            if (is_string($pick) && isset($choices[$pick])) {
                                $choices[$pick]['count']++;
                            }
                        }
                    }
                    if ($score !== null && is_numeric($score)) {
                        $scored++;
                        $sum += (float)$score;
                        if ($pts > 0 && (float)$score >= $pts) {
                            $full++;
                        }
                        if (!$blank && is_string($a) && in_array($q['type'], ['short_text', 'number'], true) && (float)$score < $pts) {
                            $n = self::norm($a);
                            $wrong[$n] = ['text' => mb_substr(trim($a), 0, 80), 'count' => ($wrong[$n]['count'] ?? 0) + 1];
                        }
                    }
                }
                usort($wrong, fn($x, $y) => $y['count'] <=> $x['count']);
                $questions[] = [
                    'id' => $id,
                    'type' => $q['type'],
                    'text' => mb_substr(trim(strip_tags((string)$q['text'])), 0, 140),
                    'points' => $pts,
                    'answered' => $answered,
                    'scored' => $scored,
                    'unscored' => count($subs) - $scored,
                    'full' => $full,
                    'avg' => $scored > 0 ? round($sum / $scored, 2) : null,
                    'choices' => array_values($choices),
                    'commonWrong' => array_slice($wrong, 0, 3),
                ];
            }
            $out[] = ['variant' => $key, 'count' => count($subs), 'questions' => $questions];
        }
        return $out;
    }

    /**
     * Finalises a submission. $payload is the decoded JSON body from the client
     * ({answers: {qid: value}, events: [...]}), $files is the $_FILES array
     * (keys "file_<qid>"). Throws StorageException when it cannot be accepted.
     */
    public static function submit(string $assignmentId, string $sid, array $payload, array $files): void
    {
        $assignment = self::getAssignmentForSubmission($assignmentId, $sid);
        if ($assignment === null) {
            throw new StorageException(I18n::ui('Unknown submission.'));
        }
        $settings = self::settingsOf($assignment);

        $saved = self::mutateSubmission($assignmentId, $sid, function (array $sub) use ($assignment, $settings, $assignmentId, $sid, $payload, $files): array {
            if ($sub['status'] !== 'working') {
                throw new StorageException(I18n::ui('This assignment was already submitted.'));
            }

            $raw = is_array($payload['answers'] ?? null) ? $payload['answers'] : [];
            $draft = self::readDraft($assignmentId, $sid);
            $answers = [];
            $scores = [];
            foreach ($assignment['questions'] as $q) {
                $qid = $q['id'];
                if ($q['type'] === 'code' && !is_string($raw[$qid] ?? null) && isset($draft['answers'][$qid]['code'])) {
                    $raw[$qid] = $draft['answers'][$qid]['code']; // the browser sent nothing: keep the autosaved code
                } elseif ($q['type'] !== 'code' && $q['type'] !== 'draw' && !array_key_exists($qid, $raw) && array_key_exists('value', (array)($draft['answers'][$qid] ?? []))) {
                    $raw[$qid] = $draft['answers'][$qid]['value']; // classwork/homework autosave: keep what was saved (force-submit sends nothing)
                }
                $answer = self::cleanAnswer($q, $raw[$qid] ?? null);
                if ($q['type'] === 'draw') {
                    $answer = self::storeFile($assignmentId, $sid, $q, $files['file_' . $qid] ?? null);
                    if ($answer === null && ($existing = self::submissionFile($assignmentId, $sid, $qid . '.png')) !== null) {
                        $answer = ['file' => $qid . '.png', 'name' => 'drawing.png']; // saved earlier by autosave
                    }
                }
                $answers[$qid] = $answer;
                $scores[$qid] = self::autoScore($q, $answer);
            }

            $now = time();
            $started = (int)$sub['startedAt'];
            $sub['answers'] = $answers;
            $sub['scores'] = $scores;
            $sub['autoScores'] = $scores;
            $sub['status'] = 'submitted';
            $sub['submittedAt'] = $now;
            $sub['durationSec'] = max(0, $now - $started);

            // Server-authoritative evidence (server clock, not the browser's).
            $server = array_values(array_filter((array)($sub['events'] ?? []), fn($e) => !empty($e['server']) || in_array($e['type'] ?? '', self::SERVER_TYPES, true)));

            // 1. Time limit (exams; includes extra time). The work is kept (a teacher decides), but flagged.
            unset($sub['late'], $sub['overtimeSec']);
            $deadline = self::deadlineAt($assignment, $sub);
            if ($deadline !== null) {
                $over = $now - $deadline;
                if ($over > self::TIME_GRACE_SEC) {
                    $sub['late'] = true;
                    $sub['overtimeSec'] = $over;
                    $server[] = self::serverEvent('late_submit', ['durationSec' => $over, 'limitMin' => (int)$settings['timeLimitMin']], $now);
                }
            }
            // 1b. Homework: handing in after the due date is allowed but flagged.
            if (self::typeOf($assignment) === 'homework' && (int)($assignment['dueAt'] ?? 0) > 0 && $now > (int)$assignment['dueAt']) {
                $over = $now - (int)$assignment['dueAt'];
                $sub['late'] = true;
                $sub['overtimeSec'] = $over;
                $server[] = self::serverEvent('late_submit', ['durationSec' => $over, 'due' => true], $now);
            }

            if (!empty($settings['monitor'])) {
                $beat = (array)($sub['beat'] ?? []);
                $last = (int)($beat['last'] ?? $started);
                // 2. Silence between the last heartbeat and now.
                if ($now - $last > self::HEARTBEAT_GAP_SEC) {
                    $server[] = self::serverEvent('heartbeat_lost', ['durationSec' => $now - $last, 'final' => true], $last);
                }
                // 3. The guard never reported in: script blocked/removed or tampered with.
                if (empty($beat['guard']) && $sub['durationSec'] >= self::HEARTBEAT_SEC * 2) {
                    $server[] = self::serverEvent('guard_missing', ['beats' => (int)($beat['count'] ?? 0)], $now);
                }
            }

            // Client events never get to use server-only types; server events are kept first
            // so a flood of client events cannot push them out of the cap.
            $client = array_values(array_filter(self::cleanEvents($payload['events'] ?? []), fn($e) => !in_array($e['type'], self::SERVER_TYPES, true)));
            $client = array_slice($client, 0, max(0, self::MAX_EVENTS - count($server)));
            $events = array_merge($server, $client);
            usort($events, fn($a, $b) => $a['at'] <=> $b['at']);
            $sub['events'] = array_slice($events, 0, self::MAX_EVENTS);
            return $sub;
        });
        if ($saved !== null) {
            self::closeDraft($assignmentId, $sid);
        }
        if ($saved === null) {
            throw new StorageException(I18n::ui('Unknown submission.'));
        }
    }

    /** Records an event reported by the browser as the page closes (server time). */
    public static function addBeaconEvent(string $assignmentId, string $sid, string $type, $detail): void
    {
        if (!in_array($type, self::BEACON_TYPES, true)) {
            return;
        }
        self::mutateSubmission($assignmentId, $sid, function (array $sub) use ($type, $detail): ?array {
            if ($sub['status'] !== 'working') {
                return null;
            }
            $events = (array)($sub['events'] ?? []);
            if (count($events) >= self::MAX_EVENTS - 100) { // headroom for later server events
                return null;
            }
            $events[] = ['type' => $type, 'at' => time(), 'detail' => mb_substr(json_encode($detail), 0, 500), 'server' => true];
            $sub['events'] = $events;
            return $sub;
        });
    }

    /**
     * Heartbeat from the open exam page. Records the server time of the ping and,
     * when the previous ping is too old, a `heartbeat_lost` event measured entirely
     * on the server's clock. $guard says whether the guard scripts are running.
     */
    public static function addHeartbeat(string $assignmentId, string $sid, bool $guard): void
    {
        $assignment = self::getAssignmentForSubmission($assignmentId, $sid);
        $isExam = $assignment !== null && self::typeOf($assignment) === 'exam';
        self::mutateSubmission($assignmentId, $sid, function (array $sub) use ($guard, $isExam): ?array {
            if ($sub['status'] !== 'working') {
                return null;
            }
            $now = time();
            $beat = (array)($sub['beat'] ?? ['last' => (int)$sub['startedAt'], 'count' => 0, 'guard' => false]);
            $last = (int)($beat['last'] ?? $sub['startedAt']);
            if ($now - $last < 3 && !empty($beat['count'])) {
                return null; // ignore floods; no write
            }
            $gap = $now - $last;
            $events = (array)($sub['events'] ?? []);
            if ($isExam && $gap > self::HEARTBEAT_GAP_SEC && !empty($beat['count']) && count($events) < self::MAX_EVENTS - 100) {
                $events[] = self::serverEvent('heartbeat_lost', ['durationSec' => $gap], $last);
                $sub['events'] = $events;
            }
            $sub['beat'] = [
                'last' => $now,
                'count' => (int)($beat['count'] ?? 0) + 1,
                'guard' => !empty($beat['guard']) || $guard,
            ];
            return $sub;
        });
    }

    /** @return array{count:int, awaySec:int} red-flag summary for a submission */
    public static function flagSummary(array $sub): array
    {
        $count = 0;
        $away = 0;
        foreach ((array)($sub['events'] ?? []) as $e) {
            if (!in_array($e['type'], self::FLAG_TYPES, true)) {
                continue;
            }
            $count++;
            if ($e['type'] === 'left_page') {
                $d = json_decode((string)$e['detail'], true);
                $away += (int)($d['durationSec'] ?? 0);
            }
        }
        return ['count' => $count, 'awaySec' => $away];
    }

    /** Human-readable line for the teacher: [label, isFlagged]. */
    public static function describeEvent(array $e): array
    {
        $d = json_decode((string)($e['detail'] ?? ''), true) ?: [];
        $dur = isset($d['durationSec']) ? sprintf('%d:%02d', intdiv((int)$d['durationSec'], 60), (int)$d['durationSec'] % 60) : null;
        $time = $dur ?? '?';
        switch ($e['type']) {
            case 'left_page':
                $how = ($d['reason'] ?? '') === 'hidden' ? I18n::ui('tab switched / window minimised') : I18n::ui('window lost focus');
                return [I18n::ui('Left the exam page ({how}) for {time}', ['how' => $how, 'time' => $time]), true];
            case 'fullscreen_exit':
                return [I18n::ui('Exited fullscreen for {time}', ['time' => $time]), true];
            case 'page_closed':
                return [I18n::ui('Closed or reloaded the page / browser'), true];
            case 'page_reopened':
                return [I18n::ui('Reopened the exam after being gone {time}', ['time' => $time]), true];
            case 'heartbeat_lost':
                return [I18n::ui('No contact with the exam page for {time} (measured by the server)', ['time' => $time]), true];
            case 'guard_missing':
                return [I18n::ui('Monitoring script never reported in (blocked or tampered with)'), true];
            case 'late_submit':
                if (!empty($d['due'])) {
                    return [I18n::ui('Submitted {time} after the due date', ['time' => $time]), true];
                }
                return [I18n::ui('Submitted {time} after the time limit', ['time' => $time]), true];
            case 'unlocked':
                return [I18n::ui('Unlocked by the teacher so it can be worked on again'), false];
            case 'paste_blocked':
                return [I18n::ui('Tried to paste text that was not copied from this site'), true];
            case 'fullscreen_unsupported':
                return [I18n::ui('Browser does not support fullscreen'), false];
        }
        return [$e['type'], false];
    }

    private static function cleanEvents($events): array
    {
        $out = [];
        foreach (is_array($events) ? array_slice($events, 0, 500) : [] as $e) {
            if (!is_array($e) || !isset($e['type'])) {
                continue;
            }
            $out[] = [
                'type' => mb_substr((string)$e['type'], 0, 40),
                'at' => (int)($e['at'] ?? 0),
                'detail' => mb_substr(json_encode($e['detail'] ?? null), 0, 500),
            ];
        }
        return $out;
    }

    /** Validates a raw client answer against the question; returns the normalised value. */
    private static function cleanAnswer(array $q, $value)
    {
        switch ($q['type']) {
            case 'radio':
            case 'select':
                $ids = array_column($q['options'], 'id');
                return is_string($value) && in_array($value, $ids, true) ? $value : null;
            case 'checkbox':
                $ids = array_column($q['options'], 'id');
                $value = is_array($value) ? $value : [];
                return array_values(array_intersect($ids, array_map('strval', $value)));
            case 'short_text':
                return mb_substr(trim((string)(is_scalar($value) ? $value : '')), 0, 1000);
            case 'number':
                return mb_substr(trim((string)(is_scalar($value) ? $value : '')), 0, 50);
            case 'long_text':
                return mb_substr((string)(is_scalar($value) ? $value : ''), 0, 20000);
            case 'essay':
                return self::cleanEssayHtml(is_string($value) ? $value : '');
            case 'code':
                return mb_substr(str_replace("\r\n", "\n", (string)(is_string($value) ? $value : '')), 0, self::MAX_CODE_CHARS);
            case 'match':
                $lefts = array_column($q['pairs'], 'id');
                $out = [];
                foreach (is_array($value) ? $value : [] as $l => $r) {
                    if (in_array((string)$l, $lefts, true) && in_array((string)$r, $lefts, true)) {
                        $out[(string)$l] = (string)$r;
                    }
                }
                return $out;
        }
        return null;
    }

    private static function storeFile(string $assignmentId, string $sid, array $q, $file): ?array
    {
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > self::MAX_FILE_BYTES) {
            throw new StorageException(I18n::ui('A file is too large or failed to upload.'));
        }
        // The only file answer left is a drawing: a PNG made by the in-page editor.
        $info = @getimagesize($file['tmp_name']);
        if ($info === false || $info[2] !== IMAGETYPE_PNG) {
            throw new StorageException(I18n::ui('Invalid drawing.'));
        }
        $ext = 'png';
        $originalName = 'drawing.png';
        $dir = self::assignmentDir($assignmentId) . '/files/' . $sid;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $stored = $q['id'] . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
            throw new StorageException(I18n::ui('Failed to store file.'));
        }
        return ['file' => $stored, 'name' => $originalName];
    }

    /** Absolute path + download name + whether it is safe to display inline. */
    public static function submissionFile(string $assignmentId, string $sid, string $filename): ?array
    {
        $dir = self::assignmentDir($assignmentId);
        if ($dir === null || !self::validSid($sid)) {
            return null;
        }
        $path = $dir . '/files/' . $sid . '/' . basename($filename);
        if (!is_file($path)) {
            return null;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return ['path' => $path, 'inline' => in_array($ext, self::INLINE_IMAGE_EXT, true), 'ext' => $ext];
    }

    // ---------- Code autosave (server drafts) ----------
    //
    // While a student writes code the browser sends changed assignments every few
    // seconds. Drafts live in their own file per student (drafts/<sid>.json), NOT
    // in the submission: that file is locked and rewritten by heartbeats, events
    // and the final submit, and with ~50 students typing at once every autosave
    // would queue behind them. A draft has exactly one writer (its student's
    // browser, one request in flight at a time), so a plain atomic
    // write-temp-and-rename is enough, with no locking and no contention.

    private static function draftPath(string $assignmentId, string $sid): ?string
    {
        $dir = self::assignmentDir($assignmentId);
        return ($dir === null || !self::validSid($sid)) ? null : $dir . '/drafts/' . $sid . '.json';
    }

    /** @return array{answers: array<string, array{code: string, at: int}>, final?: bool}|null */
    public static function readDraft(string $assignmentId, string $sid): ?array
    {
        $path = self::draftPath($assignmentId, $sid);
        $d = $path === null ? null : self::readJson($path);
        if ($d === null) {
            return null;
        }
        $d['answers'] = (array)($d['answers'] ?? []);
        return $d;
    }

    /**
     * Stores the given code answers ({questionId: code}) into the student's draft.
     * Returns the server time of the save, or null when it was refused: unknown
     * student, already submitted, or saving faster than DRAFT_MIN_INTERVAL_SEC.
     */
    public static function saveDraft(string $assignmentId, string $sid, array $codes): ?int
    {
        $path = self::draftPath($assignmentId, $sid);
        if ($path === null || !is_file(dirname($path, 2) . '/submissions/' . $sid . '.json')) {
            return null;
        }
        $assignment = self::getAssignmentForSubmission($assignmentId, $sid);
        if ($assignment === null || empty($assignment['published'])) {
            return null;
        }
        $draft = self::readDraft($assignmentId, $sid) ?? ['answers' => []];
        if (!empty($draft['final'])) {
            return null;
        }
        clearstatcache(true, $path);
        $now = time();
        if (is_file($path) && $now - (int)filemtime($path) < self::DRAFT_MIN_INTERVAL_SEC) {
            return null;
        }
        // Exams only autosave code (everything else is sent once, on submit). Classwork and homework
        // autosave every answer so the student can leave and come back later, on any device.
        $all = self::typeOf($assignment) !== 'exam';
        $known = [];
        foreach ($assignment['questions'] as $q) {
            if ($q['type'] === 'code' || $all) {
                $known[$q['id']] = $q;
            }
        }
        foreach ($codes as $qid => $value) {
            $qid = (string)$qid;
            if (!isset($known[$qid])) {
                continue;
            }
            $q = $known[$qid];
            if ($q['type'] === 'code') {
                if (is_string($value)) {
                    $draft['answers'][$qid] = ['code' => self::cleanAnswer($q, $value), 'at' => $now];
                }
            } elseif ($q['type'] === 'draw') {
                if (is_array($value)) {
                    $draft['answers'][$qid] = ['value' => self::saveDrawDraft($assignmentId, $sid, $q, $value), 'at' => $now];
                }
            } else {
                $draft['answers'][$qid] = ['value' => self::cleanAnswer($q, $value), 'at' => $now];
            }
        }
        self::writeJson($path, $draft);
        return $now;
    }

    /**
     * A drawing autosave: {png: data URL, fabric: editor JSON}. The picture is stored as the answer file
     * right away (a later submit keeps it), the editor JSON stays in the draft so the drawing can be reopened.
     * @return array{fabric: string, file: bool}
     */
    private static function saveDrawDraft(string $assignmentId, string $sid, array $q, array $value): array
    {
        $png = (string)($value['png'] ?? '');
        $fabric = is_string($value['fabric'] ?? null) ? $value['fabric'] : json_encode($value['fabric'] ?? null);
        if (strlen((string)$fabric) > 1024 * 1024) {
            $fabric = '';
        }
        if (preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $png, $m)) {
            $bin = base64_decode($m[1], true);
            if ($bin !== false && strlen($bin) <= self::MAX_FILE_BYTES && ($info = @getimagesizefromstring($bin)) !== false && $info[2] === IMAGETYPE_PNG) {
                $dir = self::assignmentDir($assignmentId) . '/files/' . $sid;
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
                file_put_contents($dir . '/' . $q['id'] . '.png', $bin);
            }
        }
        return ['fabric' => (string)$fabric, 'file' => self::submissionFile($assignmentId, $sid, $q['id'] . '.png') !== null];
    }

    /**
     * What a returning student gets back for classwork/homework: the saved answers by question id.
     * Drawings are marked `{file: true}` (the browser fetches the picture from the file route).
     * Never contains scores or correct answers.
     */
    public static function answersForStudent(array $assignment, array $sub): array
    {
        $out = [];
        $draft = ($sub['status'] ?? '') === 'working' ? (self::readDraft($assignment['id'], $sub['id']) ?? ['answers' => []]) : ['answers' => []];
        foreach ($assignment['questions'] as $q) {
            $qid = $q['id'];
            if (($sub['status'] ?? '') === 'working') {
                $d = (array)($draft['answers'][$qid] ?? []);
                if ($q['type'] === 'code' && isset($d['code'])) {
                    $out[$qid] = $d['code'];
                } elseif ($q['type'] === 'draw') {
                    if (!empty($d['value']['file'])) {
                        $out[$qid] = ['file' => true, 'fabric' => (string)($d['value']['fabric'] ?? '')];
                    }
                } elseif (array_key_exists('value', $d)) {
                    $out[$qid] = $d['value'];
                }
            } else {
                $a = ((array)($sub['answers'] ?? []))[$qid] ?? null;
                if ($q['type'] === 'draw') {
                    if (is_array($a) && !empty($a['file'])) {
                        $out[$qid] = ['file' => true, 'fabric' => ''];
                    }
                } elseif ($a !== null) {
                    $out[$qid] = $a;
                }
            }
        }
        return $out;
    }

    /** Finds the attempt a returning student already has (classwork/homework: always; exams: only one the teacher unlocked). */
    public static function findSubmissionFor(array $assignment, string $first, string $last, ?array $student): ?array
    {
        $norm = fn(string $x) => preg_replace('/\s+/u', ' ', mb_strtolower(trim($x)));
        $isExam = self::typeOf($assignment) === 'exam';
        $found = null;
        foreach (self::listSubmissions($assignment['id']) as $sub) {
            if ($isExam && (($sub['status'] ?? '') !== 'working' || empty($sub['unlockedAt']))) {
                continue;
            }
            $same = $student !== null
                ? ((string)($sub['studentId'] ?? '') === (string)$student['id'])
                : ($norm((string)$sub['firstName']) === $norm($first) && $norm((string)$sub['lastName']) === $norm($last));
            if ($same && ($found === null || (int)$sub['startedAt'] > (int)$found['startedAt'])) {
                $found = $sub;
            }
        }
        return $found;
    }

    /**
     * Lets the student work on a finished submission again (exams, classwork, homework). The answers
     * stay; it shows as "working" until they submit again. For timed exams `$minutes` is the time they
     * get from now on. Marks are recalculated when it is submitted again.
     */
    public static function unlockSubmission(string $assignmentId, string $sid, int $minutes = 10, bool $outdate = false): void
    {
        $assignment = self::getAssignmentForSubmission($assignmentId, $sid);
        if ($assignment === null) {
            throw new StorageException(I18n::ui('Unknown submission.'));
        }
        $now = time();
        $timed = (int)self::settingsOf($assignment)['timeLimitMin'] > 0;
        $minutes = max(1, min(self::MAX_EXTRA_MIN, $minutes));
        $saved = self::mutateSubmission($assignmentId, $sid, function (array $sub) use ($assignment, $now, $timed, $minutes, $outdate): ?array {
            if (($sub['status'] ?? '') === 'working') {
                return null;
            }
            if ($outdate) {
                // Additional work: the recorded marks stay, but are flagged as belonging to the earlier version of the answers.
                if (($sub['status'] ?? '') === 'marked' || array_filter((array)($sub['scores'] ?? []), fn($v) => $v !== null) !== []) {
                    $sub['outdated'] = true;
                    $sub['outdatedAt'] = $now;
                    $sub['previousScores'] = (array)($sub['scores'] ?? []);
                    $sub['previousComment'] = (string)($sub['comment'] ?? '');
                }
            }
            $sub['status'] = 'working';
            $sub['submittedAt'] = null;
            $sub['unlockedAt'] = $now;
            unset($sub['durationSec'], $sub['late'], $sub['overtimeSec'], $sub['markedAt'], $sub['markedBy'], $sub['markedByName']);
            if ($timed) {
                $sub['reopenUntil'] = $now + $minutes * 60;
            }
            $sub['beat'] = array_merge((array)($sub['beat'] ?? []), ['last' => $now]);
            $events = array_values(array_filter((array)($sub['events'] ?? []), fn($e) => ($e['type'] ?? '') !== 'late_submit'));
            $events[] = self::serverEvent('unlocked', [], $now);
            $sub['events'] = $events;
            return $sub;
        });
        if ($saved === null) {
            throw new StorageException(I18n::ui('This submission is already being worked on.'));
        }
        // Reopen the autosave draft with what was handed in.
        $path = self::draftPath($assignmentId, $sid);
        if ($path !== null) {
            $draft = ['answers' => []];
            foreach ($assignment['questions'] as $q) {
                $a = ((array)($saved['answers'] ?? []))[$q['id']] ?? null;
                if ($q['type'] === 'code') {
                    $draft['answers'][$q['id']] = ['code' => (string)$a, 'at' => $now];
                } elseif ($q['type'] === 'draw') {
                    if (is_array($a) && !empty($a['file'])) {
                        $draft['answers'][$q['id']] = ['value' => ['fabric' => '', 'file' => true], 'at' => $now];
                    }
                } elseif ($a !== null) {
                    $draft['answers'][$q['id']] = ['value' => $a, 'at' => $now];
                }
            }
            if ($draft['answers'] === []) {
                $draft['answers'] = new stdClass();
            }
            self::writeJson($path, $draft);
        }
    }

    /**
     * Takes the "marked" status off a submission (it goes back to the marking queue) and keeps the marks,
     * exactly like "Save and reopen" in the marking screen. Returns false when it was not marked.
     */
    public static function unmarkSubmission(string $assignmentId, string $sid): bool
    {
        $done = false;
        self::mutateSubmission($assignmentId, $sid, function (array $sub) use (&$done): ?array {
            if (($sub['status'] ?? '') !== 'marked') {
                return null;
            }
            $sub['status'] = 'submitted';
            unset($sub['markedBy'], $sub['markedByName'], $sub['markedAt']);
            $done = true;
            return $sub;
        });
        return $done;
    }

    /** Marks the draft closed after the final submit so a late autosave cannot revive it. */
    private static function closeDraft(string $assignmentId, string $sid): void
    {
        $path = self::draftPath($assignmentId, $sid);
        if ($path !== null) {
            self::writeJson($path, ['answers' => new stdClass(), 'final' => true]);
        }
    }

    // ---------- Essay documents ----------
    //
    // The student writes in a contenteditable page, so the answer is HTML sent by
    // a browser we do not control. It is rebuilt from an allow-list on the server
    // and only the rebuilt markup is ever stored or shown to the teacher.

    private const ESSAY_TAGS = ['p', 'div', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'sub', 'sup', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'blockquote', 'span', 'img'];
    private const ESSAY_DROP = ['script', 'style', 'iframe', 'object', 'embed', 'noscript', 'template', 'svg', 'math', 'form', 'select', 'textarea', 'button', 'head', 'title', 'link', 'meta'];
    public const ESSAY_FONTS = ['Arial', 'Verdana', 'Trebuchet MS', 'Georgia', 'Times New Roman', 'Courier New'];
    private const ESSAY_SIZES = ['xx-small', 'x-small', 'small', 'medium', 'large', 'x-large', 'xx-large', 'xxx-large'];

    /** Keeps only the formatting the essay toolbar can produce. Returns '' for an empty document. */
    public static function cleanEssayHtml(string $html): string
    {
        if (strlen($html) > self::MAX_ESSAY_BYTES * 2) {
            throw new StorageException(I18n::ui('The essay is too long.'));
        }
        if (trim($html) === '') {
            return '';
        }
        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $body = $doc->getElementsByTagName('body')->item(0);
        $out = $body ? self::essayChildren($body) : '';
        if (strlen($out) > self::MAX_ESSAY_BYTES) {
            throw new StorageException(I18n::ui('The essay is too long.'));
        }
        return self::essayText($out) === '' && strpos($out, '<img') === false ? '' : $out;
    }

    private static function essayChildren(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $out .= htmlspecialchars($child->data, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
                continue;
            }
            if (!($child instanceof DOMElement)) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::ESSAY_DROP, true)) {
                continue;
            }
            if (!in_array($tag, self::ESSAY_TAGS, true)) {
                $out .= self::essayChildren($child); // unknown wrapper (a, font, table...): keep its text
                continue;
            }
            if ($tag === 'br') {
                $out .= '<br>';
            } elseif ($tag === 'img') {
                $src = trim($child->getAttribute('src'));
                if (preg_match('#^data:image/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+$#', $src)) {
                    $out .= '<img src="' . $src . '" alt="">';
                }
            } else {
                $style = $tag === 'span' || $tag === 'div' || $tag === 'p' || preg_match('/^h[1-3]$/', $tag) || $tag === 'li' || $tag === 'blockquote'
                    ? self::essayStyle($child->getAttribute('style')) : '';
                $inner = self::essayChildren($child);
                if (($tag === 'span') && $style === '') {
                    $out .= $inner;
                } else {
                    $out .= '<' . $tag . ($style !== '' ? ' style="' . $style . '"' : '') . '>' . $inner . '</' . $tag . '>';
                }
            }
        }
        return $out;
    }

    /** Re-emits only the harmless declarations the toolbar produces. */
    private static function essayStyle(string $style): string
    {
        $keep = [];
        foreach (explode(';', $style) as $decl) {
            $pair = explode(':', $decl, 2);
            if (count($pair) !== 2) {
                continue;
            }
            $prop = strtolower(trim($pair[0]));
            $val = strtolower(trim(str_replace(['"', "'"], '', $pair[1])));
            if ($prop === 'font-family') {
                $first = trim(explode(',', $val)[0]);
                foreach (self::ESSAY_FONTS as $f) {
                    if (strtolower($f) === $first) {
                        $keep[$prop] = '\'' . $f . '\'';
                    }
                }
            } elseif ($prop === 'font-size') {
                if (in_array($val, self::ESSAY_SIZES, true) || preg_match('/^([89]|[1-6][0-9]|7[0-2])(\.\d+)?px$/', $val)) {
                    $keep[$prop] = $val;
                }
            } elseif ($prop === 'text-align' && in_array($val, ['left', 'center', 'right', 'justify'], true)) {
                $keep[$prop] = $val;
            } elseif ($prop === 'font-weight' && ($val === 'bold' || $val === 'bolder' || (ctype_digit($val) && (int)$val >= 600))) {
                $keep[$prop] = 'bold';
            } elseif ($prop === 'font-style' && $val === 'italic') {
                $keep[$prop] = 'italic';
            } elseif ($prop === 'text-decoration' || $prop === 'text-decoration-line') {
                $deco = array_intersect(preg_split('/\s+/', $val) ?: [], ['underline', 'line-through']);
                if ($deco) {
                    $keep['text-decoration'] = implode(' ', $deco);
                }
            }
        }
        $parts = [];
        foreach ($keep as $k => $v) {
            $parts[] = $k . ':' . $v;
        }
        return htmlspecialchars(implode(';', $parts), ENT_QUOTES, 'UTF-8');
    }

    /** Plain text of a (cleaned) essay, blocks separated by newlines. */
    public static function essayText(string $html): string
    {
        $text = preg_replace('#<br\s*/?>|</?(p|div|li|ul|ol|h[1-3]|blockquote)\b[^>]*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags((string)$text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim($text);
    }

    /** @return array{words:int, letters:int, images:int} what the student saw in the counter */
    public static function essayStats(string $html): array
    {
        $text = self::essayText($html);
        return [
            'words' => (int)preg_match_all('/[\p{L}\p{N}]+(?:[\'’\-][\p{L}\p{N}]+)*/u', $text),
            'letters' => (int)preg_match_all('/\p{L}/u', $text),
            'images' => substr_count($html, '<img'),
        ];
    }

    // ---------- Scoring ----------

    private static function norm(string $s): string
    {
        return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $s)));
    }

    private static function toFloat(string $s): ?float
    {
        $s = str_replace([',', ' '], ['.', ''], trim($s));
        return is_numeric($s) ? (float)$s : null;
    }

    /** Returns the automatic score, or null when the question needs manual marking. */
    public static function autoScore(array $q, $answer): ?float
    {
        $pts = (float)$q['points'];
        switch ($q['type']) {
            case 'radio':
            case 'select':
                $correct = array_column(array_filter($q['options'], fn($o) => $o['correct']), 'id');
                if (!$correct) {
                    return null;
                }
                return in_array($answer, $correct, true) ? $pts : 0.0;
            case 'checkbox':
                $correct = array_column(array_filter($q['options'], fn($o) => $o['correct']), 'id');
                if (!$correct) {
                    return null;
                }
                $given = (array)$answer;
                sort($correct);
                sort($given);
                return $given === $correct ? $pts : 0.0;
            case 'short_text':
                if (empty($q['accepted'])) {
                    return null;
                }
                $given = self::norm((string)$answer);
                foreach ($q['accepted'] as $a) {
                    if ($given === self::norm($a)) {
                        return $pts;
                    }
                }
                return 0.0;
            case 'number':
                if (empty($q['accepted'])) {
                    return null;
                }
                $given = self::toFloat((string)$answer);
                if ($given === null) {
                    return 0.0;
                }
                $tol = (float)($q['tolerance'] ?? 0) + 1e-9;
                foreach ($q['accepted'] as $a) {
                    $target = self::toFloat($a);
                    if ($target !== null && abs($given - $target) <= $tol) {
                        return $pts;
                    }
                }
                return 0.0;
            case 'match':
                if (empty($q['pairs'])) {
                    return null;
                }
                $right = 0;
                foreach ($q['pairs'] as $p) {
                    if (($answer[$p['id']] ?? null) === $p['id']) {
                        $right++;
                    }
                }
                return round($pts * $right / count($q['pairs']), 2);
        }
        return null; // long_text, essay, draw, code
    }

    // ---------- Helpers ----------

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? self::rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
