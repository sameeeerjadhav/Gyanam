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

try {
    $regId = trim((string)($stu['registration_id'] ?? ''));
    if ($regId === '') {
        $regId = trim((string)($stu['roll_no'] ?? ''));
    }
    $courseName = trim((string)($stu['course'] ?? 'Abacus / Vedic Maths'));
    $courseAbv = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', substr($courseName, 0, 12)) ?: 'ABACUS');
    $certNo = 'AV-' . $courseAbv . '-' . ($regId !== '' ? $regId : (string)$admissionId) . '-' . date('Ymd');

    // Prefer score saved by ATC from the physical centre exam (Abacus / Vedic Marks).
    $savedMarks = getAdmissionAbacusMarks($pdo, $admissionId);
    $recordScore = 0;
    if ($savedMarks && isset($savedMarks['score']) && $savedMarks['score'] !== null) {
        $recordScore = (int)$savedMarks['score'];
    }

    $verifyUrl = '';
    if (!$preview) {
        try {
            $issued = issueCertificateRecord($pdo, [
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
                'source' => 'abacus_vedic',
            ]);
            $verifyUrl = (string)($issued['verify_url'] ?? '');
        } catch (Throwable $issueE) {
            // Still print certificate without a live verify record
            $verifyUrl = rtrim(certificatePublicBaseUrl(), '/') . '/verify_certificate.php?' . http_build_query([
                'sample'  => '1',
                'cert_no' => $certNo,
                'name'    => $fullName,
                'reg_id'  => $regId,
                'course'  => $courseName,
                'atc'     => $atcName,
                'grade'   => $grade,
                'brand'   => 'abacus',
            ]);
        }
    } else {
        $verifyUrl = rtrim(certificatePublicBaseUrl(), '/') . '/verify_certificate.php?' . http_build_query([
            'sample'  => '1',
            'cert_no' => $certNo,
            'name'    => $fullName,
            'reg_id'  => $regId,
            'course'  => $courseName,
            'atc'     => $atcName,
            'grade'   => $grade,
            'brand'   => 'abacus',
        ]);
    }

    $pdfBytes = buildAbacusVedicLandscapeCertificatePdf([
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

    $safeName = preg_replace('/[^A-Za-z0-9]+/', '_', $fullName) ?: 'Student';
    $filename = 'AbacusVedic_Cert_' . $safeName . '_' . date('Ymd') . '.pdf';

    if (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . ($preview ? 'inline' : 'attachment') . '; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdfBytes));
    echo $pdfBytes;
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo '<h2>Certificate generation failed</h2>';
    echo '<p>' . htmlspecialchars($e->getMessage()) . '</p>';
    exit;
}
