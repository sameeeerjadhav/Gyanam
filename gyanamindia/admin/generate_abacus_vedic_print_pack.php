<?php
/**
 * Admin — Bulk Abacus / Vedic certificate print pack
 * Merges landscape certificates for selected share-paid + grade-saved students into one PDF.
 *
 * POST (preferred) or GET:
 *   admission_ids[] / admission_ids (comma-separated)
 *   preview=1 — inline; otherwise attachment download
 *   csrf_token — required for POST
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../assets/fpdi/fpdi_autoload.php';

use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

requireLogin(['Admin']);

$pdo = getDBConnection();
ensureSharePaymentSchema($pdo);
ensureAdmissionAbacusMarksSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !requireValidCsrf('bool')) {
    http_response_code(403);
    die('Invalid or expired security token. Please refresh and try again.');
}

$preview = isset($_REQUEST['preview']);
$rawIds = $_REQUEST['admission_ids'] ?? [];
if (is_string($rawIds)) {
    $rawIds = preg_split('/[,\s]+/', $rawIds, -1, PREG_SPLIT_NO_EMPTY) ?: [];
}
if (!is_array($rawIds)) {
    $rawIds = [];
}
$admissionIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn($id) => $id > 0)));

$maxPack = 40;
if ($admissionIds === []) {
    http_response_code(400);
    die('Select at least one ready student to build a print pack.');
}
if (count($admissionIds) > $maxPack) {
    http_response_code(400);
    die('Print pack is limited to ' . $maxPack . ' certificates at a time. Select fewer students.');
}

$paidMap = getHoSharePaidAdmissionIds($pdo, null);
$marksMap = getAdmissionAbacusMarksMap($pdo, $admissionIds);

$ph = implode(',', array_fill(0, count($admissionIds), '?'));
$stmt = $pdo->prepare("
    SELECT
        a.id, a.atc_id, a.roll_no, a.registration_id,
        a.first_name, a.middle_name, a.last_name, a.gender, a.course,
        COALESCE(a.ho_share_paid, 0) AS ho_share_paid,
        c.course_type,
        atc.name AS atc_name, atc.city AS atc_city, atc.atc_code
    FROM admissions a
    LEFT JOIN courses c ON c.course_name = a.course
    LEFT JOIN atc_centers atc ON atc.id = a.atc_id
    WHERE a.id IN ($ph) AND a.status = 'Active'
");
$stmt->execute($admissionIds);
$byId = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $byId[(int)$row['id']] = $row;
}

$pageBytesList = [];
$skipped = [];
$included = 0;

foreach ($admissionIds as $admissionId) {
    $stu = $byId[$admissionId] ?? null;
    if (!$stu) {
        $skipped[] = "#{$admissionId} not found";
        continue;
    }
    if (!isAbacusOrVedicCourse($stu['course_type'] ?? null, $stu['course'] ?? null)) {
        $skipped[] = "#{$admissionId} not Abacus/Vedic";
        continue;
    }

    $sharePaid = !empty($stu['ho_share_paid']) || isset($paidMap[$admissionId]);
    $saved = $marksMap[$admissionId] ?? null;
    $grade = trim((string)($saved['grade'] ?? ''));
    $level = abacusVedicLevelFromCourseName($stu['course'] ?? '');
    $allowedGrades = abacusVedicCertificateGrades();

    if (!$sharePaid) {
        $skipped[] = "#{$admissionId} share unpaid";
        continue;
    }
    if ($grade === '' || !in_array($grade, $allowedGrades, true)) {
        $skipped[] = "#{$admissionId} grade missing";
        continue;
    }
    if ($level === '') {
        $skipped[] = "#{$admissionId} level missing";
        continue;
    }

    $fullName = studentDisplayNameFrom($stu);
    $honorific = studentCertificateHonorific($stu['gender'] ?? null);
    $stream = abacusVedicStreamLabel($stu['course_type'] ?? null, $stu['course'] ?? null);
    $atcName = trim((string)($stu['atc_name'] ?? 'Gyanam ATC'));
    $place = trim((string)($stu['atc_city'] ?? ''));
    $regId = trim((string)($stu['registration_id'] ?? ''));
    if ($regId === '') {
        $regId = trim((string)($stu['roll_no'] ?? ''));
    }
    $courseName = trim((string)($stu['course'] ?? 'Abacus / Vedic Maths'));
    $courseAbv = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', substr($courseName, 0, 12)) ?: 'ABACUS');
    $certNo = 'AV-' . $courseAbv . '-' . ($regId !== '' ? $regId : (string)$admissionId) . '-' . date('Ymd');
    $recordScore = isset($saved['score']) && $saved['score'] !== null ? (int)$saved['score'] : 0;
    $stuAtcId = (int)($stu['atc_id'] ?? 0);

    $verifyUrl = '';
    if (!$preview) {
        try {
            $issued = markCertificatePrinted($pdo, [
                'cert_no' => $certNo,
                'student_name' => $fullName,
                'reg_id' => $regId,
                'course' => $courseName,
                'atc_name' => $atcName,
                'atc_code' => trim((string)($stu['atc_code'] ?? '')),
                'score' => $recordScore,
                'grade' => $grade,
                'duration' => '',
                'issue_date' => date('Y-m-d'),
                'brand' => 'abacus',
                'photo_path' => '',
                'admission_id' => $admissionId,
                'issued_by_atc_id' => $stuAtcId ?: null,
                'source' => 'abacus_vedic_pack',
                'printed_by_user_id' => (int)($_SESSION['user_id'] ?? 0) ?: null,
            ]);
            if (!empty($issued['cert_no'])) {
                $certNo = (string)$issued['cert_no'];
            }
            $verifyUrl = (string)($issued['verify_url'] ?? '');
        } catch (Throwable $issueE) {
            $verifyUrl = rtrim(certificatePublicBaseUrl(), '/') . '/verify_certificate.php?' . http_build_query([
                'sample' => '1',
                'cert_no' => $certNo,
                'name' => $fullName,
                'reg_id' => $regId,
                'course' => $courseName,
                'atc' => $atcName,
                'grade' => $grade,
                'brand' => 'abacus',
            ]);
        }
    } else {
        $verifyUrl = rtrim(certificatePublicBaseUrl(), '/') . '/verify_certificate.php?' . http_build_query([
            'sample' => '1',
            'cert_no' => $certNo,
            'name' => $fullName,
            'reg_id' => $regId,
            'course' => $courseName,
            'atc' => $atcName,
            'grade' => $grade,
            'brand' => 'abacus',
        ]);
    }

    try {
        $pageBytesList[] = buildAbacusVedicLandscapeCertificatePdf([
            'full_name' => $fullName,
            'honorific' => $honorific,
            'level' => $level,
            'stream' => $stream,
            'grade' => $grade,
            'atc_name' => $atcName,
            'place' => $place,
            'print_date' => date('d/m/Y'),
            'verify_url' => $verifyUrl,
        ]);
        $included++;
    } catch (Throwable $e) {
        $skipped[] = "#{$admissionId} PDF error";
    }
}

if ($pageBytesList === []) {
    http_response_code(400);
    $msg = 'No ready certificates could be built.';
    if ($skipped !== []) {
        $msg .= ' Skipped: ' . implode('; ', array_slice($skipped, 0, 8));
    }
    die(htmlspecialchars($msg));
}

try {
    $merged = new Fpdi();
    $merged->SetTitle('Abacus / Vedic Certificate Print Pack');
    $merged->SetAuthor('Gyanam India Educational Services');
    $merged->SetAutoPageBreak(false);

    foreach ($pageBytesList as $pageBytes) {
        $pageCount = $merged->setSourceFile(StreamReader::createByString($pageBytes));
        for ($i = 1; $i <= $pageCount; $i++) {
            $tpl = $merged->importPage($i);
            $size = $merged->getTemplateSize($tpl);
            $orientation = ($size['width'] > $size['height']) ? 'L' : 'P';
            $merged->AddPage($orientation, [$size['width'], $size['height']]);
            $merged->useTemplate($tpl);
        }
    }

    $filename = 'AbacusVedic_PrintPack_' . $included . '_' . date('Ymd_His') . '.pdf';
    if (ob_get_level()) {
        ob_end_clean();
    }
    $merged->Output($preview ? 'I' : 'D', $filename);
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo '<h2>Print pack failed</h2>';
    echo '<p>' . htmlspecialchars($e->getMessage()) . '</p>';
    exit;
}
