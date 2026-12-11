<?php
/**
 * ATC — Abacus / Vedic Maths student certificate PDF
 * Uses blank: assets/templates/gyanam_abacus_vedic_student_certificate.pdf
 *
 * Grade and level come ONLY from ATC-saved Abacus / Vedic Marks
 * (physical centre exam). Request grade/level params are ignored.
 *
 * GET/POST:
 *   admission_id (required)
 *   preview=1 — inline view instead of download
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../assets/fpdi/fpdi_autoload.php';

requireLogin(['ATC CENTER']);

$pdo = getDBConnection();
$sessionAtcId = (int)($_SESSION['atc_id'] ?? 0);

$admissionId = (int)($_REQUEST['admission_id'] ?? 0);
$preview = isset($_REQUEST['preview']);

if ($admissionId <= 0) {
    http_response_code(400);
    die('Missing admission_id.');
}
if ($sessionAtcId <= 0) {
    http_response_code(403);
    die('Session error: ATC ID not found.');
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
if ($sessionAtcId !== $stuAtcId) {
    http_response_code(403);
    die('Access denied.');
}

if (!isAbacusOrVedicCourse($stu['course_type'] ?? null, $stu['course'] ?? null)) {
    http_response_code(400);
    die('This certificate is only for Abacus and Vedic Maths students.');
}

// Grade: ATC-saved only. Level: always from course name (e.g. Abacus Level-2 → 2nd).
$savedMarks = getAdmissionAbacusMarks($pdo, $admissionId);
if (!$savedMarks) {
    http_response_code(400);
    die('No grade saved for this student. Add grade on the Abacus / Vedic Certificate page first.');
}
$grade = (string)($savedMarks['grade'] ?? '');
$level = guessAbacusVedicLevelFromCourse($stu['course'] ?? '');
if ($level !== '') {
    $level = normalizeAbacusCertificateLevel($level);
}
if ($level === '' || !preg_match('/^[1-8](st|nd|rd|th)$/i', $level)) {
    http_response_code(400);
    die('Could not read level from course name. Course must include Level-1 … Level-8.');
}
$allowedGrades = abacusVedicCertificateGrades();
if (!in_array($grade, $allowedGrades, true)) {
    http_response_code(400);
    die('Saved grade is incomplete. Re-save grade on the Abacus / Vedic Certificate page.');
}

$fullName = studentDisplayNameFrom($stu);
$honorific = studentCertificateHonorific($stu['gender'] ?? null);
$stream = abacusVedicStreamLabel($stu['course_type'] ?? null, $stu['course'] ?? null);
$atcName = trim((string)($stu['atc_name'] ?? 'Gyanam ATC'));
// Place on the blank is always the ATC city name.
$place = trim((string)($stu['atc_city'] ?? ''));

try {
    $regId = trim((string)($stu['registration_id'] ?? ''));
    if ($regId === '') {
        $regId = trim((string)($stu['roll_no'] ?? ''));
    }
    $courseName = trim((string)($stu['course'] ?? 'Abacus / Vedic Maths'));
    $courseAbv = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', substr($courseName, 0, 12)) ?: 'ABACUS');
    $certNo = 'AV-' . $courseAbv . '-' . ($regId !== '' ? $regId : (string)$admissionId) . '-' . date('Ymd');

    $recordScore = isset($savedMarks['score']) && $savedMarks['score'] !== null
        ? (int)$savedMarks['score']
        : 0;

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
