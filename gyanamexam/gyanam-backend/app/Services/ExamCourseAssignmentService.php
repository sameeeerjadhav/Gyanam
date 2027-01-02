<?php

namespace App\Services;

use App\Models\ExamConfig;
use App\Models\Student;

/**
 * Auto-attach course exams to students whose registered course matches the exam subject.
 * Demo: attemptable immediately (unlimited). Main: visible but locked until ATC unlocks
 * (schedule / hall ticket → assignments API sets assigned_by_user_id).
 */
class ExamCourseAssignmentService
{
    public const DEMO_MAX_ATTEMPTS = 255;

    public static function normalizeCourse(?string $value): string
    {
        $v = html_entity_decode(trim((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($v === '') {
            return '';
        }
        $v = str_replace(["\xE2\x80\x93", "\xE2\x80\x94", "\xC2\xA0", "\r", "\n", "\t"], ['-', '-', ' ', ' ', ' ', ' '], $v);
        $v = preg_replace('/\s+/u', ' ', $v) ?? $v;

        return mb_strtolower(trim($v), 'UTF-8');
    }

    /**
     * Extract normalized course codes and bare title tokens so reordered names
     * like "CCCP (Certificate Course in C Programming)" match
     * "Certificate Course in C Programming (CCCP)".
     *
     * @return list<string>
     */
    private static function courseTokens(string $normalized): array
    {
        $tokens = [];
        if (preg_match_all('/\(([^)]+)\)/u', $normalized, $matches)) {
            foreach ($matches[1] as $inner) {
                $inner = trim((string) $inner);
                if ($inner !== '' && mb_strlen($inner, 'UTF-8') >= 2) {
                    $tokens[] = $inner;
                }
            }
        }
        if (preg_match('/^([a-z0-9+\-]{2,16})\s*\(/u', $normalized, $lead)) {
            $tokens[] = $lead[1];
        }
        $bare = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/\([^)]*\)/u', ' ', $normalized)));
        if ($bare !== '' && mb_strlen($bare, 'UTF-8') >= 4) {
            $tokens[] = $bare;
        }
        return array_values(array_unique($tokens));
    }

    public const COURSE_DELIMITER = ' || ';

    /**
     * Split a stored student course string into individual courses (supports multi-course students).
     *
     * @return list<string>
     */
    public static function splitCourses(?string $value): array
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return [];
        }
        $parts = array_map('trim', explode('||', $raw));
        return array_values(array_filter($parts, static fn($p) => $p !== ''));
    }

    /**
     * Merge an incoming course into an existing student course string without duplicates
     * or losing earlier courses (keeps within VARCHAR(255) column limit).
     */
    public static function mergeCourses(?string $existing, ?string $incoming, int $maxLen = 255): string
    {
        $in = trim((string) $incoming);
        $list = self::splitCourses($existing);
        if ($in === '') {
            return implode(self::COURSE_DELIMITER, $list);
        }
        foreach ($list as $item) {
            if (self::singleCoursesMatch($item, $in)) {
                return implode(self::COURSE_DELIMITER, $list);
            }
        }
        $list[] = $in;
        $joined = implode(self::COURSE_DELIMITER, $list);
        if (mb_strlen($joined, 'UTF-8') <= $maxLen) {
            return $joined;
        }
        // Keep the existing courses untouched if adding would truncate; ATC-assigned pivot rows
        // still work via assigned_by_user_id in StudentExamController.
        return implode(self::COURSE_DELIMITER, array_slice($list, 0, -1)) ?: mb_substr($in, 0, $maxLen, 'UTF-8');
    }

    public static function coursesMatch(?string $a, ?string $b): bool
    {
        $listA = self::splitCourses($a);
        $listB = self::splitCourses($b);
        if ($listA === [] || $listB === []) {
            return false;
        }
        foreach ($listA as $ca) {
            foreach ($listB as $cb) {
                if (self::singleCoursesMatch($ca, $cb)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function singleCoursesMatch(?string $a, ?string $b): bool
    {
        $na = self::normalizeCourse($a);
        $nb = self::normalizeCourse($b);

        if ($na === '' || $nb === '') {
            return false;
        }
        if ($na === $nb) {
            return true;
        }

        // Guard typing speed & level numbers so 30 WPM != 40 WPM and Level-1 != Level-2
        foreach (['/\b(\d+)\s*wpm\b/u', '/\b(\d+)\s*kph\b/u', '/\blevel[\s\-]*(\d+)\b/u'] as $pat) {
            $ma = preg_match($pat, $na, $ra) ? $ra[1] : null;
            $mb = preg_match($pat, $nb, $rb) ? $rb[1] : null;
            if ($ma !== null && $mb !== null && $ma !== $mb) {
                return false;
            }
        }

        // Handle minor missing/extra space typos like "EntryTyping" vs "Entry Typing"
        $sa = preg_replace('/[\s\-]+/u', '', $na) ?? $na;
        $sb = preg_replace('/[\s\-]+/u', '', $nb) ?? $nb;
        if ($sa !== '' && $sa === $sb) {
            return true;
        }

        $ta = self::courseTokens($na);
        $tb = self::courseTokens($nb);

        if ($ta !== [] && $tb !== [] && count(array_intersect($ta, $tb)) > 0) {
            return true;
        }
        $taCompact = array_map(static fn($t) => preg_replace('/[\s\-]+/u', '', $t) ?? $t, $ta);
        $tbCompact = array_map(static fn($t) => preg_replace('/[\s\-]+/u', '', $t) ?? $t, $tb);
        return $taCompact !== [] && $tbCompact !== [] && count(array_intersect($taCompact, $tbCompact)) > 0;
    }

    public static function isDemoExam(ExamConfig $exam): bool
    {
        return in_array(strtolower((string) $exam->exam_type), ['demo', 'practice'], true);
    }

    /**
     * Attach an exam to every student on the matching course (does not re-lock unlocked mains).
     */
    public function assignExamToCourseStudents(ExamConfig $exam): int
    {
        if (!(bool) $exam->active || (bool) $exam->is_global_practice) {
            return 0;
        }

        $subject = trim((string) $exam->subject);
        if ($subject === '') {
            return 0;
        }

        $isDemo = self::isDemoExam($exam);
        $maxAttempts = $isDemo ? self::DEMO_MAX_ATTEMPTS : 1;
        $attached = 0;

        Student::query()
            ->whereNotNull('course')
            ->where('course', '!=', '')
            ->orderBy('id')
            ->chunkById(200, function ($students) use ($exam, $subject, $isDemo, $maxAttempts, &$attached) {
                foreach ($students as $student) {
                    if (!self::coursesMatch($student->course, $subject)) {
                        continue;
                    }
                    if ($this->attachExamToStudent($student, $exam, $isDemo, $maxAttempts)) {
                        $attached++;
                    }
                }
            });

        return $attached;
    }

    /**
     * Attach all active course-matching exams to one student (e.g. after sync/create).
     */
    public function assignCourseExamsToStudent(Student $student): int
    {
        $course = trim((string) ($student->course ?? ''));
        if ($course === '') {
            return 0;
        }

        $attached = 0;
        ExamConfig::query()
            ->where('active', true)
            ->where('is_global_practice', false)
            ->whereNotNull('subject')
            ->where('subject', '!=', '')
            ->orderBy('id')
            ->chunkById(100, function ($exams) use ($student, $course, &$attached) {
                foreach ($exams as $exam) {
                    if (!self::coursesMatch($course, $exam->subject)) {
                        continue;
                    }
                    $isDemo = self::isDemoExam($exam);
                    $maxAttempts = $isDemo ? self::DEMO_MAX_ATTEMPTS : 1;
                    if ($this->attachExamToStudent($student, $exam, $isDemo, $maxAttempts)) {
                        $attached++;
                    }
                }
            });

        return $attached;
    }

    /**
     * Automatically ensure matching course DEMO/practice exam(s) are visible & unlimited
     * whenever a MAIN exam is assigned/scheduled for a student.
     */
    public function attachMatchingDemoExams(Student $student, ExamConfig $mainExam, ?int $assignedByUserId = null): int
    {
        if (self::isDemoExam($mainExam)) {
            return 0;
        }
        $subject = trim((string) ($mainExam->subject ?? ''));
        if ($subject === '') {
            return 0;
        }

        $attached = 0;
        ExamConfig::query()
            ->where('active', true)
            ->where('is_global_practice', false)
            ->whereNotNull('subject')
            ->where('subject', '!=', '')
            ->orderBy('id')
            ->chunkById(100, function ($exams) use ($student, $subject, $assignedByUserId, &$attached) {
                foreach ($exams as $exam) {
                    if (!self::isDemoExam($exam) || !self::coursesMatch($subject, $exam->subject)) {
                        continue;
                    }
                    $existing = $student->exams()
                        ->where('exam_configs.id', $exam->id)
                        ->withPivot(['max_attempts', 'assigned_by_user_id'])
                        ->first();
                    if ($existing) {
                        $updates = [];
                        if ((int) ($existing->pivot->max_attempts ?? 0) < self::DEMO_MAX_ATTEMPTS) {
                            $updates['max_attempts'] = self::DEMO_MAX_ATTEMPTS;
                        }
                        if ($assignedByUserId && empty($existing->pivot->assigned_by_user_id)) {
                            $updates['assigned_by_user_id'] = $assignedByUserId;
                            $updates['assigned_at'] = now();
                        }
                        if ($updates !== []) {
                            $student->exams()->updateExistingPivot($exam->id, $updates);
                            $attached++;
                        }
                        continue;
                    }
                    $student->exams()->attach($exam->id, [
                        'max_attempts'        => self::DEMO_MAX_ATTEMPTS,
                        'assigned_by_user_id' => $assignedByUserId,
                        'assigned_at'         => now(),
                    ]);
                    $attached++;
                }
            });

        return $attached;
    }

    /**
     * @return bool true when a new pivot row was created (or demo max bumped)
     */
    private function attachExamToStudent(Student $student, ExamConfig $exam, bool $isDemo, int $maxAttempts): bool
    {
        $existing = $student->exams()
            ->where('exam_configs.id', $exam->id)
            ->withPivot(['max_attempts', 'assigned_by_user_id'])
            ->first();

        if ($existing) {
            // Never overwrite ATC unlock (assigned_by_user_id set)
            if ($existing->pivot->assigned_by_user_id) {
                if ($isDemo && (int) $existing->pivot->max_attempts < self::DEMO_MAX_ATTEMPTS) {
                    $student->exams()->updateExistingPivot($exam->id, [
                        'max_attempts' => self::DEMO_MAX_ATTEMPTS,
                    ]);
                    return true;
                }
                return false;
            }
            if ($isDemo && (int) $existing->pivot->max_attempts < self::DEMO_MAX_ATTEMPTS) {
                $student->exams()->updateExistingPivot($exam->id, [
                    'max_attempts' => self::DEMO_MAX_ATTEMPTS,
                ]);
                return true;
            }
            return false;
        }

        $student->exams()->attach($exam->id, [
            'max_attempts'        => $maxAttempts,
            'assigned_by_user_id' => null,
            'assigned_at'         => now(),
        ]);

        return true;
    }
}
