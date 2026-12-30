<?php
/**
 * Admin — Abacus / Vedic Maths grades + certificate download
 * Lists only Abacus / Vedic Maths course students.
 * Admin can set/correct grades and download landscape certificates for dispatch.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['Admin']);

$pdo = getDBConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);

ensureSharePaymentSchema($pdo);
ensureAdmissionAbacusMarksSchema($pdo);

$grades = abacusVedicCertificateGrades();
$templateOk = abacusVedicStudentCertificateTemplatePath() !== null;
$flashOk = '';
$flashErr = '';

$atcs = [];
try {
    $atcs = $pdo->query("
        SELECT id, name, atc_code, city
        FROM atc_centers
        WHERE status = 'Active' OR status IS NULL OR status = ''
        ORDER BY name ASC
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {
    try {
        $atcs = $pdo->query("SELECT id, name, atc_code, city FROM atc_centers ORDER BY name ASC")
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e2) {
        $atcs = [];
    }
}

$src = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : $_GET;
$filterAtcId = (int)($src['atc_id'] ?? 0);
$filterStream = strtolower(trim((string)($src['stream'] ?? '')));
if (!in_array($filterStream, ['', 'abacus', 'vedic'], true)) {
    $filterStream = '';
}
$filterShare = strtolower(trim((string)($src['share'] ?? '')));
if (!in_array($filterShare, ['', 'paid', 'unpaid'], true)) {
    $filterShare = '';
}
$filterGrade = strtolower(trim((string)($src['grade_status'] ?? '')));
if (!in_array($filterGrade, ['', 'saved', 'pending'], true)) {
    $filterGrade = '';
}
$filterReady = !empty($src['ready']) && (string)$src['ready'] === '1';
if ($filterReady) {
    // Ready to print = share paid + grade saved
    $filterShare = 'paid';
    $filterGrade = 'saved';
}
$filterQ = trim((string)($src['q'] ?? ''));

function adminAbacusPhotoUrl(?string $photoRel): string
{
    $photoRel = trim((string)$photoRel);
    if ($photoRel === '') {
        return '';
    }
    $rel = ltrim(str_replace('\\', '/', $photoRel), '/');
    $fs = __DIR__ . '/../' . $rel;
    if (!is_file($fs)) {
        return '';
    }
    return '../' . $rel;
}

/** Strict: admission course name must mention Abacus or Vedic. */
function isStrictAbacusVedicAdmission(?string $courseType, ?string $courseName): bool
{
    $cn = strtolower(trim((string)$courseName));
    if ($cn !== '' && (str_contains($cn, 'abacus') || str_contains($cn, 'vedic'))) {
        return true;
    }
    $ct = strtolower(trim((string)$courseType));
    return str_contains($ct, 'abacus') || str_contains($ct, 'vedic');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_abacus_grade'])) {
    $admissionId = (int)($_POST['admission_id'] ?? 0);
    if (!requireValidCsrf('bool')) {
        $flashErr = 'Invalid or expired security token. Please refresh and try again.';
    } elseif ($admissionId <= 0) {
        $flashErr = 'Invalid student.';
    } else {
        $pdo->prepare("DELETE FROM admission_abacus_marks WHERE admission_id = ?")->execute([$admissionId]);
        try {
            $pdo->prepare("
                UPDATE issued_certificates
                SET grade = '', score = 0, lifecycle_status = 'draft'
                WHERE admission_id = ? AND brand = 'abacus' AND lifecycle_status NOT IN ('printed', 'dispatched')
            ")->execute([$admissionId]);
        } catch (Throwable $e) {}
        $flashOk = 'Grade and score cleared.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_abacus_grade'])) {
    $admissionId = (int)($_POST['admission_id'] ?? 0);
    $grade = trim((string)($_POST['grade'] ?? ''));
    $scoreRaw = trim((string)($_POST['score'] ?? ''));
    $score = $scoreRaw !== '' ? $scoreRaw : null;

    if (!requireValidCsrf('bool')) {
        $flashErr = 'Invalid or expired security token. Please refresh and try again.';
    } elseif ($admissionId <= 0) {
        $flashErr = 'Invalid student.';
    } else {
        $chk = $pdo->prepare("
            SELECT a.id, a.course, a.atc_id, c.course_type
            FROM admissions a
            LEFT JOIN courses c ON c.course_name = a.course
            WHERE a.id = ? AND a.status = 'Active'
            LIMIT 1
        ");
        $chk->execute([$admissionId]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $flashErr = 'Student not found.';
        } elseif (!isStrictAbacusVedicAdmission($row['course_type'] ?? null, $row['course'] ?? null)) {
            $flashErr = 'Not an Abacus / Vedic Maths student.';
        } else {
            $level = abacusVedicLevelFromCourseName($row['course'] ?? '');
            if ($level === '') {
                $flashErr = 'Could not read level from course name. Course must include Level-1 … Level-8.';
            } elseif (!upsertAdmissionAbacusMarks(
                $pdo,
                $admissionId,
                $level,
                $grade,
                $score,
                (int)($row['atc_id'] ?? 0) ?: null,
                $userId,
                'Admin',
                null
            )) {
                $flashErr = 'Could not save. Choose a valid grade (A++–C).';
            } else {
                $sharePaid = admissionHasHoSharePaid($pdo, $admissionId, (int)($row['atc_id'] ?? 0) ?: null, $row);
                ensureCertificateIssuance($pdo, $admissionId, 'abacus', [
                    'course' => (string)($row['course'] ?? ''),
                    'grade' => $grade,
                    'score' => $score !== null ? (int)$score : 0,
                    'issued_by_atc_id' => (int)($row['atc_id'] ?? 0) ?: null,
                    'print_ready' => $sharePaid && $level !== '',
                    'source' => 'abacus_vedic',
                ]);
                $flashOk = 'Grade saved. You can preview or download the certificate.';
            }
        }
    }
}

$paidMap = getHoSharePaidAdmissionIds($pdo, $filterAtcId > 0 ? $filterAtcId : null);
$paidIds = array_values(array_map('intval', array_keys($paidMap)));

$students = [];
$pagerParams = paginationParams(50);
$pager = paginationMeta(0, $pagerParams);
$requireAtcOrSearch = ($filterAtcId <= 0 && $filterQ === '');
try {
    if (!$requireAtcOrSearch) {
        $whereSql = "
            a.status = 'Active'
            AND (
                  LOWER(COALESCE(a.course, '')) LIKE '%abacus%'
               OR LOWER(COALESCE(a.course, '')) LIKE '%vedic%'
            )
        ";
        $params = [];
        if ($filterAtcId > 0) {
            $whereSql .= ' AND a.atc_id = ?';
            $params[] = $filterAtcId;
        }
        if ($filterStream === 'abacus') {
            $whereSql .= " AND LOWER(COALESCE(a.course, '')) LIKE '%abacus%' AND LOWER(COALESCE(a.course, '')) NOT LIKE '%vedic%'";
        } elseif ($filterStream === 'vedic') {
            $whereSql .= " AND LOWER(COALESCE(a.course, '')) LIKE '%vedic%'";
        }
        if ($filterQ !== '') {
            $whereSql .= " AND (
                LOWER(CONCAT_WS(' ', a.first_name, a.middle_name, a.last_name)) LIKE ?
                OR LOWER(COALESCE(a.registration_id, '')) LIKE ?
                OR LOWER(COALESCE(a.roll_no, '')) LIKE ?
                OR LOWER(COALESCE(a.course, '')) LIKE ?
                OR LOWER(COALESCE(atc.name, '')) LIKE ?
            )";
            $like = '%' . mb_strtolower($filterQ) . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }
        if ($filterReady || $filterGrade === 'saved') {
            $whereSql .= " AND EXISTS (
                SELECT 1 FROM admission_abacus_marks am
                WHERE am.admission_id = a.id AND TRIM(COALESCE(am.grade, '')) <> ''
            )";
        }
        if ($filterReady || $filterShare === 'paid') {
            if ($paidIds !== []) {
                $phPaid = implode(',', array_fill(0, count($paidIds), '?'));
                $whereSql .= " AND (COALESCE(a.ho_share_paid, 0) = 1 OR a.id IN ($phPaid))";
                $params = array_merge($params, $paidIds);
            } else {
                $whereSql .= ' AND COALESCE(a.ho_share_paid, 0) = 1';
            }
        } elseif ($filterShare === 'unpaid') {
            if ($paidIds !== []) {
                $phPaid = implode(',', array_fill(0, count($paidIds), '?'));
                $whereSql .= " AND COALESCE(a.ho_share_paid, 0) = 0 AND a.id NOT IN ($phPaid)";
                $params = array_merge($params, $paidIds);
            } else {
                $whereSql .= ' AND COALESCE(a.ho_share_paid, 0) = 0';
            }
        }
        if ($filterGrade === 'pending') {
            $whereSql .= " AND NOT EXISTS (
                SELECT 1 FROM admission_abacus_marks am
                WHERE am.admission_id = a.id AND TRIM(COALESCE(am.grade, '')) <> ''
            )";
        }

        $countSql = "SELECT COUNT(*) FROM admissions a
            LEFT JOIN courses c ON c.course_name = a.course
            LEFT JOIN atc_centers atc ON atc.id = a.atc_id
            WHERE $whereSql";
        $cStmt = $pdo->prepare($countSql);
        $cStmt->execute($params);
        $pager = paginationMeta((int)$cStmt->fetchColumn(), $pagerParams);

        $sql = "
            SELECT
                a.id, a.atc_id, a.roll_no, a.registration_id,
                a.first_name, a.middle_name, a.last_name, a.gender,
                a.course, a.photo, COALESCE(a.ho_share_paid, 0) AS ho_share_paid,
                c.course_type,
                atc.name AS atc_name, atc.city AS atc_city, atc.atc_code
            FROM admissions a
            LEFT JOIN courses c ON c.course_name = a.course
            LEFT JOIN atc_centers atc ON atc.id = a.atc_id
            WHERE $whereSql
            ORDER BY atc.name ASC, a.first_name ASC, a.last_name ASC, a.id DESC
            LIMIT {$pager['per_page']} OFFSET {$pager['offset']}
        ";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $seen = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            if (!isStrictAbacusVedicAdmission($row['course_type'] ?? null, $row['course'] ?? null)) {
                continue;
            }
            $seen[$id] = true;
            $students[] = $row;
        }
    }
} catch (Exception $e) {
    $students = [];
}

$savedMarksMap = getAdmissionAbacusMarksMap($pdo, array_column($students, 'id'));
$rows = [];
foreach ($students as $s) {
    $sid = (int)$s['id'];
    $reg = trim((string)($s['registration_id'] ?? ''));
    if ($reg === '') {
        $reg = trim((string)($s['roll_no'] ?? ''));
    }
    $saved = $savedMarksMap[$sid] ?? null;
    $level = abacusVedicLevelFromCourseName($s['course'] ?? '');
    $photoUrl = adminAbacusPhotoUrl($s['photo'] ?? null);
    $sharePaid = isset($paidMap[$sid]);
    $complete = $saved !== null && ($saved['grade'] ?? '') !== '';
    $levelOk = $level !== '';
    $readyToPrint = $sharePaid && $complete && $levelOk;

    if ($filterReady && !$readyToPrint) {
        continue;
    }
    if (!$filterReady && $filterShare === 'paid' && !$sharePaid) {
        continue;
    }
    if (!$filterReady && $filterShare === 'unpaid' && $sharePaid) {
        continue;
    }
    if (!$filterReady && $filterGrade === 'saved' && !$complete) {
        continue;
    }
    if (!$filterReady && $filterGrade === 'pending' && $complete) {
        continue;
    }

    $name = studentDisplayNameFrom($s);
    $initials = '';
    foreach (preg_split('/\s+/', $name) ?: [] as $part) {
        if ($part !== '') {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }
        if (mb_strlen($initials) >= 2) {
            break;
        }
    }
    if ($initials === '') {
        $initials = '?';
    }
    $rows[] = [
        'id' => $sid,
        'atc_id' => (int)($s['atc_id'] ?? 0),
        'atc_name' => (string)($s['atc_name'] ?? ''),
        'atc_city' => (string)($s['atc_city'] ?? ''),
        'name' => $name,
        'initials' => $initials,
        'photo' => $photoUrl,
        'reg_id' => $reg,
        'course' => (string)($s['course'] ?? ''),
        'stream' => abacusVedicStreamLabel($s['course_type'] ?? null, $s['course'] ?? null),
        'level' => $level,
        'grade' => $saved['grade'] ?? '',
        'score' => $saved['score'] ?? null,
        'complete' => $complete,
        'level_ok' => $levelOk,
        'share_paid' => $sharePaid,
        'ready_to_print' => $readyToPrint,
    ];
}

$issuanceMap = getCertificateIssuanceMap($pdo, array_column($rows, 'id'));
foreach ($rows as &$r) {
    $iss = $issuanceMap[(int)$r['id']]['abacus'] ?? null;
    $life = (string)($iss['lifecycle_status'] ?? '');
    if ($life === '' && !empty($r['ready_to_print'])) {
        $life = 'print_ready';
    } elseif ($life === '' && !empty($r['complete'])) {
        $life = 'graded';
    }
    $r['lifecycle_status'] = $life;
    $r['lifecycle_label'] = certificateLifecycleLabel($life !== '' ? $life : null);
    $r['cert_no'] = ($iss && !str_starts_with((string)($iss['cert_no'] ?? ''), 'PENDING-'))
        ? trim((string)$iss['cert_no'])
        : '';
    $r['already_printed'] = certificateLifecycleRank($life) >= 3;
}
unset($r);

$savedCount = 0;
$paidCount = 0;
$readyCount = 0;
foreach ($rows as $r) {
    if (!empty($r['complete'])) {
        $savedCount++;
    }
    if (!empty($r['share_paid'])) {
        $paidCount++;
    }
    // Pack queue: print-ready and not yet printed/dispatched
    if (!empty($r['ready_to_print']) && empty($r['already_printed'])) {
        $readyCount++;
    }
}
$showPackBar = !$requireAtcOrSearch && $readyCount > 0 && $templateOk;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Abacus / Vedic Certificates — Admin | Gyanam India</title>
    <?php include __DIR__ . '/../includes/head_fonts.php'; ?>
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    <style>
        .av-page { width: 100%; max-width: none; }
        .av-hero {
            border-radius: 18px; padding: 1.25rem 1.35rem; margin-bottom: 1.1rem;
            background: linear-gradient(135deg, #0f172a 0%, #134e4a 55%, #0f766e 100%);
            color: #ffffff !important; box-shadow: 0 10px 28px rgba(15,23,42,.18);
        }
        .av-hero h3,
        .av-hero p,
        .av-hero strong {
            color: #ffffff !important;
        }
        .av-hero h3 { margin: 0 0 .4rem; font-size: 1.15rem; font-weight: 800; }
        .av-hero p { margin: 0; font-size: .88rem; line-height: 1.55; font-weight: 600; max-width: none; opacity: 1; }
        .av-kpi { display: grid; grid-template-columns: repeat(5, 1fr); gap: .85rem; margin-bottom: 1.1rem; }
        @media (max-width: 1100px) { .av-kpi { grid-template-columns: repeat(2, 1fr); } }
        .av-bulk {
            display: none; align-items: center; justify-content: space-between; gap: .85rem; flex-wrap: wrap;
            margin: 0 0 1rem; padding: .85rem 1rem; border-radius: 14px;
            background: #ecfdf5; border: 1px solid #a7f3d0;
        }
        .av-bulk.visible { display: flex; }
        .av-bulk strong { font-weight: 800; color: #065f46; }
        .av-bulk .av-btn { text-decoration: none; }
        .av-check { width: 18px; height: 18px; accent-color: #0f766e; }
        .av-row-head.has-check, .av-row.has-check { grid-template-columns: 34px 1.5fr .9fr .55fr .7fr .7fr .55fr .85fr 1.15fr; }
        .av-kpi article { background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 1rem 1.1rem; width: 100%; }
        .av-kpi strong { display: block; font-size: 1.45rem; font-weight: 800; color: #0f172a; }
        .av-kpi span { display: block; margin-top: .3rem; font-size: .68rem; font-weight: 750; letter-spacing: .05em; text-transform: uppercase; color: #64748b; }
        .av-flash { border-radius: 12px; padding: .8rem 1rem; margin-bottom: 1rem; font-weight: 700; font-size: .88rem; }
        .av-flash.ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
        .av-flash.err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .av-flash.warn { background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; }
        .av-filters {
            display: grid;
            grid-template-columns: repeat(6, minmax(120px, 1fr)) auto;
            gap: .75rem; align-items: end;
            background: #fff; border: 1px solid #e2e8f0; border-radius: 16px;
            padding: 1rem 1.15rem; margin-bottom: 1rem; width: 100%;
        }
        .av-filters label { display: block; font-size: .7rem; font-weight: 750; color: #64748b; margin-bottom: .3rem; text-transform: uppercase; letter-spacing: .04em; }
        .av-filters select, .av-filters input {
            width: 100%; height: 40px; border: 1.5px solid #e2e8f0; border-radius: 10px; padding: 0 .75rem; font-weight: 600;
        }
        .av-filters .av-go, .av-filters .av-reset {
            height: 40px; padding: 0 1rem; border-radius: 10px; font-weight: 800; cursor: pointer; border: none;
        }
        .av-filters .av-go { background: #0f766e; color: #fff; }
        .av-filters .av-reset { background: #fff; color: #334155; border: 1.5px solid #e2e8f0; text-decoration: none; display: inline-flex; align-items: center; }
        .av-filter-actions { display: flex; gap: .45rem; }
        .av-panel { background: #fff; border: 1px solid #e2e8f0; border-radius: 18px; overflow: hidden; width: 100%; }
        .av-panel-head {
            display: flex; justify-content: space-between; gap: 1rem; flex-wrap: wrap;
            padding: 1rem 1.15rem; border-bottom: 1px solid #f1f5f9; background: #f8fafc;
        }
        .av-panel-head h3 { margin: 0; font-size: 1rem; font-weight: 800; }
        .av-panel-head p { margin: .2rem 0 0; font-size: .78rem; color: #64748b; font-weight: 600; }
        .av-row-head, .av-row {
            display: grid;
            grid-template-columns: minmax(260px, 2fr) minmax(140px, 1.1fr) 80px 100px minmax(120px, .9fr) 90px 110px minmax(220px, 1.2fr);
            gap: .75rem; align-items: center; padding: .95rem 1.2rem; width: 100%;
        }
        .av-row-head {
            background: #f8fafc; font-size: .66rem; font-weight: 800; letter-spacing: .05em;
            text-transform: uppercase; color: #64748b; border-bottom: 1px solid #eef2f7;
        }
        .av-row { border-top: 1px solid #f1f5f9; }
        .av-row:hover { background: #f8fafc; }
        .av-stu { display: flex; gap: .75rem; align-items: center; min-width: 0; }
        .av-photo { width: 48px; height: 60px; border-radius: 9px; object-fit: cover; border: 1.5px solid #e2e8f0; background: #f1f5f9; }
        .av-photo-ph {
            width: 48px; height: 60px; border-radius: 9px; display: grid; place-items: center;
            background: #ccfbf1; color: #0f766e; font-weight: 800; border: 1.5px solid #99f6e4;
        }
        .av-name { font-weight: 800; color: #0f172a; font-size: .88rem; }
        .av-sub { margin-top: .15rem; font-size: .72rem; color: #64748b; font-weight: 600; line-height: 1.35; }
        .av-level {
            display: inline-flex; min-width: 44px; height: 30px; align-items: center; justify-content: center;
            padding: 0 .5rem; border-radius: 999px; background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; font-weight: 800;
        }
        .av-level.missing { background: #fff7ed; color: #c2410c; border-color: #fdba74; font-size: .68rem; }
        .av-field select, .av-field input {
            width: 100%; height: 36px; border: 1.5px solid #e2e8f0; border-radius: 9px; padding: 0 .5rem; font-weight: 700;
        }
        .av-badge { display: inline-flex; height: 26px; align-items: center; padding: 0 .55rem; border-radius: 999px; font-size: .68rem; font-weight: 800; }
        .av-badge.ok { background: #d1fae5; color: #065f46; }
        .av-badge.wait { background: #fef3c7; color: #92400e; }
        .av-badge.lock { background: #fee2e2; color: #991b1b; }
        .av-actions { display: flex; flex-wrap: wrap; gap: .35rem; }
        .av-btn {
            height: 32px; padding: 0 .7rem; border: none; border-radius: 8px;
            background: linear-gradient(135deg, #0f766e, #0d9488); color: #fff; font-weight: 800; font-size: .72rem;
            cursor: pointer; text-decoration: none; display: inline-flex; align-items: center;
        }
        .av-btn.ghost { background: #fff; color: #0f766e; border: 1.5px solid #99f6e4; }
        .av-btn:disabled { opacity: .4; cursor: not-allowed; }
        .av-empty { padding: 2.2rem 1rem; text-align: center; color: #64748b; font-weight: 600; }
        @media (max-width: 1200px) {
            .av-filters { grid-template-columns: 1fr 1fr; }
            .av-kpi { grid-template-columns: 1fr 1fr; }
            .av-row-head { display: none; }
            .av-row { grid-template-columns: 1fr 1fr; }
            .av-stu, .av-actions { grid-column: 1 / -1; }
        }
    </style>
</head>
<body>
<div class="dashboard-layout">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <main class="main-content">
        <header class="top-header">
            <div class="header-left">
                <button class="hamburger" id="hamburgerBtn" aria-label="Toggle sidebar">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                </button>
                <div class="header-greeting">
                    <h2>Abacus / Vedic Certificates</h2>
                    <p>Set grades and download certificates for dispatch</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div class="page-content">
            <div class="av-page">
                <div class="av-hero">
                    <h3>Print &amp; dispatch Abacus / Vedic certificates</h3>
                    <p>
                        ATC can save grades only after HO share is paid. You can set or correct grades here and download the landscape certificate for printing and dispatch.
                        Level is always taken from the course name. Place on the certificate is the ATC city.
                        Only Abacus and Vedic Maths course students are listed.
                    </p>
                </div>

                <div class="av-kpi">
                    <article><strong><?= count($rows) ?></strong><span>Students listed</span></article>
                    <article><strong><?= $paidCount ?></strong><span>Share paid</span></article>
                    <article><strong><?= $savedCount ?></strong><span>Grade saved</span></article>
                    <article><strong><?= $readyCount ?></strong><span>Ready to print</span></article>
                    <article><strong><?= count($rows) - $savedCount ?></strong><span>Grade pending</span></article>
                </div>

                <form class="av-filters" method="get" action="abacus_vedic_certificates.php">
                    <div>
                        <label for="atc_id">ATC</label>
                        <select name="atc_id" id="atc_id">
                            <option value="0">All ATCs</option>
                            <?php foreach ($atcs as $a): ?>
                                <option value="<?= (int)$a['id'] ?>" <?= $filterAtcId === (int)$a['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(($a['name'] ?? '') . (!empty($a['city']) ? ' · ' . $a['city'] : '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="stream">Stream</label>
                        <select name="stream" id="stream">
                            <option value="" <?= $filterStream === '' ? 'selected' : '' ?>>Abacus + Vedic</option>
                            <option value="abacus" <?= $filterStream === 'abacus' ? 'selected' : '' ?>>Abacus only</option>
                            <option value="vedic" <?= $filterStream === 'vedic' ? 'selected' : '' ?>>Vedic Maths only</option>
                        </select>
                    </div>
                    <div>
                        <label for="ready">Print queue</label>
                        <select name="ready" id="ready" onchange="document.getElementById('share').disabled=this.value==='1';document.getElementById('grade_status').disabled=this.value==='1';">
                            <option value="" <?= !$filterReady ? 'selected' : '' ?>>All students</option>
                            <option value="1" <?= $filterReady ? 'selected' : '' ?>>Ready to print</option>
                        </select>
                    </div>
                    <div>
                        <label for="share">HO share</label>
                        <select name="share" id="share" <?= $filterReady ? 'disabled' : '' ?>>
                            <option value="" <?= !$filterReady && $filterShare === '' ? 'selected' : '' ?>>All</option>
                            <option value="paid" <?= !$filterReady && $filterShare === 'paid' ? 'selected' : '' ?>>Share paid</option>
                            <option value="unpaid" <?= !$filterReady && $filterShare === 'unpaid' ? 'selected' : '' ?>>Share unpaid</option>
                        </select>
                    </div>
                    <div>
                        <label for="grade_status">Grade</label>
                        <select name="grade_status" id="grade_status" <?= $filterReady ? 'disabled' : '' ?>>
                            <option value="" <?= !$filterReady && $filterGrade === '' ? 'selected' : '' ?>>All</option>
                            <option value="saved" <?= !$filterReady && $filterGrade === 'saved' ? 'selected' : '' ?>>Grade saved</option>
                            <option value="pending" <?= !$filterReady && $filterGrade === 'pending' ? 'selected' : '' ?>>Grade pending</option>
                        </select>
                    </div>
                    <div>
                        <label for="q">Search</label>
                        <input type="search" name="q" id="q" value="<?= htmlspecialchars($filterQ) ?>" placeholder="Name, reg ID, course, ATC" autocomplete="off">
                    </div>
                    <div class="av-filter-actions">
                        <button type="submit" class="av-go">Apply</button>
                        <a class="av-reset" href="abacus_vedic_certificates.php">Reset</a>
                    </div>
                </form>

                <?php if (!$templateOk): ?>
                    <div class="av-flash warn">Certificate template missing under assets/templates/.</div>
                <?php endif; ?>
                <?php if ($flashOk !== ''): ?><div class="av-flash ok"><?= htmlspecialchars($flashOk) ?></div><?php endif; ?>
                <?php if ($flashErr !== ''): ?><div class="av-flash err"><?= htmlspecialchars($flashErr) ?></div><?php endif; ?>

                <?php if ($showPackBar): ?>
                <form id="avPackForm" class="av-bulk visible" method="post" action="generate_abacus_vedic_print_pack.php" target="_blank">
                    <?= csrfField() ?>
                    <div>
                        <strong id="avPackCount"><?= $readyCount ?> selected for pack</strong>
                        <span style="display:block;margin-top:.2rem;font-size:.78rem;color:#047857;font-weight:600">Share paid + grade saved · max 40 per pack</span>
                    </div>
                    <div style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center">
                        <label style="display:inline-flex;align-items:center;gap:.4rem;font-size:.82rem;font-weight:700;color:#065f46;cursor:pointer">
                            <input type="checkbox" class="av-check" id="avSelectAllReady" checked> Select all ready
                        </label>
                        <button type="submit" class="av-btn" name="preview" value="1">Preview pack</button>
                        <button type="submit" class="av-btn" style="background:#0f766e">Download print pack</button>
                        <?php if (!$filterReady): ?>
                        <a class="av-btn ghost" href="abacus_vedic_certificates.php?<?= htmlspecialchars(http_build_query(array_filter(['atc_id' => $filterAtcId ?: null, 'stream' => $filterStream ?: null, 'q' => $filterQ ?: null, 'ready' => '1']))) ?>">Show Ready to print only</a>
                        <?php endif; ?>
                    </div>
                </form>
                <?php endif; ?>

                <div class="av-panel">
                    <div class="av-panel-head">
                        <div>
                            <h3>Abacus &amp; Vedic Maths students</h3>
                            <p><?= $requireAtcOrSearch ? 'Select an ATC or search to load students' : ((int)($pager['total'] ?? 0) . ' match · showing page ' . (int)($pager['page'] ?? 1) . ($filterReady ? ' · Ready to print' : '')) ?></p>
                        </div>
                    </div>
                    <?php if ($requireAtcOrSearch): ?>
                        <div class="av-empty">Choose an ATC (recommended) or enter a search, then Apply — avoids loading every Abacus/Vedic student portal-wide.</div>
                    <?php elseif (empty($rows)): ?>
                        <div class="av-empty"><?= $filterReady ? 'No students are ready to print for these filters (need share paid + grade saved).' : 'No Abacus / Vedic Maths students found for these filters.' ?></div>
                    <?php else: ?>
                        <div class="av-row-head<?= $showPackBar ? ' has-check' : '' ?>">
                            <?php if ($showPackBar): ?><div></div><?php endif; ?>
                            <div>Student</div><div>ATC</div><div>Level</div><div>Share</div><div>Grade</div><div>Score</div><div>Status</div><div>Actions</div>
                        </div>
                        <div id="avScroll">
                        <?php foreach ($rows as $r): ?>
                            <div class="av-row<?= $showPackBar ? ' has-check' : '' ?>">
                                <?php if ($showPackBar): ?>
                                <div>
                                    <?php if (!empty($r['ready_to_print']) && empty($r['already_printed'])): ?>
                                        <input type="checkbox" class="av-check av-ready-cb" value="<?= (int)$r['id'] ?>" checked form="avPackForm" name="admission_ids[]">
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                                <div class="av-stu">
                                    <?php if ($r['photo'] !== ''): ?>
                                        <img class="av-photo" src="<?= htmlspecialchars($r['photo']) ?>" alt="">
                                    <?php else: ?>
                                        <div class="av-photo-ph"><?= htmlspecialchars($r['initials']) ?></div>
                                    <?php endif; ?>
                                    <div>
                                        <div class="av-name"><?= htmlspecialchars($r['name']) ?></div>
                                        <div class="av-sub"><?= htmlspecialchars($r['reg_id'] ?: ('#' . $r['id'])) ?> · <?= htmlspecialchars($r['stream']) ?><br><?= htmlspecialchars($r['course']) ?></div>
                                    </div>
                                </div>
                                <div class="av-sub" style="margin:0;color:#334155;font-weight:700">
                                    <?= htmlspecialchars($r['atc_name'] ?: '—') ?>
                                    <?php if ($r['atc_city'] !== ''): ?><br><span style="color:#64748b;font-weight:600"><?= htmlspecialchars($r['atc_city']) ?></span><?php endif; ?>
                                </div>
                                <div>
                                    <?php if ($r['level'] !== ''): ?>
                                        <span class="av-level"><?= htmlspecialchars($r['level']) ?></span>
                                    <?php else: ?>
                                        <span class="av-level missing">No level</span>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <?php if ($r['share_paid']): ?>
                                        <span class="av-badge ok">Paid</span>
                                    <?php else: ?>
                                        <span class="av-badge lock">Unpaid</span>
                                    <?php endif; ?>
                                </div>
                                <div class="av-field">
                                    <select form="av-<?= (int)$r['id'] ?>" name="grade" required <?= $r['level_ok'] ? '' : 'disabled' ?>>
                                        <option value="">Add grade</option>
                                        <?php foreach ($grades as $g): ?>
                                            <option value="<?= htmlspecialchars($g) ?>" <?= ($r['grade'] === $g) ? 'selected' : '' ?>><?= htmlspecialchars($g) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="av-field">
                                    <input form="av-<?= (int)$r['id'] ?>" type="number" name="score" min="0" max="100"
                                           placeholder="Opt." value="<?= $r['score'] !== null ? (int)$r['score'] : '' ?>"
                                           <?= $r['level_ok'] ? '' : 'disabled' ?>>
                                </div>
                                <div>
                                    <?php
                                    $life = (string)($r['lifecycle_status'] ?? '');
                                    if ($life === 'dispatched'): ?>
                                        <span class="av-badge ok">Dispatched<?= $r['cert_no'] !== '' ? ' · ' . htmlspecialchars($r['cert_no']) : '' ?></span>
                                    <?php elseif ($life === 'printed'): ?>
                                        <span class="av-badge ok">Printed<?= $r['cert_no'] !== '' ? ' · ' . htmlspecialchars($r['cert_no']) : '' ?></span>
                                    <?php elseif ($life === 'print_ready' || !empty($r['ready_to_print'])): ?>
                                        <span class="av-badge ok">Print-ready</span>
                                    <?php elseif ($life === 'graded' || $r['complete']): ?>
                                        <span class="av-badge wait">Graded</span>
                                    <?php else: ?>
                                        <span class="av-badge wait">Pending</span>
                                    <?php endif; ?>
                                </div>
                                <div class="av-actions">
                                    <form id="av-<?= (int)$r['id'] ?>" method="post">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="save_abacus_grade" value="1">
                                        <input type="hidden" name="admission_id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="atc_id" value="<?= (int)$filterAtcId ?>">
                                        <input type="hidden" name="stream" value="<?= htmlspecialchars($filterStream) ?>">
                                        <input type="hidden" name="share" value="<?= htmlspecialchars($filterReady ? '' : $filterShare) ?>">
                                        <input type="hidden" name="grade_status" value="<?= htmlspecialchars($filterReady ? '' : $filterGrade) ?>">
                                        <input type="hidden" name="ready" value="<?= $filterReady ? '1' : '' ?>">
                                        <input type="hidden" name="q" value="<?= htmlspecialchars($filterQ) ?>">
                                        <button type="submit" class="av-btn" <?= $r['level_ok'] ? '' : 'disabled' ?>>Save grade</button>
                                    </form>
                                    <?php if ($r['grade'] !== ''): ?>
                                    <form method="post" style="margin:0" onsubmit="return confirm('Clear grade and score for this student?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="clear_abacus_grade" value="1">
                                        <input type="hidden" name="admission_id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="atc_id" value="<?= (int)$filterAtcId ?>">
                                        <input type="hidden" name="stream" value="<?= htmlspecialchars($filterStream) ?>">
                                        <input type="hidden" name="share" value="<?= htmlspecialchars($filterReady ? '' : $filterShare) ?>">
                                        <input type="hidden" name="grade_status" value="<?= htmlspecialchars($filterReady ? '' : $filterGrade) ?>">
                                        <input type="hidden" name="ready" value="<?= $filterReady ? '1' : '' ?>">
                                        <input type="hidden" name="q" value="<?= htmlspecialchars($filterQ) ?>">
                                        <button type="submit" class="av-btn ghost" style="color:#be123c;border-color:#fecdd3;background:#fff1f2">Clear</button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if ($r['complete'] && $templateOk): ?>
                                        <a class="av-btn ghost" target="_blank" rel="noopener"
                                           href="../atc/generate_abacus_vedic_certificate.php?admission_id=<?= (int)$r['id'] ?>&preview=1">Preview</a>
                                        <a class="av-btn" target="_blank" rel="noopener"
                                           href="../atc/generate_abacus_vedic_certificate.php?admission_id=<?= (int)$r['id'] ?>">Download</a>
                                    <?php else: ?>
                                        <button type="button" class="av-btn ghost" disabled>Preview</button>
                                        <button type="button" class="av-btn" disabled>Download</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        </div>
                        <?= renderPagination($pager, 'students') ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </main>
</div>
<script src="../assets/js/dashboard.js"></script>
<?php if ($showPackBar): ?>
<script>
(function () {
    var form = document.getElementById('avPackForm');
    var selectAll = document.getElementById('avSelectAllReady');
    var countEl = document.getElementById('avPackCount');
    if (!form) return;

    function readyBoxes() {
        return Array.prototype.slice.call(document.querySelectorAll('.av-ready-cb'));
    }
    function syncCount() {
        var boxes = readyBoxes();
        var n = boxes.filter(function (c) { return c.checked; }).length;
        if (countEl) countEl.textContent = n + ' selected for pack';
        if (selectAll) selectAll.checked = boxes.length > 0 && n === boxes.length;
    }
    if (selectAll) {
        selectAll.addEventListener('change', function () {
            readyBoxes().forEach(function (c) { c.checked = selectAll.checked; });
            syncCount();
        });
    }
    readyBoxes().forEach(function (c) {
        c.addEventListener('change', syncCount);
    });
    form.addEventListener('submit', function (e) {
        var n = readyBoxes().filter(function (c) { return c.checked; }).length;
        if (n < 1) {
            e.preventDefault();
            alert('Select at least one ready student for the print pack.');
            return;
        }
        if (n > 40) {
            e.preventDefault();
            alert('Print pack is limited to 40 certificates. Uncheck some students.');
        }
    });
    syncCount();
})();
</script>
<?php endif; ?>
</body>
</html>
