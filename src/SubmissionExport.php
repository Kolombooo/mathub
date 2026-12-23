<?php

use Dompdf\Dompdf;
use Dompdf\Options;
use ZipStream\ZipStream;

/**
 * Streams a ZIP of the selected submissions straight to the client; nothing is
 * written to disk. Written exams and essays become one PDF per student, code
 * exams become one folder per student with a source file per assignment.
 */
final class SubmissionExport
{
    public const EXT = ['python' => 'py', 'javascript' => 'js'];

    /**
     * Unsubmitted attempts are exportable too. Only code is autosaved while a student
     * writes, so that is the work they have; other answers stay empty until submit.
     */
    private static function withDraft(string $assignmentId, array $sub): array
    {
        if (($sub['status'] ?? '') === 'working') {
            $answers = (array)($sub['answers'] ?? []);
            foreach ((array)((Assignments::readDraft($assignmentId, $sub['id']) ?? [])['answers'] ?? []) as $qid => $d) {
                if (isset($d['code'])) {
                    $answers[$qid] = $d['code'];
                }
            }
            $sub['answers'] = $answers;
        }
        return $sub;
    }

    /** @param list<string> $sids */
    public static function stream(string $assignmentId, array $sids): void
    {
        $assignment = Assignments::getAssignment($assignmentId);
        $subs = [];
        foreach (array_unique($sids) as $sid) {
            $sub = Assignments::getSubmission($assignmentId, (string)$sid);
            if ($sub !== null) {
                $subs[] = self::withDraft($assignmentId, $sub);
            }
        }
        if (!$subs) {
            throw new StorageException(I18n::ui('Select at least one submission to export.'));
        }
        usort($subs, fn($a, $b) => strcasecmp($a['lastName'] . $a['firstName'], $b['lastName'] . $b['firstName']));

        $zipName = self::safe($assignment['title'], 80) . '.zip';
        // Compression is pointless for PDFs and keeps memory flat while streaming.
        $zip = new ZipStream(
            outputName: $zipName,
            sendHttpHeaders: true,
            enableZip64: false,
            flushOutput: true,
        );

        $used = [];
        foreach ($subs as $sub) {
            $subExam = Assignments::getAssignment($assignmentId, $sub['variant'] ?? null);
            $base = self::unique(self::safe($sub['lastName'] . ' ' . $sub['firstName'], 60), $used);
            if (($subExam['kind'] ?? 'written') === 'code') {
                foreach (self::codeFiles($subExam, $sub) as $name => $code) {
                    $zip->addFile($base . '/' . $name, $code);
                }
            } else {
                $zip->addFile($base . '.pdf', self::pdf($assignmentId, $subExam, $sub));
            }
        }
        $zip->finish();
    }

    /** @return array<string, string> file name => source */
    public static function codeFiles(array $assignment, array $sub): array
    {
        $files = [];
        $n = 0;
        foreach ($assignment['questions'] as $q) {
            if ($q['type'] !== 'code') {
                continue;
            }
            $n++;
            $code = (string)(($sub['answers'] ?? [])[$q['id']] ?? '');
            $ext = self::EXT[$q['language'] ?? 'python'] ?? 'txt';
            $name = sprintf('%02d', $n);
            $title = self::safe((string)$q['text'], 40);
            $files[$name . ($title !== 'export' ? '-' . $title : '') . '.' . $ext] = $code;
        }
        return $files;
    }

    public static function pdf(string $assignmentId, array $assignment, array $sub): string
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('chroot', dirname(__DIR__) . '/vendor/dompdf');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(self::html($assignmentId, $assignment, $sub), 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();
        return (string)$dompdf->output();
    }

    private static function html(string $assignmentId, array $assignment, array $sub): string
    {
        $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $t = fn(string $s) => $e(I18n::t($assignment['lang'], $s));
        $answers = (array)($sub['answers'] ?? []);
        $scores = (array)($sub['scores'] ?? []);
        $none = '<em class="none">' . $t('(no answer)') . '</em>';
        $opt = function (array $q, string $id): string {
            foreach ($q['options'] as $o) {
                if ($o['id'] === $id) {
                    return $o['text'];
                }
            }
            return '?';
        };

        $meta = [];
        if (count($assignment['variantKeys']) > 1) {
            $meta[] = $t('Variant') . ' ' . $e($assignment['variant']);
        }
        $meta[] = ($sub['status'] ?? '') === 'working'
            ? $t('Still working') . ' (' . $t('Started') . ' ' . date('j. n. Y H:i', (int)($sub['startedAt'] ?? 0)) . ')'
            : $t('Submitted') . ' ' . date('j. n. Y H:i', (int)($sub['submittedAt'] ?? 0));
        $max = Assignments::maxScore($assignment);
        if (($sub['status'] ?? '') === 'marked') {
            $meta[] = $t('Score') . ' ' . round(Assignments::totalScore($sub), 2) . ' / ' . round($max, 2);
        }

        $h = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>
            @page { margin: 22mm 18mm; }
            body { font-family: "DejaVu Sans", sans-serif; font-size: 10.5pt; color: #111; line-height: 1.45; }
            h1 { font-size: 16pt; margin: 0 0 2mm; } h2 { font-size: 11pt; margin: 0 0 1mm; }
            .meta { color: #555; font-size: 9pt; margin-bottom: 6mm; }
            .q { margin: 0 0 6mm; page-break-inside: auto; }
            .q-head { font-weight: bold; } .pts { color: #555; font-weight: normal; font-size: 9pt; }
            .answer { margin: 1.5mm 0 0 5mm; padding-left: 3mm; border-left: 0.6mm solid #bbb; }
            .none { color: #777; } .correct { color: #555; font-size: 9pt; margin: 1mm 0 0 5mm; }
            .comment { margin-top: 8mm; padding: 3mm; background: #f2f2f2; }
            pre { font-family: "DejaVu Sans Mono", monospace; font-size: 9pt; white-space: pre-wrap; }
            img { max-width: 100%; }
            ul { margin: 0; padding-left: 5mm; }
        </style></head><body>';
        $h .= '<h1>' . $e($sub['lastName'] . ' ' . $sub['firstName']) . '</h1>';
        $h .= '<div class="meta">' . $e($assignment['title']) . ' &middot; ' . implode(' &middot; ', $meta) . '</div>';

        foreach ($assignment['questions'] as $i => $q) {
            $a = $answers[$q['id']] ?? null;
            $h .= '<div class="q"><div class="q-head">' . ($i + 1) . '. ' . nl2br($e($q['text']));
            $score = $scores[$q['id']] ?? null;
            $h .= ' <span class="pts">(' . ($score !== null ? round((float)$score, 2) . ' / ' : '') . round((float)$q['points'], 2) . ' ' . $t('exam.points') . ')</span></div>';
            $h .= '<div class="answer">';
            switch ($q['type']) {
                case 'radio':
                case 'select':
                    $h .= $a === null ? $none : $e($opt($q, (string)$a));
                    break;
                case 'checkbox':
                    $h .= empty($a) ? $none : $e(implode(', ', array_map(fn($id) => $opt($q, (string)$id), (array)$a)));
                    break;
                case 'match':
                    $h .= '<ul>';
                    foreach ($q['pairs'] as $p) {
                        $given = (array)$a;
                        $right = '';
                        foreach ($q['pairs'] as $p2) {
                            if ($p2['id'] === ($given[$p['id']] ?? null)) {
                                $right = $p2['right'];
                            }
                        }
                        $h .= '<li>' . $e($p['left']) . ' &rarr; ' . ($right !== '' ? $e($right) : $none) . '</li>';
                    }
                    $h .= '</ul>';
                    break;
                case 'draw':
                    $file = empty($a['file']) ? null : Assignments::submissionFile($assignmentId, $sub['id'], (string)$a['file']);
                    $h .= $file ? '<img src="data:image/' . $e($file['ext']) . ';base64,' . base64_encode((string)file_get_contents($file['path'])) . '">' : $none;
                    break;
                case 'essay':
                    // Rebuilt from an allow-list on submit (Assignments::cleanEssayHtml), safe to embed.
                    $h .= Assignments::essayText((string)$a) === '' && strpos((string)$a, '<img') === false ? $none : (string)$a;
                    break;
                case 'code':
                    $h .= trim((string)$a) === '' ? $none : '<pre>' . $e($a) . '</pre>';
                    break;
                default:
                    $h .= trim((string)$a) === '' ? $none : nl2br($e($a));
            }
            $h .= '</div>';
            if (in_array($q['type'], ['radio', 'checkbox', 'select'], true)) {
                $c = array_column(array_filter($q['options'], fn($o) => $o['correct']), 'text');
                if ($c) {
                    $h .= '<div class="correct">' . $t('Correct:') . ' ' . $e(implode(' / ', $c)) . '</div>';
                }
            } elseif (in_array($q['type'], ['short_text', 'number'], true) && !empty($q['accepted'])) {
                $h .= '<div class="correct">' . $t('Correct:') . ' ' . $e(implode(' / ', $q['accepted'])) . '</div>';
            }
            $h .= '</div>';
        }
        if (trim((string)($sub['comment'] ?? '')) !== '') {
            $h .= '<div class="comment"><strong>' . $t('Comment (teachers only)') . '</strong><br>' . nl2br($e($sub['comment'])) . '</div>';
        }
        return $h . '</body></html>';
    }

    /** File-system-safe name; keeps letters (incl. diacritics), digits, space, dash, underscore. */
    private static function safe(string $s, int $max): string
    {
        $s = preg_replace('/[^\p{L}\p{N} _-]+/u', '', $s) ?? '';
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        $s = mb_substr($s, 0, $max);
        return $s === '' ? 'export' : $s;
    }

    private static function unique(string $name, array &$used): string
    {
        $key = mb_strtolower($name);
        $n = $used[$key] = ($used[$key] ?? 0) + 1;
        return $n === 1 ? $name : $name . ' (' . $n . ')';
    }
}
