<?php
/**
 * ATC — Abacus / Vedic Maths student certificate PDF
 * Landscape blank: assets/templates/gyanam_abacus_vedic_student_certificate.png
 *
 * GET/POST:
 *   admission_id (required)
 *   grade (required) — A++ | A+ | A | B | C
 *   level (required) — e.g. 1, Junior
 *   place (optional) — defaults to ATC city/district
 *   preview=1 — inline view instead of download
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../assets/fpdi/fpdi_autoload.php';

use setasign\Fpdi\Fpdi;

requireLogin(['ATC CENTER', 'Admin']);

$pdo = getDBConnection();
$role = getUserRole() ?? '';
$sessionAtcId = (int)($_SESSION['atc_id'] ?? 0);

$admissionId = (int)($_REQUEST['admission_id'] ?? 0);
$grade = trim((string)($_REQUEST['grade'] ?? ''));
$level = trim((string)($_REQUEST['level'] ?? ''));
$placeIn = trim((string)($_REQUEST['place'] ?? ''));
$preview = isset($_REQUEST['preview']);

if ($admissionId <= 0) {
    http_response_code(400);
    die('Missing admission_id.');
}

$allowedGrades = abacusVedicCertificateGrades();
if (!in_array($grade, $allowedGrades, true)) {
    http_response_code(400);
    die('Select a valid grade (A++, A+, A, B, or C).');
}
if ($level === '') {
    http_response_code(400);
    die('Level is required.');
}

$stmt = $pdo->prepare("
    SELECT
        a.id, a.atc_id, a.roll_no, a.registration_id,
        a.first_name, a.middle_name, a.last_name, a.gender, a.course,
        a.status,
        c.course_type,
        atc.name AS atc_name, atc.city AS atc_city, atc.district AS atc_district,
        atc.taluka AS atc_taluka, atc.state AS atc_state, atc.atc_code
    FROM admissions a
    LEFT JOIN courses c ON c.course_name = a.course AND c.status = 'Active'
    LEFT JOIN atc_centers atc ON atc.id = a.atc_id
    WHERE a.id = ?
    LIMIT 1
");
$stmt->execute([$admissionId]);
$stu = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$stu) {
    http_response_code(404);
    die('Student not found.');
}

$stuAtcId = (int)($stu['atc_id'] ?? 0);
if ($role === 'ATC CENTER' && ($sessionAtcId <= 0 || $sessionAtcId !== $stuAtcId)) {
    http_response_code(403);
    die('Access denied.');
}

if (!isAbacusOrVedicCourse($stu['course_type'] ?? null, $stu['course'] ?? null)) {
    http_response_code(400);
    die('This certificate is only for Abacus and Vedic Maths students.');
}

$template = abacusVedicStudentCertificateTemplatePath();
if (!$template) {
    http_response_code(500);
    die('Certificate template missing. Upload assets/templates/gyanam_abacus_vedic_student_certificate.png');
}

$fullName = studentDisplayNameFrom($stu);
$honorific = studentCertificateHonorific($stu['gender'] ?? null);
$stream = abacusVedicStreamLabel($stu['course_type'] ?? null, $stu['course'] ?? null);
$atcName = trim((string)($stu['atc_name'] ?? 'Gyanam ATC'));
$place = $placeIn;
if ($place === '') {
    $parts = array_filter([
        trim((string)($stu['atc_city'] ?? '')),
        trim((string)($stu['atc_district'] ?? '')),
    ]);
    $place = implode(', ', array_unique($parts));
}
if ($place === '') {
    $place = trim((string)($stu['atc_state'] ?? ''));
}
$printDate = date('d/m/Y');

try {
    $pdf = new Fpdi();
    $W = 297.0;
    $H = 210.0;
    $pdf->SetAutoPageBreak(false);
    $pdf->SetMargins(0, 0, 0);
    $pdf->AddPage('L', [$W, $H]);
    $pdf->Image($template, 0, 0, $W, $H, 'PNG');

    // Cover printed blank lines (body + date/place values) then redraw filled text.
    $pdf->SetFillColor(255, 255, 255);
    $pdf->Rect(16, 88, 265, 58, 'F');   // certify / name / level / grade / ATC
    $pdf->Rect(30, 152, 70, 16, 'F');    // date & place values

    $left = 22.0;
    $maxW = $W - 44.0;

    $putLeft = static function (
        string $text,
        float $x,
        float $y,
        float $size,
        string $style = '',
        string $color = '30,30,30'
    ) use ($pdf): void {
        [$r, $g, $b] = array_map('intval', explode(',', $color));
        $pdf->SetTextColor($r, $g, $b);
        $pdf->SetFont('Times', $style, $size);
        $pdf->SetXY($x, $y);
        $pdf->Cell(0, 0, $text, 0, 0, 'L');
    };

    $putWrapped = static function (
        string $text,
        float $x,
        float $y,
        float $maxWidth,
        float $size,
        string $style = '',
        string $color = '20,20,20',
        float $lineH = 7.0
    ) use ($pdf): float {
        [$r, $g, $b] = array_map('intval', explode(',', $color));
        $pdf->SetTextColor($r, $g, $b);
        $pdf->SetFont('Times', $style, $size);
        $words = preg_split('/\s+/', trim($text)) ?: [];
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            $candidate = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && $pdf->GetStringWidth($candidate) > $maxWidth) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $candidate;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        foreach ($lines as $i => $ln) {
            $pdf->SetXY($x, $y + ($i * $lineH));
            $pdf->Cell($maxWidth, 0, $ln, 0, 0, 'L');
        }
        return $y + (max(1, count($lines)) * $lineH);
    };

    $y = 92.0;
    $putLeft('This is to certify that', $left, $y, 13, '', '40,40,40');
    $y = 101.0;
    $nameLine = $honorific . ' ' . $fullName;
    $y = $putWrapped($nameLine, $left, $y, $maxW, 16, 'BI', '15,23,42', 7.5);

    $y += 2.0;
    $completed = 'has successfully completed ' . $level . ' level of ';
    $pdf->SetFont('Times', '', 13);
    $pdf->SetTextColor(40, 40, 40);
    $pdf->SetXY($left, $y);
    $pdf->Write(6, $completed);
    $pdf->SetTextColor(30, 80, 180);
    $pdf->SetFont('Times', 'B', 13);
    $pdf->Write(6, $stream);
    $y += 9.0;

    $putLeft(
        'training and secured ' . $grade . ' Grade.',
        $left,
        $y,
        13,
        '',
        '40,40,40'
    );
    $y += 9.0;
    $putLeft('Gyanam ATC : ' . $atcName, $left, $y, 13, 'B', '30,30,30');

    // Date / Place (labels remain on blank; values over white patch)
    $putLeft($printDate, 34.0, 153.5, 11, 'B', '30,30,30');
    $putLeft($place !== '' ? $place : '—', 36.0, 161.5, 11, 'B', '30,30,30');

    $safeName = preg_replace('/[^A-Za-z0-9]+/', '_', $fullName) ?: 'Student';
    $filename = 'AbacusVedic_Cert_' . $safeName . '_' . date('Ymd') . '.pdf';
    $dest = $preview ? 'I' : 'D';

    if (ob_get_level()) {
        ob_end_clean();
    }
    $pdf->Output($dest, $filename);
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo '<h2>Certificate generation failed</h2>';
    echo '<p>' . htmlspecialchars($e->getMessage()) . '</p>';
    exit;
}
