<?php
/**
 * Standalone unit/regression test suite for gyanamindia/ portal business rules.
 * Runs in plain PHP CLI (avoids Laravel's global redirect() helper collision).
 */

declare(strict_types=1);

$portalRoot = dirname(__DIR__, 2) . '/gyanamindia';
if (!defined('PROVISIONAL_CERT_LIB_ONLY')) {
    define('PROVISIONAL_CERT_LIB_ONLY', true);
}
require_once $portalRoot . '/includes/auth.php';
require_once $portalRoot . '/includes/functions.php';
require_once $portalRoot . '/includes/statement_of_marks_pdf.php';
require_once $portalRoot . '/atc/provisional_certificate.php';

// Load pure functions from exam_integration.php and exam_schedules.php without DB/auth side effects
if (!function_exists('examSubmissionIsDemo')) {
    $ei = (string) file_get_contents($portalRoot . '/includes/exam_integration.php');
    $start = strpos($ei, 'function examSubmissionIsDemo(');
    $end = strpos($ei, 'function buildExamPassIndex', $start ?: 0);
    if ($start !== false && $end !== false) {
        $slice = substr($ei, $start, $end - $start);
        $lastDoc = strrpos($slice, '/**');
        if ($lastDoc !== false && strpos($slice, 'function ', $lastDoc) === false) {
            $slice = substr($slice, 0, $lastDoc);
        }
        eval($slice);
    }
}
if (!function_exists('examScheduleStatusIsDone')) {
    $es = (string) file_get_contents($portalRoot . '/atc/exam_schedules.php');
    $start = strpos($es, 'function examScheduleStatusIsDone(');
    $end = strpos($es, 'function examScheduleResultLabel(', $start ?: 0);
    if ($start !== false && $end !== false) {
        eval(substr($es, $start, $end - $start));
    }
}

$passed = 0;
$failed = 0;
$assertions = 0;

function check(bool $cond, string $msg): void
{
    global $assertions;
    $assertions++;
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function same(mixed $expected, mixed $actual, string $msg = ''): void
{
    $label = $msg !== '' ? "$msg: " : '';
    check($expected === $actual, $label . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

$tests = [
    'courseExamGradeFromScore boundaries' => static function (): void {
        same('A++', courseExamGradeFromScore(100));
        same('A++', courseExamGradeFromScore(90));
        same('A+', courseExamGradeFromScore(89));
        same('A+', courseExamGradeFromScore(80));
        same('A', courseExamGradeFromScore(79));
        same('A', courseExamGradeFromScore(66));
        same('B', courseExamGradeFromScore(65));
        same('B', courseExamGradeFromScore(55));
        same('C', courseExamGradeFromScore(54));
        same('C', courseExamGradeFromScore(40));
        same('Fail', courseExamGradeFromScore(39));
        same('Fail', courseExamGradeFromScore(0));
    },
    'formatPersonNameTitleCase normalization' => static function (): void {
        same('Ayush Kumar', formatPersonNameTitleCase('  AYUSH   KUMAR '));
        same('', formatPersonNameTitleCase('   '));
        same("Jean-Luc O'Connor", formatPersonNameTitleCase("jean-luc o'connor"));
    },
    'provCertFormatDate removes comma' => static function (): void {
        same('23-Dec-2026', provCertFormatDate('2026-12-23'));
        check(!str_contains(provCertFormatDate('2026-12-23'), ','), 'Date must not contain comma');
    },
    'buildProvisionalCertificatePdf renders valid PDF with 1-month text' => static function (): void {
        $pdf = buildProvisionalCertificatePdf([
            'brand' => 'it',
            'full_name' => 'Ayush Kumar',
            'course_name' => 'Certificate In Python Programming (CCPP)',
            'conducted_at' => 'Matrix Computer Institute, Pune',
            'duration' => '2 months',
            'grade' => 'A+',
            'issue_date' => '2026-12-23',
            'reg_id' => 'GIIT202622',
            'verify_url' => 'https://portal.gyanamindia.com/verify_certificate.php?pt=' . str_repeat('a', 32),
        ]);
        $bytes = $pdf->Output('S');
        check(str_starts_with($bytes, '%PDF-'), 'Output must start with %PDF-');
        check(strlen($bytes) > 10000, 'PDF should be non-trivial size');
        check(!str_contains($bytes, '23-Dec,2026'), 'Comma date must not appear in PDF');
    },
    'outputStatementOfMarksPdf encodes UTF-8 and repairs mojibake' => static function (): void {
        $bytes = outputStatementOfMarksPdf([
            'student_id' => 'GIIT202622',
            'full_name' => 'Ayush Kumar',
            'atc_name' => 'Matrix Computer Institute',
            'course_name' => 'CCPP',
            'course_contents' => "Packages \xE2\x80\x93 Basics, File Handling \xC3\xA2\xE2\x82\xAC\xE2\x80\x9C Intro",
            'duration' => '2 Months',
            'month_year' => 'December-2026',
            'center_code' => '202600040',
            'score' => 87,
            'grade' => 'A+',
            'brand' => 'it',
            'return_string' => true,
        ]);
        check(is_string($bytes) && str_starts_with($bytes, '%PDF-'), 'Marksheet must render valid PDF');
        check(!str_contains($bytes, "\xC3\xA2\xE2\x82\xAC\xE2\x80\x9C"), 'Raw mojibake sequence must not appear');
    },
    'examSubmissionIsDemo & examSubmissionPassRecord exclude demo/fail' => static function (): void {
        check(function_exists('examSubmissionIsDemo'), 'examSubmissionIsDemo missing');
        $demoSub = [
            'exam_title' => 'Certificate In Python Programming (CCPP) DEMO',
            'result' => 'pass',
            'score' => 95,
            'correct_answers' => 19,
            'total_questions' => 20,
            'student' => ['identifier' => 'GIIT202622'],
            'submitted_at' => '2026-12-23 17:15:00',
        ];
        $mainPass = [
            'exam_title' => 'Certificate In Python Programming (CCPP) MAIN',
            'result' => 'pass',
            'score' => 88,
            'correct_answers' => 35,
            'total_questions' => 40,
            'student' => ['identifier' => 'GIIT202622'],
            'submitted_at' => '2026-12-23 19:27:00',
        ];
        $mainFail = $mainPass;
        $mainFail['result'] = 'fail';

        same(true, examSubmissionIsDemo($demoSub));
        same(false, examSubmissionIsDemo($mainPass));
        same(null, examSubmissionPassRecord($demoSub));
        same(null, examSubmissionPassRecord($mainFail));

        $rec = examSubmissionPassRecord($mainPass);
        check(is_array($rec), 'Main pass should return normalized record');
        same('GIIT202622', $rec['identifier']);
        same(88, $rec['score']);
        same(35, $rec['exam_40']);
        same('2026-12-23', $rec['exam_date']);
    },
    'examScheduleStatusIsDone excludes Absent and Scheduled' => static function (): void {
        check(function_exists('examScheduleStatusIsDone'), 'examScheduleStatusIsDone missing');
        same(true, examScheduleStatusIsDone('Passed'));
        same(true, examScheduleStatusIsDone('Failed'));
        same(true, examScheduleStatusIsDone('Appeared'));
        same(false, examScheduleStatusIsDone('Absent'));
        same(false, examScheduleStatusIsDone('Scheduled'));
        same(false, examScheduleStatusIsDone(''));
    },
    'examScheduleSlotFromTime derives Morning/Afternoon/Evening' => static function (): void {
        check(function_exists('examScheduleSlotFromTime'), 'examScheduleSlotFromTime missing');
        same('Morning', examScheduleSlotFromTime('00:00'));
        same('Morning', examScheduleSlotFromTime('09:30'));
        same('Morning', examScheduleSlotFromTime('11:59'));
        same('Afternoon', examScheduleSlotFromTime('12:00'));
        same('Afternoon', examScheduleSlotFromTime('16:59'));
        same('Evening', examScheduleSlotFromTime('17:00'));
        same('Evening', examScheduleSlotFromTime('19:00'));
    },
    'verify_certificate.php clamps legacy 3-month provisional record to 1 month' => static function (): void {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/gyanamindia/verify_certificate.php');
        check(str_contains($src, "strtotime('+1 month'"), 'verify_certificate.php must enforce +1 month');
        check(!str_contains($src, '3-month validity'), 'Old 3-month validity text must not remain');
        check(str_contains($src, 'Final certificate'), 'Final certificate wording must exist');
    },
    'print_certificates.php has no synthetic change-event submit loop' => static function (): void {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/gyanamindia/admin/print_certificates.php');
        check(!str_contains($src, "dispatchEvent(new Event('change'))"), 'Must not dispatch synthetic change event');
        check(!str_contains($src, 'onchange="this.form.submit()"'), 'Must not keep inline onchange submit');
    },
    'portalClientIp ignores spoofed proxy headers (SEC-007)' => static function (): void {
        $prev = [
            'HTTP_CF_CONNECTING_IP' => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? null,
            'HTTP_X_FORWARDED_FOR' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
            'REMOTE_ADDR' => $_SERVER['REMOTE_ADDR'] ?? null,
        ];
        try {
            $_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.9';
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.8';
            $_SERVER['REMOTE_ADDR'] = '203.0.113.42';
            same('203.0.113.42', portalClientIp());
        } finally {
            foreach ($prev as $k => $v) {
                if ($v === null) {
                    unset($_SERVER[$k]);
                } else {
                    $_SERVER[$k] = $v;
                }
            }
        }
    },
];

echo "Portal Business Rules (gyanamindia)\n";
foreach ($tests as $name => $fn) {
    try {
        $fn();
        $passed++;
        echo " [PASS] $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo " [FAIL] $name — " . $e->getMessage() . "\n";
    }
}
echo "\nSummary: $passed passed, $failed failed, $assertions assertions\n";
exit($failed > 0 ? 1 : 0);
