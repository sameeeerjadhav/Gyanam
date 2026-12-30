<?php
/**
 * Gyanam Portal — Admin: Print Certificates
 * Lists students who are eligible for an exam certificate (passed).
 * Certificate and marksheet print together via admin/generate_course_print_pack.php
 * (GIIT for IT courses, Gyanam Abacus for Abacus/Vedic Maths).
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';
if (file_exists(__DIR__ . '/../includes/exam_integration.php')) {
    require_once __DIR__ . '/../includes/exam_integration.php';
}

requireLogin(['Admin']);

$certPageTitle    = $certPageTitle    ?? 'Print Certificates';
$certPageSubtitle = $certPageSubtitle ?? 'Generate & print exam certificates for passed students';
$certPageSelf     = $certPageSelf     ?? 'print_certificates.php';

$pdo      = getDBConnection();
$userName = sanitize(getUserName());
$userId   = (int)($_SESSION['user_id'] ?? 0);

ensureAdmissionAtcMarksSchema($pdo);

$flashOk = '';
$flashErr = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_atc_marks'])) {
    $admissionId = (int)($_POST['admission_id'] ?? 0);
    $returnQs = trim((string)($_POST['return_qs'] ?? ''));
    if (!requireValidCsrf('bool')) {
        $flashErr = 'Invalid or expired security token. Please refresh and try again.';
    } elseif ($admissionId <= 0) {
        $flashErr = 'Invalid student.';
    } else {
        $pdo->prepare("DELETE FROM admission_atc_marks WHERE admission_id = ?")->execute([$admissionId]);
        $flashOk = 'ATC /60 marks cleared.';
    }
    $_SESSION['print_cert_flash'] = ['ok' => $flashOk, 'err' => $flashErr];
    header('Location: ' . $certPageSelf . ($returnQs !== '' ? ('?' . ltrim($returnQs, '?')) : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_atc_marks'])) {
    $admissionId = (int)($_POST['admission_id'] ?? 0);
    $marks = (int)($_POST['atc_marks'] ?? -1);
    $returnQs = trim((string)($_POST['return_qs'] ?? ''));
    if (!requireValidCsrf('bool')) {
        $flashErr = 'Invalid or expired security token. Please refresh and try again.';
    } elseif ($admissionId <= 0) {
        $flashErr = 'Invalid student.';
    } elseif ($marks < 0 || $marks > 60) {
        $flashErr = 'ATC marks must be between 0 and 60.';
    } else {
        $chk = $pdo->prepare("
            SELECT a.id, a.atc_id, a.course, c.course_type
            FROM admissions a
            LEFT JOIN courses c ON c.course_name = a.course AND c.status = 'Active'
            WHERE a.id = ?
            LIMIT 1
        ");
        $chk->execute([$admissionId]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $flashErr = 'Student not found.';
        } elseif (!isGiitItCourse($row['course_type'] ?? null, $row['course'] ?? null)) {
            $flashErr = 'ATC /60 marks apply only to IT courses.';
        } elseif (upsertAdmissionAtcMarks($pdo, $admissionId, $marks, (int)($row['atc_id'] ?? 0) ?: null, $userId, 'Admin')) {
            $flashOk = 'ATC marks saved.';
        } else {
            $flashErr = 'Could not save ATC marks.';
        }
    }
    // Keep flash via session briefly
    if ($flashOk !== '' || $flashErr !== '') {
        $_SESSION['print_cert_flash'] = ['ok' => $flashOk, 'err' => $flashErr];
        $redir = $certPageSelf . ($returnQs !== '' ? ('?' . ltrim($returnQs, '?')) : '');
        header('Location: ' . $redir);
        exit;
    }
}
if (!empty($_SESSION['print_cert_flash'])) {
    $flashOk = (string)($_SESSION['print_cert_flash']['ok'] ?? '');
    $flashErr = (string)($_SESSION['print_cert_flash']['err'] ?? '');
    unset($_SESSION['print_cert_flash']);
}

// ── Load filter options ───────────────────────────────────────────────────────
$dlcList = $pdo->query("SELECT id, name FROM dlc_offices WHERE status='Active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$atcList = $pdo->query("SELECT id, name, dlc_id, atc_code, center_type FROM atc_centers WHERE status='Active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$centerTypes = [];
foreach ($atcList as $ac) {
    $ctVal = trim((string)($ac['center_type'] ?? ''));
    if ($ctVal !== '') {
        $centerTypes[$ctVal] = $ctVal;
    }
}
natcasesort($centerTypes);
$centerTypes = array_values($centerTypes);
$courseList = [];
$courseTypes = [];
$courseTypeMap = [];
$normalizeCourseKey = static function (string $name): string {
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
};
try {
    $courseList = $pdo->query("SELECT DISTINCT course FROM admissions WHERE course IS NOT NULL AND course != '' ORDER BY course")->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {}
try {
    $ctRows = $pdo->query("SELECT course_name, course_type, status FROM courses WHERE course_type IS NOT NULL AND TRIM(course_type) != '' ORDER BY (status = 'Active') DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($ctRows as $cr) {
        $cn = trim((string)($cr['course_name'] ?? ''));
        $ct = trim((string)($cr['course_type'] ?? ''));
        if ($cn !== '' && $ct !== '') {
            $k = $normalizeCourseKey($cn);
            if (!isset($courseTypeMap[$k])) {
                $courseTypeMap[$k] = $ct;
            }
            if (($cr['status'] ?? '') === 'Active') {
                $courseTypes[$ct] = $ct;
            }
        }
    }
} catch (Exception $e) {}
// Infer missing course_type for admission courses (e.g. Typing/Abacus/Vedic name mismatch)
foreach ($courseList as $cnRaw) {
    $cn = trim((string)$cnRaw);
    if ($cn === '') {
        continue;
    }
    $k = $normalizeCourseKey($cn);
    if (!isset($courseTypeMap[$k])) {
        if (isTypingCourse(null, $cn)) {
            $courseTypeMap[$k] = 'Typing';
            $courseTypes['Typing'] = 'Typing';
        } elseif (preg_match('/\babacus\b/i', $cn)) {
            $courseTypeMap[$k] = 'Abacus';
            $courseTypes['Abacus'] = 'Abacus';
        } elseif (preg_match('/\bvedic\b/i', $cn)) {
            $courseTypeMap[$k] = 'Vedic Maths';
            $courseTypes['Vedic Maths'] = 'Vedic Maths';
        }
    }
}
natcasesort($courseTypes);
$courseTypes = array_values($courseTypes);

// ── Filters ───────────────────────────────────────────────────────────────────
$filterDlc        = isset($_GET['dlc_id'])    && $_GET['dlc_id']    !== '' ? (int)$_GET['dlc_id']    : 0;
$filterCenterType = trim((string)($_GET['center_type'] ?? ''));
$filterAtc        = isset($_GET['atc_id'])    && $_GET['atc_id']    !== '' ? (int)$_GET['atc_id']    : 0;
$filterCourseType = trim((string)($_GET['course_type'] ?? ''));
$filterCourse     = trim($_GET['course']  ?? '');
$filterSearch     = trim($_GET['search']  ?? '');
$filterMode       = trim($_GET['filter']  ?? ''); // print_pending = passed / pending print only

// ── Exam pass index: centre-scoped when ATC selected; otherwise cached full index ─
$passedIdentifiers = [];
$integrationReady  = function_exists('examIntegrationReady') && examIntegrationReady();
$requireScopeHint  = false; // Always show all active students by default (paginated 50/page)
if ($integrationReady) {
    if ($filterAtc > 0 && function_exists('buildExamPassIndexForCentre')) {
        $atcCodeRow = '';
        $atcNameRow = '';
        foreach ($atcList as $ac) {
            if ((int)$ac['id'] === $filterAtc) {
                $atcCodeRow = trim((string)($ac['atc_code'] ?? ''));
                $atcNameRow = trim((string)($ac['name'] ?? ''));
                break;
            }
        }
        $passedIdentifiers = buildExamPassIndexForCentre($atcCodeRow, $atcNameRow);
    } elseif (function_exists('fetchAllExamResultsComplete')) {
        $res = fetchAllExamResultsComplete();
        if ($res['success'] && isset($res['data']['submissions'])) {
            $passedIdentifiers = buildExamPassIndex($res['data']['submissions']);
        }
    }
}

// ── Fetch students (all active students by default, paginated 50/page) ────────
$courseTypeExpr = "(SELECT c2.course_type FROM courses c2 WHERE LOWER(TRIM(c2.course_name)) = LOWER(TRIM(a.course)) ORDER BY (c2.status = 'Active') DESC, c2.id DESC LIMIT 1)";
$where  = ["a.status = 'Active'"];
$params = [];
$pagerParams = paginationParams(50);
$pager = paginationMeta(0, $pagerParams);
$students = [];

if ($filterAtc) {
    $where[] = 'a.atc_id = ?'; $params[] = $filterAtc;
} elseif ($filterDlc) {
    $where[] = 'atc.dlc_id = ?'; $params[] = $filterDlc;
}
if ($filterCenterType !== '') {
    $where[] = "LOWER(TRIM(COALESCE(atc.center_type, ''))) = LOWER(TRIM(?))";
    $params[] = $filterCenterType;
}
if ($filterCourseType !== '') {
    $ctLower = strtolower($filterCourseType);
    if (str_contains($ctLower, 'typing')) {
        $where[] = "(LOWER(COALESCE($courseTypeExpr, '')) LIKE '%typing%' OR LOWER(COALESCE(a.course, '')) LIKE '%typing%')";
    } elseif ($ctLower === 'abacus') {
        $where[] = "(LOWER(COALESCE($courseTypeExpr, '')) = 'abacus' OR LOWER(COALESCE(a.course, '')) LIKE '%abacus%')";
    } elseif (str_contains($ctLower, 'vedic')) {
        $where[] = "(LOWER(COALESCE($courseTypeExpr, '')) LIKE '%vedic%' OR LOWER(COALESCE(a.course, '')) LIKE '%vedic%')";
    } elseif ($ctLower === 'it') {
        $where[] = "(UPPER(TRIM(COALESCE($courseTypeExpr, ''))) = 'IT' AND LOWER(COALESCE(a.course, '')) NOT LIKE '%typing%')";
    } else {
        $where[] = "LOWER(TRIM(COALESCE($courseTypeExpr, ''))) = LOWER(TRIM(?))";
        $params[] = $filterCourseType;
    }
}
if ($filterCourse !== '') {
    $where[] = 'LOWER(TRIM(a.course)) = LOWER(TRIM(?))';
    $params[] = $filterCourse;
}
if ($filterSearch !== '') {
    $where[] = "(CONCAT(a.first_name,' ',COALESCE(a.middle_name,''),' ',a.last_name) LIKE ? OR a.roll_no LIKE ? OR a.registration_id LIKE ?)";
    $s = "%$filterSearch%"; $params = array_merge($params, [$s, $s, $s]);
}

try {
    $whereSql = implode(' AND ', $where);
    $countSql = "SELECT COUNT(*) FROM admissions a
        LEFT JOIN atc_centers atc ON atc.id = a.atc_id
        WHERE $whereSql";
    $cStmt = $pdo->prepare($countSql);
    $cStmt->execute($params);
    $pager = paginationMeta((int)$cStmt->fetchColumn(), $pagerParams);

    $sql = "SELECT a.id, a.roll_no, a.registration_id,
                   CONCAT(a.first_name,' ',COALESCE(NULLIF(TRIM(a.middle_name),''),''),' ',a.last_name) AS student_name,
                   a.course, a.admission_date, a.photo, a.atc_id,
                   $courseTypeExpr AS course_type,
                   atc.name AS atc_name, atc.atc_code,
                   dlc.name AS dlc_name
            FROM admissions a
            LEFT JOIN atc_centers atc ON atc.id = a.atc_id
            LEFT JOIN dlc_offices dlc ON dlc.id = atc.dlc_id
            WHERE $whereSql
            ORDER BY a.admission_date DESC, student_name ASC
            LIMIT {$pager['per_page']} OFFSET {$pager['offset']}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $students = [];
}

$marksMap = getAdmissionAtcMarksMap($pdo, array_column($students, 'id'));
$typingMap = getAdmissionTypingMarksMap($pdo, array_column($students, 'id'));

// Tag each student with pass status + score/date + IT / Typing composition
foreach ($students as &$s) {
    $regId = $s['registration_id'] ?: ('GYANAM' . $s['id']);
    $passData = $passedIdentifiers[$regId] ?? null;
    $s['exam_passed']  = $passData !== null;
    $s['exam_score']   = $passData['score']   ?? 0;
    $s['exam_date']    = $passData['exam_date'] ?? date('Y-m-d');
    $s['exam_title']   = $passData['exam_title'] ?? '';
    $s['exam_40']      = isset($passData['exam_40']) ? (int)$passData['exam_40'] : null;
    $s['is_it']        = isGiitItCourse($s['course_type'] ?? null, $s['course'] ?? null);
    $s['is_typing']    = isTypingCourse($s['course_type'] ?? null, $s['course'] ?? null);
    $admId = (int)$s['id'];
    $s['atc_marks'] = array_key_exists($admId, $marksMap) ? (int)$marksMap[$admId]['atc_marks'] : null;
    $s['typing_total'] = null;
    if ($s['is_typing']) {
        $t = $typingMap[$admId] ?? null;
        if ($t !== null) {
            $s['typing_total'] = (int)$t['total'];
            $s['total_marks'] = (int)$t['total'];
            $s['grade'] = $t['grade'];
            $s['print_ready'] = $t['grade'] !== 'Fail' && (int)$t['total'] >= 40;
        } else {
            $s['total_marks'] = null;
            $s['grade'] = '';
            $s['print_ready'] = false;
        }
        $s['it_complete'] = false;
    } elseif ($s['is_it']) {
        $composed = composeItCertificateScores($passData, $s['atc_marks']);
        $s['exam_40'] = $composed['exam_40'];
        $s['total_marks'] = $composed['total'];
        $s['grade'] = $composed['grade'];
        $s['it_complete'] = $composed['complete'];
        $s['print_ready'] = !empty($s['exam_passed']) && $composed['complete'] && $composed['grade'] !== 'Fail';
    } else {
        $s['total_marks'] = $s['exam_passed'] ? (int)$s['exam_score'] : null;
        $s['grade'] = $s['exam_passed'] ? courseExamGradeFromScore((int)$s['exam_score']) : '';
        $s['it_complete'] = false;
        $s['print_ready'] = !empty($s['exam_passed']);
    }
}
unset($s);

// Shared issuance lifecycle map (Graded → print-ready → printed → dispatched)
$pageIds = array_values(array_filter(array_map(static fn($s) => (int)$s['id'], $students)));
$issuanceMap = getCertificateIssuanceMap($pdo, $pageIds);

foreach ($students as &$s) {
    $aid = (int)$s['id'];
    $brandKey = !empty($s['is_it']) || !empty($s['is_typing']) ? 'it' : 'it';
    $iss = $issuanceMap[$aid][$brandKey] ?? ($issuanceMap[$aid]['abacus'] ?? null);
    $status = $iss['lifecycle_status'] ?? '';
    if ($status === '' && !empty($s['print_ready'])) {
        $status = 'print_ready';
    } elseif ($status === '' && !empty($s['exam_passed'])) {
        $status = 'graded';
    }
    $s['lifecycle_status'] = $status;
    $s['lifecycle_label'] = certificateLifecycleLabel($status !== '' ? $status : null);
    $s['cert_no'] = ($iss && !str_starts_with((string)($iss['cert_no'] ?? ''), 'PENDING-'))
        ? trim((string)$iss['cert_no'])
        : '';
    $rank = certificateLifecycleRank($status);
    $s['cert_issued'] = $rank >= 3; // printed or dispatched
    $s['cert_dispatched'] = $rank >= 4;
}
unset($s);

if ($filterMode === 'print_pending') {
    // Print-ready and not yet printed/dispatched
    $students = array_values(array_filter($students, function ($s) use ($integrationReady) {
        if (!empty($s['cert_issued'])) {
            return false;
        }
        if ($integrationReady) {
            return !empty($s['print_ready']);
        }
        return true;
    }));
}

$totalStudents = $requireScopeHint ? 0 : (int)($pager['total'] ?? count($students));
$passedCount   = count(array_filter($students, fn($s) => $s['exam_passed']));
$printReadyCount = count(array_filter($students, fn($s) => !empty($s['print_ready'])));
$returnQs = http_build_query(array_filter([
    'dlc_id' => $filterDlc ?: null,
    'center_type' => $filterCenterType !== '' ? $filterCenterType : null,
    'atc_id' => $filterAtc ?: null,
    'course_type' => $filterCourseType !== '' ? $filterCourseType : null,
    'course' => $filterCourse !== '' ? $filterCourse : null,
    'search' => $filterSearch !== '' ? $filterSearch : null,
    'filter' => $filterMode !== '' ? $filterMode : null,
    'page' => (($pager['page'] ?? 1) > 1) ? $pager['page'] : null,
]));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/head_fonts.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($certPageTitle) ?> — Admin | Gyanam India Educational Services</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../assets/css/global.css">
<link rel="stylesheet" href="../assets/css/dashboard.css">
<link rel="stylesheet" href="../assets/css/management.css">
<link rel="stylesheet" href="../assets/css/notifications.css">
<style>
:root { --font:'Sora',sans-serif; --mono:'JetBrains Mono',monospace; }

/* Stats */
.cert-stats { display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:1rem;margin-bottom:1.5rem }
.cert-stat {
    position:relative;overflow:hidden;
    background:#fff;border:1.5px solid #e5e7eb;border-radius:16px;
    padding:1.2rem 1.4rem;display:flex;align-items:center;gap:1rem;
    box-shadow:0 2px 10px rgba(15,23,42,.03);
    transition:transform .18s ease, box-shadow .18s ease, border-color .18s ease;
}
.cert-stat:hover { transform:translateY(-2px);box-shadow:0 8px 24px rgba(15,23,42,.07) }
.cert-stat::before { content:'';position:absolute;top:0;left:0;width:4px;height:100% }
.cert-stat.stat-blue::before  { background:linear-gradient(180deg,#4361ee,#3730a3) }
.cert-stat.stat-green::before { background:linear-gradient(180deg,#10b981,#059669) }
.cert-stat.stat-amber::before { background:linear-gradient(180deg,#f59e0b,#d97706) }
.cstat-icon { width:48px;height:48px;border-radius:13px;display:flex;align-items:center;justify-content:center;flex-shrink:0 }
.cstat-icon svg { width:22px;height:22px }
.cstat-icon.blue   { background:#eef2ff;color:#4361ee }
.cstat-icon.green  { background:#ecfdf5;color:#059669 }
.cstat-icon.amber  { background:#fffbeb;color:#d97706 }
.cstat-body { min-width:0 }
.cstat-lbl { font-size:.7rem;font-weight:800;color:#64748b;text-transform:uppercase;letter-spacing:.05em;white-space:nowrap }
.cstat-val { font-size:1.75rem;font-weight:800;color:#0f172a;line-height:1.1;margin-top:.22rem;font-variant-numeric:tabular-nums }
.cstat-sub { font-size:.73rem;font-weight:600;color:#94a3b8;margin-top:.2rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis }
@media (max-width:768px) { .cert-stats { grid-template-columns:1fr !important } }

/* Collapsible filter panel — clean toggle bar + balanced 2x3 grid */
.cert-filters-card { margin-bottom:1.25rem;background:#fff;border-radius:16px;border:1.5px solid #e5e7eb;box-shadow:0 2px 10px rgba(15,23,42,.03);overflow:hidden }
.cf-head { display:flex;align-items:center;justify-content:space-between;gap:.75rem;padding:.85rem 1.2rem }
.cf-toggle { flex:1;min-width:0;display:flex;align-items:center;justify-content:space-between;gap:.75rem;padding:0;background:transparent;border:none;cursor:pointer;font-family:var(--font);text-align:left;color:#0f172a }
.cf-toggle-left { display:flex;align-items:center;gap:.6rem;min-width:0;flex-wrap:wrap }
.cf-toggle-icon { width:34px;height:34px;border-radius:9px;background:#eef2ff;color:#4361ee;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0 }
.cf-toggle-icon svg { width:16px;height:16px }
.cf-toggle-title { font-size:.9rem;font-weight:800;color:#0f172a;letter-spacing:-.01em }
.cf-badge { display:inline-flex;align-items:center;padding:.18rem .58rem;border-radius:999px;background:#eef2ff;color:#3730a3;border:1px solid #c7d2fe;font-size:.7rem;font-weight:800;white-space:nowrap }
.cf-hint { font-size:.76rem;font-weight:600;color:#94a3b8;white-space:nowrap;overflow:hidden;text-overflow:ellipsis }
.cf-chevron { width:18px;height:18px;color:#64748b;flex-shrink:0;transition:transform .2s ease }
.cert-filters-card.is-open .cf-chevron { transform:rotate(180deg) }
.cf-head-clear { height:34px;padding:0 .85rem;background:#f8fafc;color:#475569;border:1.5px solid #e2e8f0;border-radius:8px;font-weight:700;font-size:.76rem;text-decoration:none;display:inline-flex;align-items:center;font-family:var(--font);white-space:nowrap;flex-shrink:0 }
.cf-head-clear:hover { background:#e2e8f0;color:#0f172a }
.cert-filters { display:none;flex-direction:column;gap:.95rem;padding:1.1rem 1.2rem 1.2rem;border-top:1px solid #f1f5f9;background:#fcfdff }
.cert-filters-card.is-open .cert-filters { display:flex }
.cf-row { display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.85rem;align-items:end }
.cf-grp { display:flex;flex-direction:column;gap:.35rem;min-width:0 }
.cf-grp label { font-size:.69rem;font-weight:800;color:#64748b;text-transform:uppercase;letter-spacing:.045em;line-height:1 }
.cf-grp select,.cf-grp input { width:100%;min-width:0;height:40px;padding:0 .78rem;border:1.5px solid #e2e8f0;border-radius:9px;font-family:var(--font);font-size:.84rem;color:#0f172a;outline:none;background:#fff;box-sizing:border-box;transition:border-color .18s,box-shadow .18s }
.cf-grp select:focus,.cf-grp input:focus { border-color:#6366f1;box-shadow:0 0 0 3px rgba(99,102,241,.12) }
.cf-actions { display:flex;gap:.55rem;align-items:center;justify-content:flex-end;padding-top:.2rem;border-top:1px dashed #e5e7eb }
.btn-apply { height:38px;padding:0 1.35rem;background:linear-gradient(135deg,#6366f1,#4f46e5);color:#fff;border:none;border-radius:9px;font-weight:700;font-size:.83rem;cursor:pointer;font-family:var(--font);white-space:nowrap;transition:opacity .18s,transform .15s }
.btn-apply:hover { opacity:.94;transform:translateY(-1px) }
.btn-clr { height:38px;padding:0 1rem;background:#f8fafc;color:#475569;border:1.5px solid #e2e8f0;border-radius:9px;font-weight:700;font-size:.83rem;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;font-family:var(--font);white-space:nowrap }
.btn-clr:hover { background:#e2e8f0;color:#0f172a }
@media (max-width:960px) {
    .cf-row { grid-template-columns:1fr 1fr }
}
@media (max-width:600px) {
    .cf-row { grid-template-columns:1fr }
    .cf-actions { justify-content:stretch }
    .cf-actions .btn-apply, .cf-actions .btn-clr { flex:1;justify-content:center }
    .cf-hint { display:none }
}

/* Info bar */
.info-bar { display:flex;align-items:center;justify-content:space-between;margin-bottom:.85rem;flex-wrap:wrap;gap:.5rem }
.info-bar-left { font-size:.82rem;font-weight:700;color:var(--text-secondary,#6b7280) }
.info-notice { font-size:.75rem;background:#fef9ec;border:1px solid #fde68a;color:#92400e;padding:.35rem .8rem;border-radius:8px;font-weight:600 }

/* Table */
.cert-table-wrap { background:#fff;border:1.5px solid var(--border-color);border-radius:14px;overflow:hidden }
.cert-table { width:100%;border-collapse:collapse;font-size:.84rem }
.cert-table thead { background:#fafbfc }
.cert-table th { padding:.8rem 1rem;text-align:left;font-size:.68rem;font-weight:800;color:var(--text-secondary,#6b7280);text-transform:uppercase;letter-spacing:.07em;border-bottom:1px solid var(--border-color);white-space:nowrap }
.cert-table tbody tr { border-bottom:1px solid #f3f4f6;transition:background .12s }
.cert-table tbody tr:hover { background:#f8faff }
.cert-table tbody tr:last-child { border-bottom:none }
.cert-table td { padding:.85rem 1rem;vertical-align:middle }

/* Student cell */
.stu-cell { display:flex;align-items:center;gap:.75rem }
.stu-av { width:38px;height:38px;border-radius:9px;object-fit:cover;flex-shrink:0;border:1.5px solid var(--border-color) }
.stu-av-ph { width:38px;height:38px;border-radius:9px;flex-shrink:0;display:flex;align-items:center;justify-content:center;font-weight:900;font-size:.9rem;color:#fff;background:linear-gradient(135deg,#6366f1,#8b5cf6) }
.stu-name { font-weight:800;font-size:.88rem;color:#111 }
.stu-id { font-size:.7rem;font-family:var(--mono);color:#9ca3af;margin-top:2px }

/* Badges */
.course-tag { display:inline-block;padding:.2rem .6rem;background:#f0f4ff;color:#4361ee;border:1px solid #c7d2fe;border-radius:6px;font-size:.73rem;font-weight:700 }
.atc-tag { display:inline-block;font-size:.72rem;font-weight:700;color:#6b7280 }

.status-badge { display:inline-flex;align-items:center;gap:.3rem;padding:.28rem .7rem;border-radius:999px;font-size:.72rem;font-weight:800;white-space:nowrap }
.status-dot { width:6px;height:6px;border-radius:50% }
.badge-pass   { background:#d1fae5;color:#065f46;border:1px solid #6ee7b7 }
.badge-pass   .status-dot { background:#10b981 }
.badge-pending { background:#fef3c7;color:#92400e;border:1px solid #fde68a }
.badge-pending .status-dot { background:#f59e0b }
.badge-none   { background:#f3f4f6;color:#6b7280;border:1px solid #e5e7eb }
.badge-none   .status-dot { background:#d1d5db }

/* Print button */
.btn-cert { display:inline-flex;align-items:center;gap:.3rem;padding:.42rem .9rem;border-radius:8px;border:1.5px solid #a7f3d0;background:#ecfdf5;color:#065f46;font-size:.78rem;font-weight:800;text-decoration:none;transition:all .15s;white-space:nowrap }
.btn-cert:hover { background:#d1fae5;transform:translateY(-1px);box-shadow:0 2px 8px rgba(16,185,129,.2) }
.btn-marks { display:inline-flex;align-items:center;gap:.3rem;padding:.42rem .9rem;border-radius:8px;border:1.5px solid #bfdbfe;background:#eff6ff;color:#1d4ed8;font-size:.78rem;font-weight:800;text-decoration:none;transition:all .15s;white-space:nowrap }
.btn-marks:hover { background:#dbeafe;transform:translateY(-1px);box-shadow:0 2px 8px rgba(37,99,235,.2) }
.btn-cert-disabled { display:inline-flex;align-items:center;gap:.3rem;padding:.42rem .9rem;border-radius:8px;border:1.5px solid #e5e7eb;background:#f9fafb;color:#9ca3af;font-size:.78rem;font-weight:800;cursor:not-allowed;white-space:nowrap }
.cert-actions { display:flex;flex-direction:column;align-items:center;gap:.35rem }
.im-inline { display:flex;align-items:center;gap:.35rem;flex-wrap:wrap }
.im-inline input { width:64px;height:32px;border:1.5px solid #e2e8f0;border-radius:7px;padding:0 .4rem;font-weight:700;text-align:center;font-size:.8rem }
.im-inline button { height:32px;padding:0 .65rem;border:none;border-radius:7px;background:#059669;color:#fff;font-weight:800;font-size:.72rem;cursor:pointer }
.flash-ok { background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;border-radius:10px;padding:.7rem 1rem;margin-bottom:1rem;font-weight:700 }
.flash-err { background:#fef2f2;border:1px solid #fecaca;color:#991b1b;border-radius:10px;padding:.7rem 1rem;margin-bottom:1rem;font-weight:700 }
.marks-cell { font-size:.8rem;font-weight:700;white-space:nowrap }

/* Empty */
.empty-state { text-align:center;padding:4rem 2rem }
.empty-state svg { width:52px;height:52px;stroke:#d1d5db;display:block;margin:0 auto 1rem }
.empty-title { font-size:1rem;font-weight:800;color:#6b7280;margin-bottom:.3rem }
.empty-sub { font-size:.82rem;color:#9ca3af }

@media (max-width:768px) {
    .cert-filters { flex-direction:column;align-items:stretch }
    .cert-stats { grid-template-columns:1fr 1fr }
}
</style>
</head>
<body>
<div class="dashboard-layout">
<?php include __DIR__ . '/sidebar.php'; ?>

<main class="main-content">
    <header class="top-header">
        <div class="header-left">
            <button class="hamburger" id="hamburgerBtn">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
            </button>
            <div class="header-greeting">
                <h2><?= htmlspecialchars($certPageTitle) ?></h2>
                <p><?= htmlspecialchars($certPageSubtitle) ?></p>
            </div>
        </div>
        <div class="header-right">
            <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
            <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
        </div>
    </header>

    <div class="page-content">

        <!-- Stats -->
        <div class="cert-stats">
            <div class="cert-stat stat-blue">
                <div class="cstat-icon blue">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                </div>
                <div class="cstat-body">
                    <div class="cstat-lbl">Students Listed</div>
                    <div class="cstat-val"><?= $totalStudents ?></div>
                    <div class="cstat-sub">Matching current filters</div>
                </div>
            </div>
            <div class="cert-stat stat-green">
                <div class="cstat-icon green">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="20 6 9 17 4 12"/></svg>
                </div>
                <div class="cstat-body">
                    <div class="cstat-lbl">Exam Passed</div>
                    <div class="cstat-val"><?= $passedCount ?></div>
                    <div class="cstat-sub">On this page</div>
                </div>
            </div>
            <div class="cert-stat stat-amber">
                <div class="cstat-icon amber">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><polyline points="9 15 11 17 15 13"/></svg>
                </div>
                <div class="cstat-body">
                    <div class="cstat-lbl">Print Ready</div>
                    <div class="cstat-val"><?= $printReadyCount ?></div>
                    <div class="cstat-sub">Ready for certificate pack</div>
                </div>
            </div>
        </div>

        <?php if ($flashOk !== ''): ?><div class="flash-ok"><?= htmlspecialchars($flashOk) ?></div><?php endif; ?>
        <?php if ($flashErr !== ''): ?><div class="flash-err"><?= htmlspecialchars($flashErr) ?></div><?php endif; ?>

        <div class="info-bar" style="margin-bottom:1rem">
            <span class="info-notice" style="background:#eff6ff;border-color:#bfdbfe;color:#1e3a8a">
                IT courses: Exam /40 + ATC /60 = Total /100. Enter or edit ATC marks below before printing.
            </span>
        </div>

        <!-- Collapsible Filters -->
        <?php
        $activeFilterCount = 0;
        if ($filterDlc) $activeFilterCount++;
        if ($filterCenterType !== '') $activeFilterCount++;
        if ($filterAtc) $activeFilterCount++;
        if ($filterCourseType !== '') $activeFilterCount++;
        if ($filterCourse !== '') $activeFilterCount++;
        if ($filterSearch !== '') $activeFilterCount++;
        if ($filterMode === 'print_pending') $activeFilterCount++;
        $filtersOpen = ($activeFilterCount > 0);
        $clearUrl = pathinfo($certPageSelf, PATHINFO_FILENAME);
        ?>
        <div class="cert-filters-card<?= $filtersOpen ? ' is-open' : '' ?>" id="certFiltersCard">
            <div class="cf-head">
                <button type="button" class="cf-toggle" id="cfToggle" aria-expanded="<?= $filtersOpen ? 'true' : 'false' ?>" aria-controls="certFiltersForm">
                    <span class="cf-toggle-left">
                        <span class="cf-toggle-icon" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                        </span>
                        <span class="cf-toggle-title">Filters</span>
                        <?php if ($activeFilterCount > 0): ?>
                        <span class="cf-badge"><?= $activeFilterCount ?> active</span>
                        <?php else: ?>
                        <span class="cf-hint">Click to filter by DLC, centre type, ATC, course, or student</span>
                        <?php endif; ?>
                    </span>
                    <svg class="cf-chevron" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                </button>
                <?php if ($activeFilterCount > 0): ?>
                <a href="<?= htmlspecialchars($clearUrl) ?>" class="cf-head-clear">Clear</a>
                <?php endif; ?>
            </div>
            <form method="GET" action="<?= htmlspecialchars($clearUrl) ?>" class="cert-filters" id="certFiltersForm">
                <?php if ($filterMode === 'print_pending'): ?>
                <input type="hidden" name="filter" value="print_pending">
                <div style="padding:.65rem .9rem;border-radius:10px;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;font-size:.82rem;font-weight:700">
                    Showing certificate printing pending only
                    <a href="<?= htmlspecialchars($clearUrl) ?>" style="margin-left:.5rem;color:#2563eb">Clear filter</a>
                </div>
                <?php endif; ?>
                <div class="cf-row">
                    <div class="cf-grp">
                        <label for="pcDlc">DLC Office</label>
                        <select name="dlc_id" id="pcDlc">
                            <option value="">— All DLCs —</option>
                            <?php foreach ($dlcList as $d): ?>
                            <option value="<?= $d['id'] ?>" <?= $filterDlc == $d['id'] ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cf-grp">
                        <label for="pcCenterType">Center Type</label>
                        <select name="center_type" id="pcCenterType">
                            <option value="">— All Center Types —</option>
                            <?php foreach ($centerTypes as $ct): ?>
                            <option value="<?= htmlspecialchars($ct) ?>" <?= strcasecmp($filterCenterType, $ct) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($ct) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cf-grp">
                        <label for="pcAtc">ATC Center</label>
                        <select name="atc_id" id="pcAtc">
                            <option value="">— All ATCs —</option>
                            <?php foreach ($atcList as $a): ?>
                            <option value="<?= $a['id'] ?>"
                                data-dlc="<?= $a['dlc_id'] ?>"
                                data-center-type="<?= htmlspecialchars((string)($a['center_type'] ?? '')) ?>"
                                <?= $filterAtc == $a['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($a['name']) ?><?= $a['atc_code'] ? ' (' . htmlspecialchars($a['atc_code']) . ')' : '' ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="cf-row">
                    <div class="cf-grp">
                        <label for="pcCourseType">Course Type</label>
                        <select name="course_type" id="pcCourseType">
                            <option value="">— All Course Types —</option>
                            <?php foreach ($courseTypes as $ct): ?>
                            <option value="<?= htmlspecialchars($ct) ?>" <?= strcasecmp($filterCourseType, $ct) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($ct) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cf-grp">
                        <label for="pcCourse">Course</label>
                        <select name="course" id="pcCourse">
                            <option value="">— All Courses —</option>
                            <?php foreach ($courseList as $c): ?>
                            <option value="<?= htmlspecialchars($c) ?>"
                                data-type="<?= htmlspecialchars($courseTypeMap[$normalizeCourseKey((string)$c)] ?? '') ?>"
                                <?= $filterCourse === $c ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cf-grp">
                        <label for="pcSearch">Search</label>
                        <input type="text" name="search" id="pcSearch" placeholder="Name, Reg ID, Roll No…" value="<?= htmlspecialchars($filterSearch) ?>">
                    </div>
                </div>
                <div class="cf-actions">
                    <?php if ($activeFilterCount > 0): ?>
                    <a href="<?= htmlspecialchars($clearUrl) ?>" class="btn-clr">Clear All</a>
                    <?php endif; ?>
                    <button type="submit" class="btn-apply">Apply Filters</button>
                </div>
            </form>
        </div>

        <!-- Info bar -->
        <div class="info-bar">
            <span class="info-bar-left"><?= $totalStudents ?> student<?= $totalStudents !== 1 ? 's' : '' ?> match — <?= $printReadyCount ?> ready on this page</span>
            <?php if ($requireScopeHint): ?>
            <span class="info-notice">Select an ATC, DLC, course type, course, or search before loading students (avoids scanning the whole portal).</span>
            <?php elseif (!$integrationReady): ?>
            <span class="info-notice">⚠️ Exam portal not connected — pass status unavailable. Certificates can still be printed manually.</span>
            <?php endif; ?>
        </div>

        <!-- Table -->
        <?php if ($requireScopeHint || empty($students)): ?>
        <div class="cert-table-wrap">
            <div class="empty-state">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke-width="1.5"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                <div class="empty-title"><?= $requireScopeHint ? 'Choose a filter to begin' : 'No students found' ?></div>
                <div class="empty-sub"><?= $requireScopeHint ? 'Pick an ATC (recommended) or DLC / course / search, then Apply.' : 'Try adjusting filters or search to find students.' ?></div>
            </div>
        </div>
        <?php else: ?>
        <div class="cert-table-wrap">
            <table class="cert-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Student</th>
                        <th>Course</th>
                        <th>ATC Center</th>
                        <th>Exam %</th>
                        <th>Exam /40</th>
                        <th>ATC /60</th>
                        <th>Total</th>
                        <th>Status</th>
                        <th style="text-align:center">Documents</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($students as $idx => $s):
                    $name     = trim(preg_replace('/\s+/', ' ', $s['student_name']));
                    $parts    = array_filter(explode(' ', $name));
                    $initials = strtoupper(implode('', array_map(fn($w) => $w[0], array_slice($parts, 0, 2))));
                    $regId    = $s['registration_id'] ?: ('GYANAM' . $s['id']);
                ?>
                <tr>
                    <td style="color:#9ca3af;font-size:.75rem"><?= (int)$pager['from'] + $idx ?></td>

                    <td>
                        <div class="stu-cell">
                            <?php if ($s['photo']): ?>
                            <img class="stu-av" src="../<?= htmlspecialchars($s['photo']) ?>" alt="<?= htmlspecialchars($name) ?>" onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
                            <div class="stu-av-ph" style="display:none"><?= $initials ?></div>
                            <?php else: ?>
                            <div class="stu-av-ph"><?= $initials ?></div>
                            <?php endif; ?>
                            <div>
                                <div class="stu-name"><?= htmlspecialchars($name) ?></div>
                                <div class="stu-id"><?= htmlspecialchars($regId) ?> <?= $s['roll_no'] ? '· Roll ' . htmlspecialchars($s['roll_no']) : '' ?></div>
                            </div>
                        </div>
                    </td>

                    <td>
                        <span class="course-tag"><?= htmlspecialchars($s['course'] ?: '—') ?></span>
                        <?php if (!empty($s['is_it'])): ?>
                            <div class="atc-tag">IT · 40+60</div>
                        <?php elseif (!empty($s['is_typing'])): ?>
                            <div class="atc-tag">Typing particulars</div>
                        <?php elseif (!empty($s['course_type'])): ?>
                            <div class="atc-tag"><?= htmlspecialchars((string)$s['course_type']) ?></div>
                        <?php endif; ?>
                    </td>

                    <td>
                        <div class="stu-name" style="font-size:.84rem"><?= htmlspecialchars($s['atc_name'] ?? '—') ?></div>
                        <?php if ($s['dlc_name']): ?><div class="atc-tag"><?= htmlspecialchars($s['dlc_name']) ?></div><?php endif; ?>
                    </td>

                    <td class="marks-cell">
                        <?php if (!$integrationReady): ?>—
                        <?php elseif ($s['exam_passed']): ?><?= (int)$s['exam_score'] ?>%
                        <?php else: ?>—
                        <?php endif; ?>
                    </td>

                    <td class="marks-cell">
                        <?php if (!empty($s['is_it']) && $s['exam_passed']): ?>
                            <?= (int)$s['exam_40'] ?>/40
                        <?php elseif (!empty($s['is_it'])): ?>
                            —
                        <?php else: ?>
                            <span class="atc-tag">N/A</span>
                        <?php endif; ?>
                    </td>

                    <td>
                        <?php if (!empty($s['is_it'])): ?>
                        <div style="display:flex;align-items:center;gap:.3rem">
                        <form method="post" class="im-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="save_atc_marks" value="1">
                            <input type="hidden" name="admission_id" value="<?= (int)$s['id'] ?>">
                            <input type="hidden" name="return_qs" value="<?= htmlspecialchars($returnQs) ?>">
                            <input type="number" name="atc_marks" min="0" max="60" required
                                   value="<?= $s['atc_marks'] !== null ? (int)$s['atc_marks'] : '' ?>"
                                   placeholder="0–60">
                            <button type="submit">Save</button>
                        </form>
                        <?php if ($s['atc_marks'] !== null): ?>
                        <form method="post" style="margin:0" onsubmit="return confirm('Clear ATC /60 marks for this student?');">
                            <?= csrfField() ?>
                            <input type="hidden" name="clear_atc_marks" value="1">
                            <input type="hidden" name="admission_id" value="<?= (int)$s['id'] ?>">
                            <input type="hidden" name="return_qs" value="<?= htmlspecialchars($returnQs) ?>">
                            <button type="submit" title="Clear ATC marks" style="padding:.32rem .5rem;border:1px solid #fecdd3;border-radius:7px;background:#fff1f2;color:#be123c;font-size:.72rem;font-weight:700;cursor:pointer">Clear</button>
                        </form>
                        <?php endif; ?>
                        </div>
                        <?php else: ?>
                            <span class="atc-tag">N/A</span>
                        <?php endif; ?>
                    </td>

                    <td class="marks-cell">
                        <?php if ($s['total_marks'] !== null): ?>
                            <?= (int)$s['total_marks'] ?>
                            <?php if ($s['grade'] !== ''): ?> <span class="atc-tag">(<?= htmlspecialchars($s['grade']) ?>)</span><?php endif; ?>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>

                    <td>
                        <?php
                        $life = (string)($s['lifecycle_status'] ?? '');
                        if ($life === 'dispatched'): ?>
                        <span class="status-badge badge-pass"><span class="status-dot"></span>Dispatched</span>
                        <?php elseif ($life === 'printed'): ?>
                        <span class="status-badge badge-pass"><span class="status-dot"></span>Printed<?= $s['cert_no'] !== '' ? ' · ' . htmlspecialchars($s['cert_no']) : '' ?></span>
                        <?php elseif (!$integrationReady && empty($s['is_typing'])): ?>
                        <span class="status-badge badge-none"><span class="status-dot"></span>Not Connected</span>
                        <?php elseif (!empty($s['print_ready'])): ?>
                        <span class="status-badge badge-pass"><span class="status-dot"></span>Print-ready</span>
                        <?php elseif (!empty($s['is_typing']) && empty($s['print_ready'])): ?>
                        <span class="status-badge badge-pending"><span class="status-dot"></span>Need Typing Marks</span>
                        <?php elseif ($s['exam_passed'] && !empty($s['is_it']) && $s['atc_marks'] === null): ?>
                        <span class="status-badge badge-pending"><span class="status-dot"></span>Need ATC /60</span>
                        <?php elseif ($s['exam_passed']): ?>
                        <span class="status-badge badge-pass"><span class="status-dot"></span>Graded</span>
                        <?php else: ?>
                        <span class="status-badge badge-pending"><span class="status-dot"></span>Pending / Fail</span>
                        <?php endif; ?>
                    </td>

                    <td style="text-align:center">
                        <div class="cert-actions">
                        <?php if (!empty($s['print_ready']) || !empty($s['cert_issued'])): ?>
                        <a href="generate_course_print_pack.php?reg_id=<?= urlencode($regId) ?>&preview=1"
                           target="_blank" class="btn-cert" title="Preview only — does not mark printed">
                            Preview
                        </a>
                        <a href="generate_course_print_pack.php?reg_id=<?= urlencode($regId) ?>"
                           target="_blank" class="btn-cert" title="Final download — marks Printed and assigns serial">
                            <?= !empty($s['cert_issued']) ? 'Reprint' : 'Print' ?>
                        </a>
                        <?php else: ?>
                        <span class="btn-cert-disabled" title="<?php
                            if (!$integrationReady && empty($s['is_typing'])) echo 'Exam portal not connected';
                            elseif (!empty($s['is_typing']) && empty($s['print_ready'])) echo 'Enter typing particulars marks first';
                            elseif (!empty($s['is_it']) && $s['exam_passed'] && $s['atc_marks'] === null) echo 'Enter ATC marks out of 60 first';
                            elseif (!$s['exam_passed'] && empty($s['is_typing'])) echo 'Student has not passed the main exam yet';
                            else echo 'Not eligible';
                        ?>">
                            Not Eligible
                        </span>
                        <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?= renderPagination($pager, 'students') ?>
        </div>
        <?php endif; ?>

    </div><!-- /page-content -->
</main>
</div>

<script src="../assets/js/dashboard.js"></script>
<script>
// Collapsible Filters toggle + filter ATC dropdown by DLC/Center Type & Course dropdown by Course Type
(function() {
    const filtersCard = document.getElementById('certFiltersCard');
    const toggleBtn = document.getElementById('cfToggle');
    if (filtersCard && toggleBtn) {
        toggleBtn.addEventListener('click', () => {
            const open = filtersCard.classList.toggle('is-open');
            toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    const dlcSel = document.querySelector('select[name="dlc_id"]');
    const centerTypeSel = document.querySelector('select[name="center_type"]');
    const atcSel = document.querySelector('select[name="atc_id"]');
    if (atcSel) {
        function filterAtcOptions(resetSelection) {
            const dlcId = dlcSel ? dlcSel.value : '';
            const wantCenterType = centerTypeSel ? centerTypeSel.value.trim().toLowerCase() : '';
            Array.from(atcSel.options).forEach(opt => {
                if (!opt.value) {
                    opt.hidden = false;
                    opt.style.display = '';
                    return;
                }
                const matchDlc = !dlcId || opt.dataset.dlc === dlcId;
                const optCt = (opt.dataset.centerType || '').trim().toLowerCase();
                const matchCt = !wantCenterType || optCt === wantCenterType;
                const hide = !(matchDlc && matchCt);
                opt.hidden = hide;
                opt.style.display = hide ? 'none' : '';
            });
            if (resetSelection && atcSel.value) {
                const selectedOpt = atcSel.options[atcSel.selectedIndex];
                if (selectedOpt && selectedOpt.hidden) {
                    atcSel.value = '';
                }
            }
        }

        dlcSel?.addEventListener('change', function() {
            filterAtcOptions(true);
            if (this.form) this.form.submit();
        });
        centerTypeSel?.addEventListener('change', function() {
            filterAtcOptions(true);
        });

        filterAtcOptions(false);
    }

    const typeSel = document.querySelector('select[name="course_type"]');
    const courseSel = document.querySelector('select[name="course"]');
    if (typeSel && courseSel) {
        function filterCoursesByType(resetIfHidden) {
            const wantType = typeSel.value.trim().toLowerCase();
            Array.from(courseSel.options).forEach(opt => {
                if (!opt.value) {
                    opt.hidden = false;
                    opt.style.display = '';
                    return;
                }
                const optType = (opt.dataset.type || '').trim().toLowerCase();
                const hide = Boolean(wantType && optType !== wantType);
                opt.hidden = hide;
                opt.style.display = hide ? 'none' : '';
            });
            if (resetIfHidden && courseSel.value) {
                const selectedOpt = courseSel.options[courseSel.selectedIndex];
                if (selectedOpt && selectedOpt.hidden) {
                    courseSel.value = '';
                }
            }
        }

        typeSel.addEventListener('change', function() {
            filterCoursesByType(true);
        });

        filterCoursesByType(false);
    }
})();
</script>
</body>
</html>
