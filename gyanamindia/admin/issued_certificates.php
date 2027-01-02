<?php
/**
 * Gyanam Portal — Admin: Issued Certificates Registry
 * Browse, edit metadata, revoke, restore, or delete records in issued_certificates.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['Admin']);

$pdo = getDBConnection();
ensureIssuedCertificatesTable($pdo);

$msg = '';
$msgType = '';
if (!empty($_SESSION['ic_flash']) && is_array($_SESSION['ic_flash'])) {
    $msg = (string)($_SESSION['ic_flash']['msg'] ?? '');
    $msgType = (string)($_SESSION['ic_flash']['type'] ?? '');
    unset($_SESSION['ic_flash']);
}

$allowedBrands = ['it', 'abacus', 'typing', 'provisional', 'manual'];
$allowedStatuses = ['draft', 'graded', 'print_ready', 'printed', 'dispatched', 'revoked'];

// ── POST handlers (all CSRF-protected) ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ic_action'])) {
    $qs = trim((string)($_POST['return_qs'] ?? ''));
    $redir = 'issued_certificates.php' . ($qs !== '' ? ('?' . ltrim($qs, '?')) : '');

    if (!requireValidCsrf('bool')) {
        $_SESSION['ic_flash'] = ['type' => 'error', 'msg' => 'Invalid or expired security token. Please refresh and try again.'];
        header('Location: ' . $redir);
        exit;
    }

    $action = trim((string)$_POST['ic_action']);
    $id = (int)($_POST['id'] ?? 0);

    try {
        if ($action === 'edit' && $id > 0) {
            $certNo      = trim((string)($_POST['cert_no'] ?? ''));
            $studentName = trim((string)($_POST['student_name'] ?? ''));
            $regId       = trim((string)($_POST['reg_id'] ?? ''));
            $course      = trim((string)($_POST['course'] ?? ''));
            $atcName     = trim((string)($_POST['atc_name'] ?? ''));
            $atcCode     = trim((string)($_POST['atc_code'] ?? ''));
            $score       = max(0, min(100, (int)($_POST['score'] ?? 0)));
            $grade       = trim((string)($_POST['grade'] ?? ''));
            $duration    = trim((string)($_POST['duration'] ?? ''));
            $issueDate   = trim((string)($_POST['issue_date'] ?? ''));
            $brand       = strtolower(trim((string)($_POST['brand'] ?? 'it')));
            $lifeStatus  = strtolower(trim((string)($_POST['lifecycle_status'] ?? 'printed')));

            if ($certNo === '' || $studentName === '' || $course === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $issueDate)) {
                $_SESSION['ic_flash'] = ['type' => 'error', 'msg' => 'Cert No, Student Name, Course, and valid Issue Date are required.'];
            } elseif (!in_array($lifeStatus, $allowedStatuses, true)) {
                $_SESSION['ic_flash'] = ['type' => 'error', 'msg' => 'Invalid lifecycle status.'];
            } else {
                $pdo->prepare("
                    UPDATE issued_certificates
                    SET cert_no = ?, student_name = ?, reg_id = ?, course = ?, atc_name = ?, atc_code = ?,
                        score = ?, grade = ?, duration = ?, issue_date = ?, brand = ?, lifecycle_status = ?
                    WHERE id = ?
                ")->execute([
                    $certNo, $studentName, $regId, $course, $atcName, $atcCode,
                    $score, $grade, $duration, $issueDate, $brand, $lifeStatus, $id,
                ]);
                $_SESSION['ic_flash'] = ['type' => 'success', 'msg' => "Certificate {$certNo} updated."];
            }
        } elseif ($action === 'revoke' && $id > 0) {
            $pdo->prepare("UPDATE issued_certificates SET lifecycle_status = 'revoked' WHERE id = ?")->execute([$id]);
            $_SESSION['ic_flash'] = ['type' => 'success', 'msg' => 'Certificate marked as revoked.'];
        } elseif ($action === 'restore' && $id > 0) {
            $pdo->prepare("UPDATE issued_certificates SET lifecycle_status = 'printed' WHERE id = ?")->execute([$id]);
            $_SESSION['ic_flash'] = ['type' => 'success', 'msg' => 'Certificate restored to printed.'];
        } elseif ($action === 'delete' && $id > 0) {
            $pdo->prepare("DELETE FROM issued_certificates WHERE id = ?")->execute([$id]);
            $_SESSION['ic_flash'] = ['type' => 'success', 'msg' => 'Certificate record deleted.'];
        } elseif ($action === 'dedupe_keep_latest') {
            $keepIds = $pdo->query("
                SELECT MAX(id) AS keep_id
                FROM issued_certificates
                GROUP BY LOWER(TRIM(COALESCE(NULLIF(reg_id, ''), student_name))),
                         LOWER(TRIM(course)),
                         LOWER(TRIM(brand))
            ")->fetchAll(PDO::FETCH_COLUMN);
            $keepIds = array_values(array_filter(array_map('intval', $keepIds), static fn($v) => $v > 0));
            if (empty($keepIds)) {
                $_SESSION['ic_flash'] = ['type' => 'success', 'msg' => 'No duplicates to remove.'];
            } else {
                $ph = implode(',', array_fill(0, count($keepIds), '?'));
                $delStmt = $pdo->prepare("DELETE FROM issued_certificates WHERE id NOT IN ($ph)");
                $delStmt->execute($keepIds);
                $removed = (int)$delStmt->rowCount();
                $_SESSION['ic_flash'] = ['type' => 'success', 'msg' => "Removed {$removed} older duplicate certificate record(s). Kept only the latest for each student + course + type."];
            }
        }
    } catch (Throwable $e) {
        $_SESSION['ic_flash'] = ['type' => 'error', 'msg' => 'Action failed: ' . $e->getMessage()];
    }

    header('Location: ' . $redir);
    exit;
}

// ── Filters & pagination ────────────────────────────────────────────────────
$filterBrand      = strtolower(trim((string)($_GET['brand'] ?? '')));
$filterStatus     = strtolower(trim((string)($_GET['status'] ?? '')));
$filterCenterType = trim((string)($_GET['center_type'] ?? ''));
$filterAtc        = trim((string)($_GET['atc'] ?? ''));
$filterCourse     = trim((string)($_GET['course'] ?? ''));
$dateFrom         = trim((string)($_GET['date_from'] ?? ''));
$dateTo           = trim((string)($_GET['date_to'] ?? ''));
$filterSearch     = trim((string)($_GET['search'] ?? ''));
$showDupes        = !empty($_GET['show_dupes']);
if ($dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = '';
if ($dateTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) $dateTo = '';

// Fetch ATC centers & types for Center Type -> ATC Center cascading filter
$atcCentersList = [];
$centerTypeOptions = [];
$atcTypeByName = [];
try {
    $atcCentersList = $pdo->query("SELECT id, name, COALESCE(center_type,'') AS center_type FROM atc_centers ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($atcCentersList as $ac) {
        $ctRaw = trim((string)$ac['center_type']);
        $nm = trim((string)$ac['name']);
        if ($nm !== '') {
            $atcTypeByName[$nm] = $ctRaw;
        }
        if ($ctRaw !== '') {
            $centerTypeOptions[$ctRaw] = $ctRaw;
        }
    }
    natcasesort($centerTypeOptions);
    $centerTypeOptions = array_values($centerTypeOptions);
} catch (Throwable $e) {}

$brandLabel = static function (string $b): string {
    return match (strtolower(trim($b))) {
        'it'          => 'IT / GIIT',
        'abacus'      => 'Abacus / Vedic Maths',
        'typing'      => 'Typing',
        'provisional' => 'Provisional',
        'manual'      => 'Manual',
        default       => $b !== '' ? ucwords(str_replace('_', ' ', $b)) : '—',
    };
};
$sourceLabel = static function (string $s): string {
    return match (strtolower(trim($s))) {
        'exam'         => 'Online Exam',
        'manual'       => 'Manual Certificate',
        'abacus_vedic' => 'Abacus / Vedic Certs',
        'provisional'  => 'Provisional Cert',
        'typing'       => 'Typing Marks',
        default        => $s !== '' ? ucwords(str_replace('_', ' ', $s)) : '—',
    };
};

// Identify latest record IDs & duplicate counts per (student + course + brand)
$dedupeGroupSql = "
    SELECT MAX(id) AS keep_id, COUNT(*) AS cnt,
           LOWER(TRIM(COALESCE(NULLIF(reg_id, ''), student_name))) AS gk_stu,
           LOWER(TRIM(course)) AS gk_course,
           LOWER(TRIM(brand)) AS gk_brand
    FROM issued_certificates
    GROUP BY gk_stu, gk_course, gk_brand
";
$latestIds = [];
$dupeOlderByKey = [];
$olderDuplicateCount = 0;
try {
    foreach ($pdo->query($dedupeGroupSql)->fetchAll(PDO::FETCH_ASSOC) as $gr) {
        $latestIds[] = (int)$gr['keep_id'];
        $cnt = (int)$gr['cnt'];
        if ($cnt > 1) {
            $key = $gr['gk_stu'] . '|' . $gr['gk_course'] . '|' . $gr['gk_brand'];
            $dupeOlderByKey[$key] = $cnt - 1;
            $olderDuplicateCount += ($cnt - 1);
        }
    }
} catch (Throwable $e) {}

$where = ['1=1'];
$params = [];
if (!$showDupes && !empty($latestIds)) {
    $lph = implode(',', array_fill(0, count($latestIds), '?'));
    $where[] = "id IN ($lph)";
    $params = array_merge($params, $latestIds);
}
if ($filterBrand !== '') {
    $where[] = 'LOWER(brand) = ?';
    $params[] = $filterBrand;
}
if ($filterStatus !== '') {
    $where[] = 'LOWER(lifecycle_status) = ?';
    $params[] = $filterStatus;
}
if ($filterAtc !== '') {
    $where[] = 'atc_name = ?';
    $params[] = $filterAtc;
} elseif ($filterCenterType !== '') {
    $matchingNames = [];
    foreach ($atcTypeByName as $nm => $ct) {
        if (strcasecmp($ct, $filterCenterType) === 0 || stripos($ct, $filterCenterType) !== false) {
            $matchingNames[] = $nm;
        }
    }
    if (!empty($matchingNames)) {
        $ph = implode(',', array_fill(0, count($matchingNames), '?'));
        $where[] = "atc_name IN ($ph)";
        $params = array_merge($params, $matchingNames);
    } else {
        $where[] = '1 = 0';
    }
}
if ($filterCourse !== '') {
    $where[] = 'course = ?';
    $params[] = $filterCourse;
}
if ($dateFrom !== '') {
    $where[] = 'issue_date >= ?';
    $params[] = $dateFrom;
}
if ($dateTo !== '') {
    $where[] = 'issue_date <= ?';
    $params[] = $dateTo;
}
if ($filterSearch !== '') {
    $like = '%' . $filterSearch . '%';
    $where[] = '(cert_no LIKE ? OR student_name LIKE ? OR reg_id LIKE ? OR course LIKE ? OR atc_name LIKE ?)';
    $params = array_merge($params, [$like, $like, $like, $like, $like]);
}
$whereSql = implode(' AND ', $where);

$cntStmt = $pdo->prepare("SELECT COUNT(*) FROM issued_certificates WHERE {$whereSql}");
$cntStmt->execute($params);
$pager = paginationMeta((int)$cntStmt->fetchColumn(), paginationParams(25));

$listStmt = $pdo->prepare("
    SELECT * FROM issued_certificates
    WHERE {$whereSql}
    ORDER BY id DESC
    LIMIT {$pager['per_page']} OFFSET {$pager['offset']}
");
$listStmt->execute($params);
$rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

// Filter dropdown options
$distinctBrands  = [];
$distinctAtcs    = [];
$distinctCourses = [];
try {
    $distinctBrands  = $pdo->query("SELECT DISTINCT brand FROM issued_certificates WHERE brand IS NOT NULL AND brand <> '' ORDER BY brand")->fetchAll(PDO::FETCH_COLUMN);
    $distinctAtcs    = $pdo->query("SELECT DISTINCT atc_name FROM issued_certificates WHERE atc_name IS NOT NULL AND TRIM(atc_name) <> '' ORDER BY atc_name")->fetchAll(PDO::FETCH_COLUMN);
    $distinctCourses = $pdo->query("SELECT DISTINCT course FROM issued_certificates WHERE course IS NOT NULL AND TRIM(course) <> '' ORDER BY course")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {}

// Build ATC dropdown list enriched with center_type (includes any historical atc_name present in issued_certificates)
$atcDropdownMap = [];
foreach ($atcCentersList as $ac) {
    $nm = trim((string)$ac['name']);
    if ($nm !== '') {
        $atcDropdownMap[$nm] = trim((string)$ac['center_type']);
    }
}
foreach ($distinctAtcs as $nm) {
    $nm = trim((string)$nm);
    if ($nm !== '' && !isset($atcDropdownMap[$nm])) {
        $atcDropdownMap[$nm] = '';
    }
}
ksort($atcDropdownMap, SORT_NATURAL | SORT_FLAG_CASE);

// KPI summary (reflects unique latest certificates by default, or all when show_dupes=1)
$kpi = ['total' => 0, 'printed' => 0, 'dispatched' => 0, 'revoked' => 0];
try {
    $kpiWhere = '1=1';
    $kpiParams = [];
    if (!$showDupes && !empty($latestIds)) {
        $lph = implode(',', array_fill(0, count($latestIds), '?'));
        $kpiWhere = "id IN ($lph)";
        $kpiParams = $latestIds;
    }
    $kStmt = $pdo->prepare("
        SELECT COUNT(*) AS total,
               SUM(lifecycle_status = 'printed') AS printed,
               SUM(lifecycle_status = 'dispatched') AS dispatched,
               SUM(lifecycle_status = 'revoked') AS revoked
        FROM issued_certificates
        WHERE {$kpiWhere}
    ");
    $kStmt->execute($kpiParams);
    $kRow = $kStmt->fetch(PDO::FETCH_ASSOC);
    if ($kRow) {
        $kpi = [
            'total'      => (int)$kRow['total'],
            'printed'    => (int)$kRow['printed'],
            'dispatched' => (int)$kRow['dispatched'],
            'revoked'    => (int)$kRow['revoked'],
        ];
    }
} catch (Throwable $e) {}

$returnQs = http_build_query(array_filter([
    'brand'       => $filterBrand ?: null,
    'status'      => $filterStatus ?: null,
    'center_type' => $filterCenterType ?: null,
    'atc'         => $filterAtc ?: null,
    'course'      => $filterCourse ?: null,
    'date_from'   => $dateFrom ?: null,
    'date_to'     => $dateTo ?: null,
    'search'      => $filterSearch ?: null,
    'show_dupes'  => $showDupes ? '1' : null,
    'page'        => $pager['page'] > 1 ? $pager['page'] : null,
]));

$activeFilterCount = count(array_filter([
    $filterBrand, $filterStatus, $filterCenterType, $filterAtc,
    $filterCourse, $dateFrom, $dateTo,
], static fn($v) => $v !== ''));

function icBadgeStyle(string $st): string {
    return match (strtolower($st)) {
        'dispatched'  => 'background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0',
        'printed'     => 'background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe',
        'print_ready' => 'background:#eef2ff;color:#3730a3;border:1px solid #c7d2fe',
        'revoked'     => 'background:#fff1f2;color:#be123c;border:1px solid #fecdd3',
        default       => 'background:#fffbeb;color:#92400e;border:1px solid #fde68a',
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/../includes/favicon.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Issued Certificates Registry — Admin | Gyanam India</title>
<?php include __DIR__ . '/../includes/head_fonts.php'; ?>
<link rel="stylesheet" href="../assets/css/global.css">
<link rel="stylesheet" href="../assets/css/dashboard.css">
<link rel="stylesheet" href="../assets/css/management.css">
<link rel="stylesheet" href="../assets/css/notifications.css">
<style>
.ic-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:1.1rem;margin-bottom:1.35rem}
.ic-kpi{background:#fff;border:1.5px solid #e6eaf3;border-radius:16px;padding:1.15rem 1.3rem;display:flex;align-items:center;gap:1rem;position:relative;overflow:hidden;box-shadow:0 2px 8px rgba(15,23,42,.04);transition:transform .18s,box-shadow .18s}
.ic-kpi:hover{transform:translateY(-2px);box-shadow:0 10px 24px rgba(15,23,42,.08)}
.ic-kpi::before{content:'';position:absolute;top:0;left:0;right:0;height:3px}
.ic-kpi.total::before{background:linear-gradient(90deg,#4f46e5,#818cf8)}
.ic-kpi.printed::before{background:linear-gradient(90deg,#2563eb,#38bdf8)}
.ic-kpi.dispatched::before{background:linear-gradient(90deg,#10b981,#34d399)}
.ic-kpi.revoked::before{background:linear-gradient(90deg,#f43f5e,#fb7185)}
.ic-kpi-icon{width:46px;height:46px;border-radius:12px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.ic-kpi-icon svg{width:22px;height:22px}
.ic-kpi.total .ic-kpi-icon{background:#eef2ff;color:#4f46e5}
.ic-kpi.printed .ic-kpi-icon{background:#eff6ff;color:#2563eb}
.ic-kpi.dispatched .ic-kpi-icon{background:#ecfdf5;color:#059669}
.ic-kpi.revoked .ic-kpi-icon{background:#fff1f2;color:#e11d48}
.ic-kpi-lbl{font-size:.69rem;font-weight:800;color:#64748b;text-transform:uppercase;letter-spacing:.06em}
.ic-kpi-val{font-size:1.7rem;font-weight:800;font-family:'JetBrains Mono',monospace;color:#0f172a;line-height:1.15;margin-top:.15rem}
.ic-kpi-sub{font-size:.73rem;color:#94a3b8;font-weight:500;margin-top:.15rem}
.ic-card{background:#fff;border:1.5px solid #e6eaf3;border-radius:16px;overflow:hidden;margin-bottom:1.25rem;box-shadow:0 1px 4px rgba(15,23,42,.04)}
.ic-filters{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.85rem;padding:1.1rem 1.25rem;align-items:end;background:#fafbfc;border-top:1px solid #e6eaf3}
.ic-filter-bar{display:flex;align-items:center;gap:.75rem;padding:.75rem 1.15rem;background:#fff;flex-wrap:wrap}
.ic-search-wrap{display:flex;align-items:center;gap:.45rem;flex:1;min-width:240px}
.ic-search-input{flex:1;height:38px;padding:0 .85rem;border:1.5px solid #e5e7eb;border-radius:9px;font-family:inherit;font-size:.84rem;background:#fafbfc;outline:none;transition:border-color .15s,box-shadow .15s}
.ic-search-input:focus{border-color:#4f46e5;box-shadow:0 0 0 3px rgba(79,70,229,.12);background:#fff}
.ic-filter-toggle{display:inline-flex;align-items:center;gap:.55rem;height:38px;padding:0 1rem;border:1.5px solid #e5e7eb;border-radius:9px;background:#fff;cursor:pointer;font-family:inherit;font-size:.84rem;font-weight:800;color:#0f172a;transition:all .15s;white-space:nowrap}
.ic-filter-toggle:hover{background:#f8fafc;border-color:#cbd5e1}
.ic-filter-badge{background:#eef2ff;color:#4f46e5;border:1px solid #c7d2fe;border-radius:999px;font-size:.69rem;font-weight:800;padding:.12rem .5rem}
.ic-filter-chev{width:16px;height:16px;color:#64748b;transition:transform .2s}
.ic-card.is-collapsed .ic-filters{display:none}
.ic-card:not(.is-collapsed) .ic-filter-chev{transform:rotate(180deg)}
.ic-filters-actions{display:flex;gap:.45rem;justify-content:flex-end;align-items:flex-end}
.ic-act-grid{display:grid;grid-template-columns:repeat(2,auto);gap:.32rem;justify-content:start}
.ic-fg{display:flex;flex-direction:column;gap:.3rem}
.ic-fg label{font-size:.7rem;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:.04em}
.ic-fg input,.ic-fg select{height:38px;padding:0 .75rem;border:1.5px solid #e5e7eb;border-radius:8px;font-family:inherit;font-size:.84rem;background:#fff}
.ic-tbl{width:100%;border-collapse:collapse;font-size:.83rem}
.ic-tbl th{padding:.75rem .9rem;text-align:left;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#6b7280;background:#fafbfc;border-bottom:1.5px solid #e5e7eb;white-space:nowrap}
.ic-tbl td{padding:.72rem .9rem;border-bottom:1px solid #f1f5f9;vertical-align:middle}
.ic-tbl tr:hover td{background:#fafbff}
.ic-badge{display:inline-flex;align-items:center;padding:.2rem .6rem;border-radius:999px;font-size:.7rem;font-weight:700;white-space:nowrap}
.ic-btn{display:inline-flex;align-items:center;gap:.3rem;padding:.35rem .7rem;border-radius:7px;font-size:.75rem;font-weight:700;border:1.5px solid #e5e7eb;background:#fff;color:#374151;cursor:pointer;text-decoration:none;font-family:inherit}
.ic-btn.primary{background:#4f46e5;color:#fff;border-color:#4f46e5}
.ic-btn.danger{background:#fff1f2;color:#be123c;border-color:#fecdd3}
.ic-btn.ok{background:#ecfdf5;color:#065f46;border-color:#a7f3d0}
.ic-alert{padding:.8rem 1rem;border-radius:10px;font-size:.86rem;font-weight:600;margin-bottom:1rem}
.ic-alert.success{background:#ecfdf5;color:#065f46;border:1.5px solid #a7f3d0}
.ic-alert.error{background:#fef2f2;color:#991b1b;border:1.5px solid #fecaca}
.ic-modal-bg{position:fixed;inset:0;background:rgba(15,23,42,.5);z-index:9999;display:none;align-items:center;justify-content:center;padding:1rem}
.ic-modal-bg.open{display:flex}
.ic-modal{background:#fff;border-radius:16px;width:min(640px,95vw);max-height:92vh;overflow-y:auto;box-shadow:0 24px 60px rgba(0,0,0,.22)}
.ic-modal-head{padding:1.1rem 1.4rem;border-bottom:1px solid #e5e7eb;display:flex;justify-content:space-between;align-items:center;background:#fafbfc}
.ic-modal-body{padding:1.25rem 1.4rem}
.ic-grid{display:grid;grid-template-columns:1fr 1fr;gap:.85rem}
@media(max-width:960px){.ic-kpis{grid-template-columns:repeat(2,1fr)}.ic-filters{grid-template-columns:1fr 1fr}}
@media(max-width:640px){.ic-kpis,.ic-grid,.ic-filters{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="dashboard-layout">
<?php include __DIR__ . '/sidebar.php'; ?>
<main class="main-content">
    <header class="top-header">
        <div class="header-left">
            <button class="hamburger" id="hamburgerBtn"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
            <div class="header-greeting">
                <h2>Issued Certificates Registry</h2>
                <p>View, edit metadata, revoke, or delete issued certificate records</p>
            </div>
        </div>
        <div class="header-right">
            <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
            <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
        </div>
    </header>

    <div class="page-content">
        <?php if ($msg !== ''): ?>
            <div class="ic-alert <?= $msgType === 'success' ? 'success' : 'error' ?>"><?= htmlspecialchars($msg) ?></div>
        <?php endif; ?>

        <?php if ($olderDuplicateCount > 0):
            $toggleQs = http_build_query(array_filter([
                'brand'       => $filterBrand ?: null,
                'status'      => $filterStatus ?: null,
                'center_type' => $filterCenterType ?: null,
                'atc'         => $filterAtc ?: null,
                'course'      => $filterCourse ?: null,
                'date_from'   => $dateFrom ?: null,
                'date_to'     => $dateTo ?: null,
                'search'      => $filterSearch ?: null,
                'show_dupes'  => $showDupes ? null : '1',
            ]));
        ?>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;padding:.75rem 1rem;border-radius:12px;background:#fffbeb;border:1.5px solid #fde68a;color:#92400e;font-size:.83rem;font-weight:600;margin-bottom:1.1rem">
                <span>
                    <?php if ($showDupes): ?>
                        Showing <strong>all records</strong> including <strong><?= $olderDuplicateCount ?></strong> older duplicate(s).
                    <?php else: ?>
                        Showing <strong>latest record only</strong> per student &amp; course (<strong><?= $olderDuplicateCount ?></strong> older duplicate<?= $olderDuplicateCount === 1 ? '' : 's' ?> hidden).
                    <?php endif; ?>
                </span>
                <span style="display:flex;gap:.45rem;align-items:center;flex-wrap:wrap">
                    <a href="issued_certificates.php<?= $toggleQs !== '' ? ('?' . htmlspecialchars($toggleQs)) : '' ?>" class="ic-btn" style="background:#fff;border-color:#fcd34d;color:#92400e"><?= $showDupes ? 'Hide Duplicates' : 'Show All' ?></a>
                    <form method="POST" style="margin:0" onsubmit="return confirm('Permanently delete <?= $olderDuplicateCount ?> older duplicate record(s) and keep only the latest certificate for each student + course + type? Any old QR verification links pointing to deleted duplicates will stop working.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="ic_action" value="dedupe_keep_latest">
                        <input type="hidden" name="return_qs" value="<?= htmlspecialchars($returnQs) ?>">
                        <button type="submit" class="ic-btn danger">Delete Older Duplicates</button>
                    </form>
                </span>
            </div>
        <?php endif; ?>

        <div class="ic-kpis">
            <div class="ic-kpi total">
                <div class="ic-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg></div>
                <div><div class="ic-kpi-lbl">Total Issued</div><div class="ic-kpi-val"><?= $kpi['total'] ?></div><div class="ic-kpi-sub">All certificate records</div></div>
            </div>
            <div class="ic-kpi printed">
                <div class="ic-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg></div>
                <div><div class="ic-kpi-lbl">Printed</div><div class="ic-kpi-val"><?= $kpi['printed'] ?></div><div class="ic-kpi-sub">Awaiting dispatch</div></div>
            </div>
            <div class="ic-kpi dispatched">
                <div class="ic-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></div>
                <div><div class="ic-kpi-lbl">Dispatched</div><div class="ic-kpi-val"><?= $kpi['dispatched'] ?></div><div class="ic-kpi-sub">Sent to ATC centers</div></div>
            </div>
            <div class="ic-kpi revoked">
                <div class="ic-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg></div>
                <div><div class="ic-kpi-lbl">Revoked</div><div class="ic-kpi-val"><?= $kpi['revoked'] ?></div><div class="ic-kpi-sub">Invalidated certificates</div></div>
            </div>
        </div>

        <div class="ic-card<?= $activeFilterCount === 0 ? ' is-collapsed' : '' ?>" id="icFiltersCard">
            <form method="GET" action="issued_certificates.php" id="icFiltersForm">
                <?php if ($showDupes): ?><input type="hidden" name="show_dupes" value="1"><?php endif; ?>
                <div class="ic-filter-bar">
                    <div class="ic-search-wrap">
                        <input type="search" name="search" class="ic-search-input" value="<?= htmlspecialchars($filterSearch) ?>" placeholder="Search cert no, student name, reg ID, course, ATC…">
                        <button type="submit" class="ic-btn primary" style="height:38px;padding:0 1.05rem">Search</button>
                        <?php if ($filterSearch !== '' || $activeFilterCount > 0): ?>
                        <a href="issued_certificates.php" class="ic-btn" style="height:38px;padding:0 .85rem">Clear</a>
                        <?php endif; ?>
                    </div>
                    <button type="button" class="ic-filter-toggle" id="icFiltersToggle" aria-expanded="<?= $activeFilterCount > 0 ? 'true' : 'false' ?>" aria-controls="icFiltersGrid">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                        Filters
                        <?php if ($activeFilterCount > 0): ?>
                            <span class="ic-filter-badge"><?= $activeFilterCount ?> active</span>
                        <?php endif; ?>
                        <svg class="ic-filter-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                </div>
                <div class="ic-filters" id="icFiltersGrid">
                    <div class="ic-fg">
                        <label>Center Type</label>
                        <select name="center_type" id="icCenterType" onchange="filterIcAtcOptions()">
                            <option value="">All Center Types</option>
                            <?php foreach ($centerTypeOptions as $ct): ?>
                            <option value="<?= htmlspecialchars($ct) ?>" <?= $filterCenterType === $ct ? 'selected' : '' ?>><?= htmlspecialchars($ct) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="ic-fg">
                        <label>ATC Center</label>
                        <select name="atc" id="icAtcSelect">
                            <option value="">All Centers</option>
                            <?php foreach ($atcDropdownMap as $an => $ct): ?>
                            <option value="<?= htmlspecialchars($an) ?>" data-ctype="<?= htmlspecialchars($ct) ?>" <?= $filterAtc === $an ? 'selected' : '' ?>><?= htmlspecialchars($an) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="ic-fg">
                        <label>Certificate Type</label>
                        <select name="brand">
                            <option value="">All Types</option>
                            <?php foreach ($distinctBrands as $b): ?>
                            <option value="<?= htmlspecialchars(strtolower($b)) ?>" <?= $filterBrand === strtolower($b) ? 'selected' : '' ?>><?= htmlspecialchars($brandLabel($b)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="ic-fg">
                        <label>Course</label>
                        <select name="course">
                            <option value="">All Courses</option>
                            <?php foreach ($distinctCourses as $cn): ?>
                            <option value="<?= htmlspecialchars($cn) ?>" <?= $filterCourse === $cn ? 'selected' : '' ?>><?= htmlspecialchars($cn) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="ic-fg">
                        <label>Status</label>
                        <select name="status">
                            <option value="">All Statuses</option>
                            <?php foreach ($allowedStatuses as $st): ?>
                            <option value="<?= $st ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= ucwords(str_replace('_', ' ', $st)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="ic-fg">
                        <label>Issue Date From</label>
                        <input type="date" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>">
                    </div>
                    <div class="ic-fg">
                        <label>Issue Date To</label>
                        <input type="date" name="date_to" value="<?= htmlspecialchars($dateTo) ?>">
                    </div>
                    <div class="ic-filters-actions">
                        <a href="issued_certificates.php" class="ic-btn" style="height:38px;padding:0 1rem">Reset</a>
                        <button type="submit" class="ic-btn primary" style="height:38px;padding:0 1.25rem">Apply Filters</button>
                    </div>
                </div>
            </form>
        </div>

        <div class="ic-card">
            <div style="overflow-x:auto">
                <table class="ic-tbl">
                    <thead>
                        <tr>
                            <th>Cert No</th>
                            <th>Student / Reg ID</th>
                            <th>Course</th>
                            <th>ATC</th>
                            <th>Score / Grade</th>
                            <th>Type / Issued Via</th>
                            <th>Issue Date</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="9" style="text-align:center;padding:2.5rem;color:#6b7280">No issued certificate records found.</td></tr>
                    <?php else: foreach ($rows as $r):
                        $life = (string)($r['lifecycle_status'] ?? 'printed');
                        $rowKey = strtolower(trim($r['reg_id'] !== '' ? $r['reg_id'] : $r['student_name'])) . '|' . strtolower(trim($r['course'])) . '|' . strtolower(trim($r['brand']));
                        $rowOlderCnt = $dupeOlderByKey[$rowKey] ?? 0;
                    ?>
                        <tr>
                            <td style="font-family:'JetBrains Mono',monospace;font-weight:700;white-space:nowrap">
                                <?= htmlspecialchars($r['cert_no']) ?>
                                <?php if (!$showDupes && $rowOlderCnt > 0): ?>
                                    <div style="font-size:.66rem;font-family:inherit;color:#b45309;font-weight:700;margin-top:.15rem">+<?= $rowOlderCnt ?> older hidden</div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div style="font-weight:700;color:#111827"><?= htmlspecialchars($r['student_name']) ?></div>
                                <div style="font-size:.74rem;color:#6b7280;font-family:'JetBrains Mono',monospace"><?= htmlspecialchars($r['reg_id'] ?: '—') ?></div>
                            </td>
                            <td style="max-width:210px"><?= htmlspecialchars($r['course']) ?></td>
                            <td>
                                <div><?= htmlspecialchars($r['atc_name'] ?: '—') ?></div>
                                <?php if (!empty($r['atc_code'])): ?><div style="font-size:.72rem;color:#6b7280"><?= htmlspecialchars($r['atc_code']) ?></div><?php endif; ?>
                            </td>
                            <td style="white-space:nowrap"><?= (int)$r['score'] ?>%<?= $r['grade'] !== '' ? ' · <strong>' . htmlspecialchars($r['grade']) . '</strong>' : '' ?></td>
                            <td style="white-space:nowrap"><span style="font-size:.76rem;font-weight:700;color:#1e293b"><?= htmlspecialchars($brandLabel((string)$r['brand'])) ?></span><div style="font-size:.72rem;color:#6b7280"><?= htmlspecialchars($sourceLabel((string)$r['source'])) ?></div></td>
                            <td style="white-space:nowrap"><?= $r['issue_date'] ? date('d M Y', strtotime($r['issue_date'])) : '—' ?></td>
                            <td><span class="ic-badge" style="<?= icBadgeStyle($life) ?>"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $life))) ?></span></td>
                            <td style="white-space:nowrap">
                                <div class="ic-act-grid">
                                    <?php if (!empty($r['verify_token'])): ?>
                                    <a href="../verify_certificate.php?token=<?= urlencode($r['verify_token']) ?>" target="_blank" rel="noopener" class="ic-btn" title="Open QR Verification Page">Verify</a>
                                    <?php endif; ?>
                                    <button type="button" class="ic-btn" onclick='openEditCert(<?= htmlspecialchars(json_encode([
                                        "id" => (int)$r["id"],
                                        "cert_no" => (string)$r["cert_no"],
                                        "student_name" => (string)$r["student_name"],
                                        "reg_id" => (string)($r["reg_id"] ?? ""),
                                        "course" => (string)$r["course"],
                                        "atc_name" => (string)($r["atc_name"] ?? ""),
                                        "atc_code" => (string)($r["atc_code"] ?? ""),
                                        "score" => (int)$r["score"],
                                        "grade" => (string)($r["grade"] ?? ""),
                                        "duration" => (string)($r["duration"] ?? ""),
                                        "issue_date" => (string)$r["issue_date"],
                                        "brand" => (string)($r["brand"] ?? "it"),
                                        "lifecycle_status" => $life,
                                    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE), ENT_QUOTES, "UTF-8") ?>)'>Edit</button>
                                    <?php if ($life !== 'revoked'): ?>
                                    <form method="POST" style="margin:0;display:inline" onsubmit="return confirm('Revoke certificate <?= htmlspecialchars($r['cert_no'], ENT_QUOTES, 'UTF-8') ?>?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="ic_action" value="revoke">
                                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="return_qs" value="<?= htmlspecialchars($returnQs) ?>">
                                        <button type="submit" class="ic-btn danger">Revoke</button>
                                    </form>
                                    <?php else: ?>
                                    <form method="POST" style="margin:0;display:inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="ic_action" value="restore">
                                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="return_qs" value="<?= htmlspecialchars($returnQs) ?>">
                                        <button type="submit" class="ic-btn ok">Restore</button>
                                    </form>
                                    <?php endif; ?>
                                    <form method="POST" style="margin:0;display:inline" onsubmit="return confirm('Permanently delete certificate record <?= htmlspecialchars($r['cert_no'], ENT_QUOTES, 'UTF-8') ?>? Its QR verification link will stop working.');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="ic_action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="return_qs" value="<?= htmlspecialchars($returnQs) ?>">
                                        <button type="submit" class="ic-btn danger">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <?= renderPagination($pager, 'certificates') ?>
        </div>
    </div>
</main>
</div>

<!-- Edit Certificate Modal -->
<div class="ic-modal-bg" id="editCertModal">
    <div class="ic-modal">
        <div class="ic-modal-head">
            <h3 style="margin:0;font-size:1.05rem;font-weight:800">Edit Issued Certificate</h3>
            <button type="button" class="ic-btn" onclick="document.getElementById('editCertModal').classList.remove('open')">✕</button>
        </div>
        <div class="ic-modal-body">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="ic_action" value="edit">
                <input type="hidden" name="id" id="ec_id">
                <input type="hidden" name="return_qs" value="<?= htmlspecialchars($returnQs) ?>">
                <div class="ic-grid">
                    <div class="ic-fg"><label>Cert No *</label><input type="text" name="cert_no" id="ec_cert_no" required></div>
                    <div class="ic-fg"><label>Issue Date *</label><input type="date" name="issue_date" id="ec_issue_date" required></div>
                    <div class="ic-fg"><label>Student Name *</label><input type="text" name="student_name" id="ec_student_name" required></div>
                    <div class="ic-fg"><label>Reg ID</label><input type="text" name="reg_id" id="ec_reg_id"></div>
                    <div class="ic-fg" style="grid-column:1/-1"><label>Course *</label><input type="text" name="course" id="ec_course" required></div>
                    <div class="ic-fg"><label>ATC Name</label><input type="text" name="atc_name" id="ec_atc_name"></div>
                    <div class="ic-fg"><label>ATC Code</label><input type="text" name="atc_code" id="ec_atc_code"></div>
                    <div class="ic-fg"><label>Score (%)</label><input type="number" min="0" max="100" name="score" id="ec_score"></div>
                    <div class="ic-fg"><label>Grade</label><input type="text" name="grade" id="ec_grade"></div>
                    <div class="ic-fg"><label>Duration</label><input type="text" name="duration" id="ec_duration"></div>
                    <div class="ic-fg"><label>Certificate Type</label><input type="text" name="brand" id="ec_brand" placeholder="it, abacus, typing, provisional"></div>
                    <div class="ic-fg" style="grid-column:1/-1">
                        <label>Lifecycle Status</label>
                        <select name="lifecycle_status" id="ec_status">
                            <?php foreach ($allowedStatuses as $st): ?>
                            <option value="<?= $st ?>"><?= ucwords(str_replace('_', ' ', $st)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div style="display:flex;justify-content:flex-end;gap:.5rem;margin-top:1.15rem">
                    <button type="button" class="ic-btn" onclick="document.getElementById('editCertModal').classList.remove('open')">Cancel</button>
                    <button type="submit" class="ic-btn primary" style="padding:.5rem 1.2rem">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="../assets/js/dashboard.js"></script>
<script>
function openEditCert(c) {
    document.getElementById('ec_id').value = c.id;
    document.getElementById('ec_cert_no').value = c.cert_no || '';
    document.getElementById('ec_issue_date').value = c.issue_date || '';
    document.getElementById('ec_student_name').value = c.student_name || '';
    document.getElementById('ec_reg_id').value = c.reg_id || '';
    document.getElementById('ec_course').value = c.course || '';
    document.getElementById('ec_atc_name').value = c.atc_name || '';
    document.getElementById('ec_atc_code').value = c.atc_code || '';
    document.getElementById('ec_score').value = c.score ?? 0;
    document.getElementById('ec_grade').value = c.grade || '';
    document.getElementById('ec_duration').value = c.duration || '';
    document.getElementById('ec_brand').value = c.brand || 'it';
    document.getElementById('ec_status').value = c.lifecycle_status || 'printed';
    document.getElementById('editCertModal').classList.add('open');
}
document.getElementById('editCertModal').addEventListener('click', e => {
    if (e.target.id === 'editCertModal') e.currentTarget.classList.remove('open');
});
(function () {
    const card = document.getElementById('icFiltersCard');
    const btn = document.getElementById('icFiltersToggle');
    if (!card || !btn) return;
    btn.addEventListener('click', () => {
        const collapsed = card.classList.toggle('is-collapsed');
        btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    });
})();

function filterIcAtcOptions() {
    const ctSel = document.getElementById('icCenterType');
    const atcSel = document.getElementById('icAtcSelect');
    if (!ctSel || !atcSel) return;
    const ct = ctSel.value.trim().toLowerCase();
    Array.from(atcSel.options).forEach(opt => {
        if (!opt.value) { opt.hidden = false; opt.disabled = false; return; }
        const oct = (opt.dataset.ctype || '').trim().toLowerCase();
        const match = !ct || oct === ct || oct.includes(ct);
        opt.hidden = !match;
        opt.disabled = !match;
    });
    const selOpt = atcSel.options[atcSel.selectedIndex];
    if (selOpt && selOpt.value && selOpt.disabled) {
        atcSel.value = '';
    }
}
filterIcAtcOptions();
</script>
<script src="../assets/js/table-sort.js"></script>
<script>
GyanamTableSort({
    table: 'table.ic-tbl',
    cols: [
        { index: 0, type: 'text',    dir: 'asc' },
        { index: 1, type: 'text',    dir: 'asc' },
        { index: 2, type: 'text',    dir: 'asc' },
        { index: 3, type: 'text',    dir: 'asc' },
        { index: 4, type: 'percent', dir: 'desc' },
        { index: 5, type: 'text',    dir: 'asc' },
        { index: 6, type: 'date',    dir: 'desc' },
        { index: 7, type: 'text',    dir: 'asc' }
    ]
});
</script>
</body>
</html>
