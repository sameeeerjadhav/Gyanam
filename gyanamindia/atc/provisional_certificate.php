<?php
/**
 * Gyanam Portal — Provisional Course Completion Certificate Generator (PDF)
 *
 * Portrait A4 layout matching the provisional certificate demo:
 *   - Clean black border frame
 *   - Brand header logo by course type:
 *       IT / Typing        -> GIIT header (assets/templates/giit_marksheet_header.png)
 *       Abacus / Vedic     -> Gyanam Abacus & Vedic Maths header
 *                             (assets/templates/gyanam_abacus_vedic_marksheet_header.png)
 *   - Available to ATCs ONLY when:
 *       1. Student belongs to that ATC
 *       2. HO share is paid
 *       3. Main exam is passed (demo/practice exams never count)
 *       4. Today is within 30 days of the exam pass date (IST)
 *   - Prints explicit 1-month validity notice anchored to the issue/pass date.
 *
 * Query params:
 *   id=123       admission id (preferred)
 *   reg_id=...   registration_id / roll_no fallback
 *   download=1   force file download (default opens inline for view/print)
 */

if (!defined('PROVISIONAL_CERT_LIB_ONLY')) {
    require_once __DIR__ . '/../config/db.php';
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../includes/functions.php';
    if (file_exists(__DIR__ . '/../includes/exam_integration.php')) {
        require_once __DIR__ . '/../includes/exam_integration.php';
    }
}

require_once __DIR__ . '/../assets/fpdi/fpdf/fpdf.php';

/** Encode UTF-8 text safely for core FPDF fonts (Windows-1252). */
function provCertEncode(string $text): string
{
    $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);
    return $converted !== false ? $converted : preg_replace('/[^\x20-\x7E]/', '', $text);
}

/** Format a YYYY-MM-DD date as e.g. 23-Dec-2026. */
function provCertFormatDate(string $ymd): string
{
    $ts = strtotime($ymd);
    if ($ts === false) {
        $ts = time();
    }
    return date('d-M-Y', $ts);
}

/** Render the Provisional Certificate PDF and return the FPDF instance. */
function buildProvisionalCertificatePdf(array $data): FPDF
{
    $brand = (($data['brand'] ?? 'it') === 'abacus') ? 'abacus' : 'it';
    $fullName = trim((string)($data['full_name'] ?? 'Student Name'));
    $courseName = trim((string)($data['course_name'] ?? 'Course'));
    $conductedAt = trim((string)($data['conducted_at'] ?? ''));
    $duration = trim((string)($data['duration'] ?? ''));
    if ($duration === '') {
        $duration = '3 months';
    }
    $grade = trim((string)($data['grade'] ?? ''));
    $issueYmd = trim((string)($data['issue_date'] ?? date('Y-m-d')));
    $issueTs = strtotime($issueYmd . ' 00:00:00');
    if ($issueTs === false) {
        $issueTs = time();
    }
    $validTillTs = strtotime('+1 month', $issueTs);
    $issueLabel = date('d-M-Y', $issueTs);
    $validTillLabel = date('d-M-Y', $validTillTs);

    $pdf = new FPDF('P', 'mm', 'A4');
    $pdf->SetAutoPageBreak(false);
    $pdf->SetMargins(0, 0, 0);
    $pdf->SetTitle('Provisional Certificate - ' . $fullName);
    $pdf->AddPage();

    $W = 210.0;
    $frameX = 16.0;
    $frameY = 18.0;
    $frameW = 178.0;
    $frameH = 256.0;
    $innerMaxW = 152.0;

    // Outer solid black border matching demo
    $pdf->SetDrawColor(15, 15, 15);
    $pdf->SetLineWidth(0.75);
    $pdf->Rect($frameX, $frameY, $frameW, $frameH);

    // Subtle inner brand accent line? Keep minimalist clean white like demo
    $headerPath = $brand === 'abacus'
        ? __DIR__ . '/../assets/templates/gyanam_abacus_vedic_marksheet_header.png'
        : __DIR__ . '/../assets/templates/giit_marksheet_header.png';

    if (is_file($headerPath)) {
        $imgInfo = @getimagesize($headerPath);
        if ($imgInfo && $imgInfo[0] > 0 && $imgInfo[1] > 0) {
            $imgW = 154.0;
            $imgH = $imgW * ($imgInfo[1] / $imgInfo[0]);
            if ($imgH > 66.0) {
                $imgH = 66.0;
                $imgW = $imgH * ($imgInfo[0] / $imgInfo[1]);
            }
            $imgX = ($W - $imgW) / 2.0;
            $imgY = 28.0 + (66.0 - $imgH) / 2.0;
            $pdf->Image($headerPath, $imgX, $imgY, $imgW, $imgH);
        }
    }

    // Helper: write centered single line
    $putCenter = static function (string $text, float $y, float $size, string $style = '', string $font = 'Times', array $rgb = [15, 15, 15]) use ($pdf, $W): float {
        $pdf->SetTextColor($rgb[0], $rgb[1], $rgb[2]);
        $pdf->SetFont($font, $style, $size);
        $enc = provCertEncode($text);
        $pdf->SetXY(0, $y);
        $pdf->Cell($W, 6, $enc, 0, 0, 'C');
        return $pdf->GetStringWidth($enc);
    };

    // Heading: Provisional Certificate (bold + crisp underline)
    $headingY = 104.0;
    $headingW = $putCenter('Provisional Certificate', $headingY, 16, 'B');
    $pdf->SetDrawColor(15, 15, 15);
    $pdf->SetLineWidth(0.45);
    $lineX1 = ($W - $headingW) / 2.0;
    $pdf->Line($lineX1, $headingY + 5.6, $lineX1 + $headingW, $headingY + 5.6);

    // Body copy matching demo spacing and typography
    $y = 118.0;
    $putCenter('This is to certify that', $y, 13.5);
    $y += 10.5;

    // Student name (bold, wrapped if very long)
    $pdf->SetFont('Times', 'B', 15);
    $nameLines = wrapPdfTextLines($pdf, $fullName, $innerMaxW);
    foreach ($nameLines as $ln) {
        $putCenter($ln, $y, 15, 'B');
        $y += 7.5;
    }
    $y += 3.0;

    $putCenter('Has successfully completed', $y, 13.5);
    $y += 10.5;

    // Course name (bold, wrapped cleanly for long course titles)
    $courseFontSize = strlen($courseName) > 55 ? 12.5 : 14;
    $pdf->SetFont('Times', 'B', $courseFontSize);
    $courseLines = wrapPdfTextLines($pdf, $courseName, $innerMaxW);
    foreach ($courseLines as $ln) {
        $putCenter($ln, $y, $courseFontSize, 'B');
        $y += ($courseFontSize < 13.5 ? 6.5 : 7.2);
    }
    $y += 3.5;

    // Conducted at {ATC Name, City.}
    $conductedText = $conductedAt !== '' ? rtrim($conductedAt, '.') . '.' : 'Authorized Training Centre.';
    $prefix = 'Conducted at ';
    $pdf->SetFont('Times', '', 13);
    $prefixW = $pdf->GetStringWidth(provCertEncode($prefix));
    $pdf->SetFont('Times', 'B', 13);
    $atcW = $pdf->GetStringWidth(provCertEncode($conductedText));

    if (($prefixW + $atcW) <= $innerMaxW) {
        $startX = ($W - ($prefixW + $atcW)) / 2.0;
        $pdf->SetTextColor(15, 15, 15);
        $pdf->SetFont('Times', '', 13);
        $pdf->SetXY($startX, $y);
        $pdf->Cell($prefixW, 6, provCertEncode($prefix), 0, 0, 'L');
        $pdf->SetFont('Times', 'B', 13);
        $pdf->SetXY($startX + $prefixW, $y);
        $pdf->Cell($atcW, 6, provCertEncode($conductedText), 0, 0, 'L');
        $y += 13.5;
    } else {
        $putCenter('Conducted at', $y, 13);
        $y += 7.0;
        $pdf->SetFont('Times', 'B', 13);
        foreach (wrapPdfTextLines($pdf, $conductedText, $innerMaxW) as $ln) {
            $putCenter($ln, $y, 13, 'B');
            $y += 7.0;
        }
        $y += 6.5;
    }

    // Duration & exam sentence
    $durSentence = 'The course duration is ' . $duration . ', and has passed the examination';
    $pdf->SetFont('Times', '', 13);
    foreach (wrapPdfTextLines($pdf, $durSentence, $innerMaxW) as $ln) {
        $putCenter($ln, $y, 13);
        $y += 7.5;
    }
    $y += 2.5;

    // Grade line (with curly double quotes matching demo)
    if ($grade !== '' && strcasecmp($grade, 'Fail') !== 0) {
        $lQuote = chr(147);
        $rQuote = chr(148);
        $pdf->SetTextColor(15, 15, 15);
        $pdf->SetFont('Times', '', 13);
        $gradeRaw = 'with ' . $lQuote . ' ' . provCertEncode($grade) . ' ' . $rQuote . ' grade.';
        $pdf->SetXY(0, $y);
        $pdf->Cell($W, 6, $gradeRaw, 0, 0, 'C');
    } else {
        $putCenter('with passing grade.', $y, 13);
    }

    // Bottom issue date & ATC Seal/Signature row
    $sigY = 205.0;
    $pdf->SetTextColor(15, 15, 15);
    $pdf->SetFont('Times', '', 12.5);
    $pdf->SetXY(28.0, $sigY);
    $pdf->Cell(78.0, 6, provCertEncode('Date of issue : ' . $issueLabel), 0, 0, 'L');

    $pdf->SetDrawColor(120, 120, 120);
    $pdf->SetLineWidth(0.25);
    $pdf->Line(136.0, $sigY - 1.5, 182.0, $sigY - 1.5);
    $pdf->SetXY(118.0, $sigY);
    $pdf->Cell(64.0, 6, provCertEncode('ATC Seal & Signature'), 0, 0, 'R');

    // Verification QR code (centered between Date of issue and ATC Seal & Signature)
    $verifyUrl = trim((string)($data['verify_url'] ?? ''));
    if ($verifyUrl !== '' && function_exists('embedCertificateVerifyQr')) {
        embedCertificateVerifyQr($pdf, $verifyUrl, 94.0, 198.0, 22.0);
    }

    // Bottom PS.- 1-month validity notice (explicitly states valid for 1 month only)
    $pdf->SetTextColor(25, 25, 25);
    $pdf->SetFont('Courier', '', 8.0);
    $psLine1 = 'PS.- This provisional certificate is valid for 1 month only (valid till ' . $validTillLabel . ').';
    $psLine2 = 'Please collect the Final certificate on / before ' . $validTillLabel . '.';
    $pdf->SetXY($frameX + 4.0, 239.0);
    $pdf->Cell($frameW - 8.0, 4.5, provCertEncode($psLine1), 0, 0, 'C');
    $pdf->SetXY($frameX + 4.0, 244.5);
    $pdf->Cell($frameW - 8.0, 4.5, provCertEncode($psLine2), 0, 0, 'C');

    // Subtle registration reference right inside the bottom edge
    $regId = trim((string)($data['reg_id'] ?? ''));
    if ($regId !== '') {
        $pdf->SetTextColor(110, 110, 110);
        $pdf->SetFont('Courier', '', 7.2);
        $pdf->SetXY($frameX + 4.0, 263.5);
        $pdf->Cell($frameW - 8.0, 4.0, provCertEncode('Reg. ID: ' . $regId . '  |  Status: Provisional (Valid for 1 Month Only)'), 0, 0, 'C');
    }

    return $pdf;
}

if (defined('PROVISIONAL_CERT_LIB_ONLY')) {
    return;
}

/** Render a clean HTML message page for eligibility / expiry errors. */
function provCertErrorPage(int $statusCode, string $title, string $message): void
{
    http_response_code($statusCode);
    $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $m = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo "<!DOCTYPE html><html lang='en'><head><meta charset='UTF-8'><meta name='viewport' content='width=device-width,initial-scale=1.0'>"
        . "<title>{$t}</title>"
        . "<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f4f6fb;font-family:system-ui,-apple-system,sans-serif;padding:1rem;color:#0f172a}"
        . ".card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;max-width:460px;width:100%;padding:2rem;text-align:center;box-shadow:0 12px 30px rgba(15,23,42,.07)}"
        . "h1{font-size:1.25rem;margin:0 0 .65rem;color:#0f172a}p{font-size:.92rem;line-height:1.6;color:#475569;margin:0 0 1.5rem}"
        . "a{display:inline-block;padding:.65rem 1.25rem;background:#4361ee;color:#fff;text-decoration:none;border-radius:10px;font-weight:700;font-size:.86rem}</style>"
        . "</head><body><div class='card'><h1>{$t}</h1><p>{$m}</p>"
        . "<a href='completion_certificate'>&larr; Back to Completion Certificates</a></div></body></html>";
    exit;
}

requireLogin(['ATC CENTER', 'Admin', 'DLC Office']);

$pdo = getDBConnection();
$sessionRole = (string)(getUserRole() ?? '');
$sessionAtcId = (int)($_SESSION['atc_id'] ?? 0);

$admId = (int)($_GET['id'] ?? 0);
$regId = trim((string)($_GET['reg_id'] ?? ''));
if ($admId <= 0 && $regId === '') {
    provCertErrorPage(400, 'Missing Student', 'Missing student ID or registration ID parameter.');
}

// Fetch admission + ATC + course metadata
$student = null;
try {
    $baseSql = "
        SELECT a.*,
               atc.name AS atc_name,
               atc.city AS atc_city,
               atc.district AS atc_district,
               atc.atc_code,
               atc.center_type,
               c.duration AS course_duration,
               c.course_type AS course_type,
               es.exam_status AS sched_exam_status,
               es.exam_date AS sched_exam_date,
               es.updated_at AS sched_updated_at
        FROM admissions a
        LEFT JOIN atc_centers atc ON atc.id = a.atc_id
        LEFT JOIN courses c ON c.course_name = a.course AND c.status = 'Active'
        LEFT JOIN exam_schedules es ON es.admission_id = a.id AND es.atc_id = a.atc_id
    ";
    if ($admId > 0) {
        $st = $pdo->prepare($baseSql . " WHERE a.id = ? LIMIT 1");
        $st->execute([$admId]);
        $student = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$student && $regId !== '') {
        $st = $pdo->prepare($baseSql . " WHERE a.registration_id = ? LIMIT 1");
        $st->execute([$regId]);
        $student = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$student) {
            $st = $pdo->prepare($baseSql . " WHERE a.roll_no = ? LIMIT 1");
            $st->execute([$regId]);
            $student = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    }
} catch (Throwable $e) {
    provCertErrorPage(500, 'Server Error', 'Could not load student details. Please try again.');
}

if (!$student) {
    provCertErrorPage(404, 'Student Not Found', 'The requested student record could not be found.');
}

$studentAtcId = (int)($student['atc_id'] ?? 0);
if ($sessionRole === 'ATC CENTER' && $studentAtcId !== $sessionAtcId) {
    provCertErrorPage(403, 'Access Denied', 'You can only view provisional certificates for students enrolled at your centre.');
}

$admissionId = (int)($student['id'] ?? 0);
if ($sessionRole === 'ATC CENTER' && !admissionHasHoSharePaid($pdo, $admissionId, $studentAtcId ?: null, $student)) {
    provCertErrorPage(403, 'HO Share Pending', 'HO share payment must be completed before the provisional certificate can be issued.');
}

$courseName = trim((string)($student['course'] ?? ''));
if (empty($student['course_type']) && $courseName !== '') {
    try {
        $ctSt = $pdo->prepare("SELECT course_type FROM courses WHERE status = 'Active' AND (course_name = ? OR ? LIKE CONCAT(course_name, '%')) LIMIT 1");
        $ctSt->execute([$courseName, $courseName]);
        $foundType = $ctSt->fetchColumn();
        if ($foundType) {
            $student['course_type'] = $foundType;
        }
    } catch (Throwable $e) {}
}

$lookupReg = trim((string)($student['registration_id'] ?? ''));
if ($lookupReg === '') {
    $lookupReg = trim((string)($student['roll_no'] ?? ''));
}

// Resolve pass date, score + grade (main exam ONLY — demo exams are excluded)
$passDate = '';
$grade = '';
$score = null;
$isTyping = function_exists('isTypingCourse') && isTypingCourse($student['course_type'] ?? null, $courseName);

if ($isTyping) {
    $speeds = typingMarksheetSpeedDefaults($courseName);
    $typing = getAdmissionTypingMarks($pdo, $admissionId, $speeds['wpm'], $speeds['kph']);
    if (!$typing || ($typing['grade'] ?? '') === 'Fail' || (int)($typing['total'] ?? 0) < 40) {
        provCertErrorPage(403, 'Not Eligible Yet', 'Provisional certificate is available only after typing assessment marks are entered with a passing score (40+).');
    }
    $score = (int)($typing['total'] ?? 0);
    $grade = (string)$typing['grade'];
    $rawDt = trim((string)($typing['updated_at'] ?? ''));
    $passDate = $rawDt !== '' ? date('Y-m-d', strtotime($rawDt)) : date('Y-m-d');
} else {
    $examPass = null;
    if ($lookupReg !== '' && function_exists('examIntegrationReady') && examIntegrationReady() && function_exists('fetchStudentPassingExamResult')) {
        try {
            $examPass = fetchStudentPassingExamResult($lookupReg);
        } catch (Throwable $e) {
            $examPass = null;
        }
    }

    if ($examPass && (int)($examPass['score'] ?? 0) >= 40) {
        $passDate = trim((string)($examPass['exam_date'] ?? date('Y-m-d')));
        $finalScore = (int)($examPass['score'] ?? 0);
        // Use combined Exam/40 + ATC/60 grade when ATC internal marks exist
        if (function_exists('isGiitItCourse') && isGiitItCourse($student['course_type'] ?? null, $courseName)) {
            $atcRow = getAdmissionAtcMarks($pdo, $admissionId);
            if ($atcRow !== null) {
                $composed = composeItCertificateScores($examPass, (int)$atcRow['atc_marks']);
                if (!empty($composed['complete']) && ($composed['grade'] ?? '') !== 'Fail') {
                    $finalScore = (int)$composed['total'];
                }
            }
        }
        $score = $finalScore;
        $grade = courseExamGradeFromScore($finalScore);
    } elseif (($student['sched_exam_status'] ?? '') === 'Passed') {
        $fallbackDt = trim((string)($student['sched_exam_date'] ?? ''));
        if ($fallbackDt === '' && !empty($student['sched_updated_at'])) {
            $fallbackDt = date('Y-m-d', strtotime((string)$student['sched_updated_at']));
        }
        $passDate = $fallbackDt !== '' ? $fallbackDt : date('Y-m-d');
        $score = null;
        $grade = '';
    } else {
        provCertErrorPage(403, 'Main Exam Not Passed', 'The provisional certificate is available only after the student passes the main exam (demo exams do not count).');
    }
}

// Enforce 30-day visibility window (IST)
$todayTs = strtotime(date('Y-m-d') . ' 00:00:00');
$passTs = strtotime($passDate . ' 00:00:00');
if ($passTs === false) {
    $passTs = $todayTs;
    $passDate = date('Y-m-d');
}
$daysSincePass = (int)floor(($todayTs - $passTs) / 86400);
if ($sessionRole === 'ATC CENTER' && $daysSincePass > 30) {
    provCertErrorPage(
        403,
        'Provisional Certificate Expired',
        'Provisional certificates remain visible on the ATC portal for 30 days from the exam pass date ('
        . provCertFormatDate($passDate) . '). Please collect the Final certificate from Head Office.'
    );
}

$fullName = formatPersonNameTitleCase(trim(
    ($student['first_name'] ?? '') . ' ' .
    (!empty($student['middle_name']) ? $student['middle_name'] . ' ' : '') .
    ($student['last_name'] ?? '')
));
$atcCity = trim((string)($student['atc_city'] ?? ($student['atc_district'] ?? '')));
$conductedAt = trim((string)($student['atc_name'] ?? '')) . ($atcCity !== '' ? ', ' . $atcCity : '');
$certBrand = courseCertificateBrand(
    $student['course_type'] ?? null,
    $student['center_type'] ?? null,
    $courseName
);

$validTillDate = date('Y-m-d', strtotime('+1 month', $passTs));
$courseDuration = trim((string)($student['course_duration'] ?? '3 months'));
if ($courseDuration === '') {
    $courseDuration = '3 months';
}
$verifyUrl = '';
if (function_exists('issueProvisionalCertificateRecord')) {
    try {
        $provRec = issueProvisionalCertificateRecord($pdo, [
            'admission_id' => $admissionId,
            'reg_id'       => $lookupReg,
            'student_name' => $fullName,
            'course'       => $courseName !== '' ? $courseName : 'Course',
            'atc_name'     => $conductedAt,
            'atc_code'     => trim((string)($student['atc_code'] ?? '')),
            'score'        => $score,
            'grade'        => $grade,
            'duration'     => $courseDuration,
            'issue_date'   => $passDate,
            'valid_till'   => $validTillDate,
            'brand'        => $certBrand,
            'photo_path'   => trim((string)($student['photo'] ?? '')),
        ]);
        $verifyUrl = (string)($provRec['verify_url'] ?? '');
    } catch (Throwable $e) {
        error_log('Provisional cert QR persist failed: ' . $e->getMessage());
        $verifyUrl = '';
    }
}

try {
    $pdf = buildProvisionalCertificatePdf([
        'brand'        => $certBrand,
        'full_name'    => $fullName,
        'course_name'  => $courseName !== '' ? $courseName : 'Course',
        'conducted_at' => $conductedAt,
        'duration'     => $courseDuration,
        'grade'        => $grade,
        'issue_date'   => $passDate,
        'reg_id'       => $lookupReg,
        'verify_url'   => $verifyUrl,
    ]);

    $safeReg = preg_replace('/[^A-Za-z0-9_-]/', '_', $lookupReg ?: ('ID_' . $admissionId));
    $mode = (isset($_GET['download']) && $_GET['download'] === '1') ? 'D' : 'I';
    $pdf->Output($mode, 'Provisional_Certificate_' . $safeReg . '.pdf');
} catch (Throwable $e) {
    provCertErrorPage(500, 'PDF Generation Error', 'Could not generate the provisional certificate PDF. Please contact support.');
}
