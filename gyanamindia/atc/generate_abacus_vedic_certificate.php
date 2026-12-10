<?php
/**
 * ATC — Abacus / Vedic Maths student certificate PDF
 * Uses blank: assets/templates/gyanam_abacus_vedic_student_certificate.pdf
 * Body text matches the official layout in image.png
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

$template = abacusVedicStudentCertificateTemplate();
if (!$template) {
    http_response_code(500);
    die('Certificate template missing. Upload assets/templates/gyanam_abacus_vedic_student_certificate.pdf');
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
    $pdf->SetAutoPageBreak(false);
    $pdf->SetMargins(0, 0, 0);

    $W = 862.0;
    $H = 609.0;

    if (($template['type'] ?? '') === 'pdf') {
        try {
            $pageCount = $pdf->setSourceFile($template['path']);
            if ($pageCount < 1) {
                throw new RuntimeException('Blank PDF has no pages.');
            }
            $tplId = $pdf->importPage(1);
            $size = $pdf->getTemplateSize($tplId);
            $W = (float)$size['width'];
            $H = (float)$size['height'];
            $pdf->AddPage($W > $H ? 'L' : 'P', [$W, $H]);
            $pdf->useTemplate($tplId, 0, 0, $W, $H);
        } catch (Throwable $importErr) {
            // Free FPDI cannot read some PDF 1.5+ templates — use PNG fallback.
            $png = __DIR__ . '/../assets/templates/gyanam_abacus_vedic_student_certificate.png';
            if (!is_file($png)) {
                throw $importErr;
            }
            $W = 297.0;
            $H = 210.0;
            $pdf->AddPage('L', [$W, $H]);
            $pdf->Image($png, 0, 0, $W, $H, 'PNG');
        }
    } else {
        $W = 297.0;
        $H = 210.0;
        $pdf->AddPage('L', [$W, $H]);
        $pdf->Image($template['path'], 0, 0, $W, $H, 'PNG');
    }

    // Scale overlay from native blank size (862×609 pt) to whatever page we drew.
    $sx = $W / 862.0;
    $sy = $H / 609.0;
    $X = static function (float $x) use ($sx): float {
        return $x * $sx;
    };
    $Y = static function (float $y) use ($sy): float {
        return $y * $sy;
    };
    $S = static function (float $pt) use ($sx, $sy): float {
        return $pt * min($sx, $sy);
    };

    $put = static function (
        string $text,
        float $x,
        float $y,
        float $size,
        string $style = '',
        string $color = '35,35,35',
        string $align = 'L',
        ?float $width = null
    ) use ($pdf, $X, $Y, $S, $W): void {
        [$r, $g, $b] = array_map('intval', explode(',', $color));
        $pdf->SetTextColor($r, $g, $b);
        $pdf->SetFont('Times', $style, $S($size));
        $w = $width !== null ? $width * ($W / 862.0) : ($W - $X($x) - $X(40));
        $pdf->SetXY($X($x), $Y($y));
        $pdf->Cell($w, 0, $text, 0, 0, $align);
    };

    /*
     * Layout matches image.png body on the blank PDF:
     *   This is to certify that
     *   Miss/Master {Name}
     *   has successfully completed {level} level of Abacus / Phonics / Vedic Maths
     *   training and secured {grade} Grade.
     *   Gyanam ATC : {ATC}
     *   Date / Place (bottom left)
     */
    $left = 70.0;

    // Body block — same wording/order as image.png
    $put('This is to certify that', $left, 245.0, 16, '', '45,45,45');

    $nameLine = $honorific . '  ' . $fullName;
    $put($nameLine, $left, 280.0, 20, 'BI', '20,30,60');

    // "has successfully completed {level} level of {stream}"
    $pdf->SetFont('Times', '', $S(16));
    $pdf->SetTextColor(45, 45, 45);
    $pdf->SetXY($X($left), $Y(320.0));
    $pdf->Write($S(8), 'has successfully completed ');
    $pdf->SetFont('Times', 'BU', $S(16));
    $pdf->SetTextColor(20, 30, 60);
    $pdf->Write($S(8), $level);
    $pdf->SetFont('Times', '', $S(16));
    $pdf->SetTextColor(45, 45, 45);
    $pdf->Write($S(8), ' level of ');
    $pdf->SetFont('Times', 'B', $S(16));
    $pdf->SetTextColor(30, 80, 180); // blue course stream like image.png
    $pdf->Write($S(8), $stream);

    $put('training and secured ' . $grade . ' Grade.', $left, 355.0, 16, '', '45,45,45');
    $put('Gyanam ATC : ' . $atcName, $left, 390.0, 16, 'B', '30,30,30');

    // Date & Place (bottom left, above grade key)
    $put('Date :  ' . $printDate, 70.0, 465.0, 13, 'B', '35,35,35');
    $put('Place :  ' . ($place !== '' ? $place : '—'), 70.0, 488.0, 13, 'B', '35,35,35');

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
