<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';
if (file_exists(__DIR__ . '/../includes/exam_integration.php')) {
    require_once __DIR__ . '/../includes/exam_integration.php';
}

requireLogin(['Admin']);

$pdo      = getDBConnection();
$userName = sanitize(getUserName());

// ── Admin AJAX CRUD handlers (all CSRF-protected) ───────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    requireValidCsrf('json');
    $act = trim((string)$_POST['action']);
    $admId = (int)($_POST['id'] ?? 0);
    try {
        if ($act === 'get_student' && $admId > 0) {
            $st = $pdo->prepare("
                SELECT a.*, atc.name AS atc_name, dlc.name AS dlc_name
                FROM admissions a
                LEFT JOIN atc_centers atc ON atc.id = a.atc_id
                LEFT JOIN dlc_offices dlc ON dlc.id = atc.dlc_id
                WHERE a.id = ? LIMIT 1
            ");
            $st->execute([$admId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) { echo json_encode(['success' => false, 'message' => 'Student not found.']); exit; }
            $payCount = 0;
            $paySum = 0.0;
            try {
                $ps = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(amount),0) FROM fee_payments WHERE admission_id = ?");
                $ps->execute([$admId]);
                [$payCount, $paySum] = $ps->fetch(PDO::FETCH_NUM);
            } catch (Throwable $e) {}
            $row['_fee_payment_count'] = (int)$payCount;
            $row['_fee_payment_sum'] = (float)$paySum;
            $row['_ho_share_paid'] = admissionHasHoSharePaid($pdo, $admId, (int)($row['atc_id'] ?? 0) ?: null, $row);
            echo json_encode(['success' => true, 'data' => $row]);
            exit;
        }
        if ($act === 'edit_student' && $admId > 0) {
            $first = trim((string)($_POST['first_name'] ?? ''));
            $last  = trim((string)($_POST['last_name'] ?? ''));
            $course = trim((string)($_POST['course'] ?? ''));
            $status = trim((string)($_POST['status'] ?? 'Active'));
            if ($first === '' || $last === '' || $course === '') {
                echo json_encode(['success' => false, 'message' => 'First name, last name, and course are required.']); exit;
            }
            if (!in_array($status, ['Active', 'Inactive', 'Dropped', 'Completed'], true)) {
                echo json_encode(['success' => false, 'message' => 'Invalid status.']); exit;
            }
            $admDate = trim((string)($_POST['admission_date'] ?? ''));
            $dob = trim((string)($_POST['dob'] ?? ''));
            $pdo->prepare("
                UPDATE admissions
                SET first_name = ?, middle_name = ?, last_name = ?,
                    father_name = ?, mother_name = ?, dob = ?, gender = ?,
                    mobile = ?, email = ?, address = ?, city = ?, district = ?, state = ?, pin_code = ?,
                    course = ?, material_type = ?, material_language = ?, uniform_size = ?,
                    admission_date = ?, status = ?
                WHERE id = ?
            ")->execute([
                $first,
                trim((string)($_POST['middle_name'] ?? '')) ?: null,
                $last,
                trim((string)($_POST['father_name'] ?? '')) ?: null,
                trim((string)($_POST['mother_name'] ?? '')) ?: null,
                preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) ? $dob : null,
                trim((string)($_POST['gender'] ?? '')) ?: null,
                trim((string)($_POST['mobile'] ?? '')) ?: null,
                trim((string)($_POST['email'] ?? '')) ?: null,
                trim((string)($_POST['address'] ?? '')) ?: null,
                trim((string)($_POST['city'] ?? '')) ?: null,
                trim((string)($_POST['district'] ?? '')) ?: null,
                trim((string)($_POST['state'] ?? '')) ?: null,
                trim((string)($_POST['pin_code'] ?? '')) ?: null,
                $course,
                trim((string)($_POST['material_type'] ?? '')) ?: null,
                trim((string)($_POST['material_language'] ?? '')) ?: null,
                trim((string)($_POST['uniform_size'] ?? '')) ?: null,
                preg_match('/^\d{4}-\d{2}-\d{2}$/', $admDate) ? $admDate : null,
                $status,
                $admId,
            ]);
            echo json_encode(['success' => true, 'message' => 'Student updated successfully.']);
            exit;
        }
        if ($act === 'toggle_student_status' && $admId > 0) {
            $st = $pdo->prepare("SELECT status FROM admissions WHERE id = ? LIMIT 1");
            $st->execute([$admId]);
            $cur = $st->fetchColumn();
            if ($cur === false) { echo json_encode(['success' => false, 'message' => 'Student not found.']); exit; }
            $next = ($cur === 'Active') ? 'Inactive' : 'Active';
            $pdo->prepare("UPDATE admissions SET status = ? WHERE id = ?")->execute([$next, $admId]);
            echo json_encode(['success' => true, 'message' => "Student marked {$next}.", 'status' => $next]);
            exit;
        }
        if ($act === 'delete_student' && $admId > 0) {
            $st = $pdo->prepare("SELECT id, atc_id, first_name, last_name, ho_share_paid FROM admissions WHERE id = ? LIMIT 1");
            $st->execute([$admId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) { echo json_encode(['success' => false, 'message' => 'Student not found.']); exit; }
            $hoPaid = admissionHasHoSharePaid($pdo, $admId, (int)($row['atc_id'] ?? 0) ?: null, $row);
            $feeCnt = 0;
            try {
                $fs = $pdo->prepare("SELECT COUNT(*) FROM fee_payments WHERE admission_id = ?");
                $fs->execute([$admId]);
                $feeCnt = (int)$fs->fetchColumn();
            } catch (Throwable $e) {}
            $force = !empty($_POST['force_delete']);
            if (($hoPaid || $feeCnt > 0) && !$force) {
                echo json_encode([
                    'success' => false,
                    'needs_force' => true,
                    'message' => 'This student has ' . ($hoPaid ? 'paid HO share' : '') . ($hoPaid && $feeCnt > 0 ? ' and ' : '') . ($feeCnt > 0 ? "{$feeCnt} fee payment(s)" : '') . '. Tick the override confirmation to delete permanently, or deactivate instead.',
                ]);
                exit;
            }
            $pdo->prepare("DELETE FROM admissions WHERE id = ?")->execute([$admId]);
            echo json_encode(['success' => true, 'message' => 'Student deleted permanently.']);
            exit;
        }
        echo json_encode(['success' => false, 'message' => 'Unknown action.']);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── Load filter options ─────────────────────────────────────────────────────
$dlcOffices = $pdo->query("SELECT id, name FROM dlc_offices WHERE status='Active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$atcCenters = $pdo->query("SELECT id, name, dlc_id FROM atc_centers WHERE status='Active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$courseList = [];
try {
    $courseList = $pdo->query("
        SELECT DISTINCT course FROM admissions
        WHERE course IS NOT NULL AND TRIM(course) != ''
        ORDER BY course ASC
    ")->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {}

// ── Read filters ────────────────────────────────────────────────────────────
$filterDlc    = isset($_GET['dlc_id'])   && $_GET['dlc_id']   !== '' ? (int)$_GET['dlc_id']   : null;
$filterAtc    = isset($_GET['atc_id'])   && $_GET['atc_id']   !== '' ? (int)$_GET['atc_id']   : null;
$filterCourse = isset($_GET['course'])   ? trim((string)$_GET['course']) : '';
$filterSearch = isset($_GET['search'])   ? trim($_GET['search'])    : '';
$filterStatus = trim((string)($_GET['status'] ?? 'Active'));
if (!in_array($filterStatus, ['Active', 'Inactive', 'Dropped', 'Completed', 'All'], true)) {
    $filterStatus = 'Active';
}

// If ATC is selected under a DLC, keep only ATCs that belong to that DLC
if ($filterAtc !== null && $filterDlc !== null) {
    $atcBelongs = false;
    foreach ($atcCenters as $a) {
        if ((int)$a['id'] === $filterAtc && (int)$a['dlc_id'] === $filterDlc) {
            $atcBelongs = true;
            break;
        }
    }
    if (!$atcBelongs) {
        $filterAtc = null; // drop mismatched ATC so DLC filter stays truthful
    }
}

$hasSpecificFilter = $filterDlc !== null || $filterAtc !== null || $filterCourse !== '' || $filterSearch !== '' || $filterStatus !== 'Active';
$filtered = true; // Always show students (all by default; filters narrow the list)

// ── Fetch students (all by default; filters narrow) ─────────────────────────
$students   = [];
$totalCount = 0;
$listError  = '';
$pager      = paginationMeta(0, paginationParams(25));

if ($filtered) {
    $where  = ['1=1'];
    $params = [];
    if ($filterStatus !== 'All') {
        $where[]  = 'a.status = ?';
        $params[] = $filterStatus;
    }

    if ($filterDlc !== null) {
        $where[]  = 'atc.dlc_id = ?';
        $params[] = $filterDlc;
    }
    if ($filterAtc !== null) {
        $where[]  = 'a.atc_id = ?';
        $params[] = $filterAtc;
    }
    if ($filterCourse !== '') {
        $where[]  = 'a.course = ?';
        $params[] = $filterCourse;
    }

    $exactAdmissionId = null;
    if ($filterSearch !== '') {
        $q = trim($filterSearch);

        // Exact branded reg: GYANAM7 / GIIT3 / GIIT20261 / GIES1
        // (NOT admissions.id — sequence ≠ primary key)
        if (preg_match('/^(GYANAM|GIIT|GIES)\s*(\d+)$/i', $q, $m)) {
            $prefix = strtoupper($m[1]);
            $canonical = $prefix . $m[2];
            $ids = [$canonical];
            // Legacy GIIT1 also matches year form GIIT20261 (and vice versa via LIKE below)
            if ($prefix === 'GIIT' && function_exists('parseGiitRegistrationId')) {
                $parsed = parseGiitRegistrationId($canonical);
                if ($parsed && $parsed['year'] === null) {
                    $ids[] = formatGiitRegistrationId($parsed['seq']);
                } elseif ($parsed && $parsed['year'] !== null) {
                    $ids[] = 'GIIT' . $parsed['seq'];
                }
            }
            $ids = array_values(array_unique($ids));
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $where[] = "(UPPER(REPLACE(TRIM(a.registration_id), ' ', '')) IN ($ph)
                        OR UPPER(REPLACE(TRIM(a.roll_no), ' ', '')) IN ($ph))";
            $params = array_merge($params, $ids, $ids);
        } elseif (preg_match('/^(GYANAM|GIIT|GIES)$/i', $q, $m)) {
            // Prefix-only: "GYANAM" / "GIIT" → all IDs in that series
            $prefix = strtoupper($m[1]) . '%';
            $where[] = '(a.registration_id LIKE ? OR a.roll_no LIKE ?)';
            $params[] = $prefix;
            $params[] = $prefix;
        } elseif (ctype_digit($q)) {
            // Bare number: admission id OR GYANAM# / GIIT# / GIIT{year}# / GIES#
            $n = (int)$q;
            $giitYear = 'GIIT' . (function_exists('giitRegistrationYear') ? giitRegistrationYear() : (int)date('Y')) . $n;
            $where[] = '(a.id = ?
                        OR UPPER(REPLACE(TRIM(a.registration_id), \' \', \'\')) IN (?, ?, ?, ?)
                        OR UPPER(REPLACE(TRIM(a.roll_no), \' \', \'\')) IN (?, ?, ?, ?))';
            $params[] = $n;
            $params[] = 'GYANAM' . $n;
            $params[] = 'GIIT' . $n;
            $params[] = $giitYear;
            $params[] = 'GIES' . $n;
            $params[] = 'GYANAM' . $n;
            $params[] = 'GIIT' . $n;
            $params[] = $giitYear;
            $params[] = 'GIES' . $n;
        } else {
            $like = '%' . $q . '%';
            $where[] = "(CONCAT(a.first_name,' ',COALESCE(a.middle_name,''),' ',a.last_name) LIKE ?
                           OR a.roll_no LIKE ?
                           OR a.registration_id LIKE ?
                           OR a.mobile LIKE ?)";
            $params = array_merge($params, [$like, $like, $like, $like]);
        }
    }

    $rows = [];
    try {
        $countSql = "SELECT COUNT(*) FROM admissions a
                     LEFT JOIN atc_centers atc ON atc.id = a.atc_id
                     LEFT JOIN dlc_offices dlc ON dlc.id = atc.dlc_id
                     WHERE " . implode(' AND ', $where);
        $countStmt = $pdo->prepare($countSql);
        $countStmt->execute($params);
        $pager = paginationMeta((int)$countStmt->fetchColumn(), paginationParams(25));
        $totalCount = $pager['total'];

        $selectBase = "a.id, a.roll_no, a.status,
                       CONCAT(a.first_name,' ',COALESCE(NULLIF(TRIM(a.middle_name),''),''),' ',a.last_name) AS student_name,
                       a.course, a.admission_date, a.mobile, a.photo,
                       atc.id AS atc_id,
                       atc.name AS atc_name,
                       atc.center_type AS center_type,
                       dlc.name AS dlc_name";
        $fromWhere = "FROM admissions a
                LEFT JOIN atc_centers atc ON atc.id = a.atc_id
                LEFT JOIN dlc_offices dlc ON dlc.id = atc.dlc_id
                WHERE " . implode(' AND ', $where) . "
                ORDER BY a.admission_date DESC, a.first_name ASC, a.last_name ASC
                LIMIT {$pager['per_page']} OFFSET {$pager['offset']}";

        try {
            $sql = "SELECT {$selectBase}, a.registration_id, atc.atc_code AS atc_code,
                           COALESCE(a.material_type, '') AS material_type,
                           COALESCE(a.ho_share_paid,0) AS ho_share_paid
                    {$fromWhere}";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e1) {
            try {
                $sql = "SELECT {$selectBase}, a.registration_id, atc.atc_code AS atc_code,
                               '' AS material_type, 0 AS ho_share_paid
                        {$fromWhere}";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e2) {
                $sql = "SELECT a.id, a.roll_no,
                               CONCAT(a.first_name,' ',COALESCE(NULLIF(TRIM(a.middle_name),''),''),' ',a.last_name) AS student_name,
                               a.course, a.admission_date, a.mobile, a.photo,
                               atc.id AS atc_id, atc.name AS atc_name, dlc.name AS dlc_name,
                               a.registration_id, '' AS atc_code, '' AS center_type,
                               '' AS material_type, 0 AS ho_share_paid
                        FROM admissions a
                        LEFT JOIN atc_centers atc ON atc.id = a.atc_id
                        LEFT JOIN dlc_offices dlc ON dlc.id = atc.dlc_id
                        WHERE " . implode(' AND ', $where) . "
                        ORDER BY a.admission_date DESC, a.first_name ASC, a.last_name ASC
                        LIMIT {$pager['per_page']} OFFSET {$pager['offset']}";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }
    } catch (Throwable $e) {
        error_log('admin/students query: ' . $e->getMessage());
        $listError = 'Could not load students for these filters. Please try again or clear filters.';
        $rows = [];
        $totalCount = 0;
        $pager = paginationMeta(0, paginationParams(25));
    }

    // Enrichment must never wipe a successful query
    $paidMap = [];
    $examPassMap = [];
    $kitDispatched = [];

    if (!empty($rows)) {
        $atcIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'atc_id')))));
        if (!empty($atcIds)) {
            try {
                $placeholders = implode(',', array_fill(0, count($atcIds), '?'));
                $spStmt = $pdo->prepare(
                    "SELECT student_ids FROM share_payments
                     WHERE atc_id IN ($placeholders) AND status = 'Completed'"
                );
                $spStmt->execute($atcIds);
                foreach ($spStmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
                    $ids = json_decode((string)$json, true);
                    if (is_array($ids)) {
                        foreach ($ids as $sid) {
                            $paidMap[(int)$sid] = true;
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log('admin/students share_payments: ' . $e->getMessage());
            }
        }

        // Lightweight exam status: local exam_schedules only (avoid full exam API on list)
        $admIds = array_values(array_unique(array_map('intval', array_column($rows, 'id'))));
        if (!empty($admIds)) {
            try {
                $ph = implode(',', array_fill(0, count($admIds), '?'));
                $esStmt = $pdo->prepare("
                    SELECT admission_id
                    FROM exam_schedules
                    WHERE admission_id IN ($ph) AND exam_status = 'Passed'
                ");
                $esStmt->execute($admIds);
                foreach ($esStmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $examPassMap[(int)$id] = true;
                }
            } catch (Throwable $e) {
                // exam_schedules may be missing — non-fatal
            }

            try {
                ensureDispatchTables($pdo);
                $ph = implode(',', array_fill(0, count($admIds), '?'));
                $diStmt = $pdo->prepare("
                    SELECT DISTINCT admission_id
                    FROM dispatch_items
                    WHERE admission_id IN ($ph)
                      AND item_type IN ('Book', 'T-Shirt')
                      AND status = 'Dispatched'
                ");
                $diStmt->execute($admIds);
                foreach ($diStmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $kitDispatched[(int)$id] = true;
                }
            } catch (Throwable $e) {}
            try {
                $ph = implode(',', array_fill(0, count($admIds), '?'));
                $legStmt = $pdo->prepare("
                    SELECT DISTINCT admission_id
                    FROM material_dispatch_students
                    WHERE admission_id IN ($ph)
                ");
                $legStmt->execute($admIds);
                foreach ($legStmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $kitDispatched[(int)$id] = true;
                }
            } catch (Throwable $e) {}
        }

        foreach ($rows as &$r) {
            $admId = (int)$r['id'];
            $r['share_paid'] = isset($paidMap[$admId]) || !empty($r['ho_share_paid']);
            $r['exam_passed'] = !empty($examPassMap[$admId]);
            $r['cert_reg_id'] = admissionDisplayRegistrationId($r);
            $matType = trim((string)($r['material_type'] ?? ''));
            if ($matType !== '' && strcasecmp($matType, 'With Material') !== 0) {
                $r['materials_status'] = 'n_a';
            } elseif (!empty($kitDispatched[$admId])) {
                $r['materials_status'] = 'dispatched';
            } else {
                $r['materials_status'] = 'not_dispatched';
            }
        }
        unset($r);
    }

    $students = $rows;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/../includes/favicon.php'; ?>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Students — Admin | Gyanam India</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    
    <!-- Export libraries -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>

    <style>
    /* ── Design tokens ── */
    :root {
        --font: 'Sora', sans-serif;
        --mono: 'JetBrains Mono', monospace;
        --bg: #f0f2f7;
        --surface: #ffffff;
        --surface-raised: #f8f9fc;
        --border: #e4e8f0;
        --text: #0f1523;
        --text-2: #4a5568;
        --text-3: #8896a5;
        --indigo: #4f6ef7;
        --indigo-dark: #3a57e8;
        --indigo-soft: #eef1fe;
        --violet: #7c3aed;
        --violet-soft: #f5f3ff;
        --emerald: #00c48c;
        --emerald-dark: #00a376;
        --emerald-soft: #e6faf4;
        --amber: #f59e0b;
        --amber-soft: #fffbeb;
        --shadow-sm: 0 1px 3px rgba(0,0,0,.06), 0 1px 2px rgba(0,0,0,.04);
        --shadow-md: 0 4px 16px rgba(0,0,0,.07);
        --r-sm: 6px; --r-md: 10px; --r-lg: 14px; --r-xl: 20px; --r-full: 9999px;
    }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: var(--font); background: var(--bg); color: var(--text); }
    .main-content, .page-content { min-width: 0; max-width: 100%; }

    /* -- Page header (compact) -- */
    .page-header-block {
        display: flex; align-items: center; justify-content: space-between;
        margin-bottom: 1rem; padding: .85rem 1.1rem;
        background: var(--surface); border-radius: 12px;
        border: 1px solid var(--border); box-shadow: var(--shadow-sm);
        min-width: 0; max-width: 100%; box-sizing: border-box;
    }
    .page-header-left { display: flex; align-items: center; gap: .75rem; min-width: 0; }
    .page-header-icon {
        width: 40px; height: 40px; border-radius: 10px;
        background: linear-gradient(135deg, var(--indigo), var(--violet));
        display: flex; align-items: center; justify-content: center;
        box-shadow: 0 4px 12px rgba(79,110,247,.22); flex-shrink: 0;
    }
    .page-header-icon svg { width: 20px; height: 20px; stroke: white; }
    .page-header-title { font-size: 1.15rem; font-weight: 800; color: #0f1523 !important; letter-spacing: -.02em; }
    .page-header-subtitle { font-size: .78rem; color: var(--text-3); margin-top: .1rem; }

    /* -- Filter card: zoom-safe CSS grid (works at 80%-150% browser zoom) -- */
    .filter-card {
        background: var(--surface); border-radius: 12px;
        border: 1px solid var(--border); box-shadow: var(--shadow-sm);
        padding: .75rem .9rem; margin-bottom: 1rem;
        min-width: 0; max-width: 100%; box-sizing: border-box;
    }
    .filter-card-title {
        font-size: .68rem; font-weight: 800; color: var(--text-3);
        text-transform: uppercase; letter-spacing: .05em; margin-bottom: .55rem;
    }
    #filterForm { min-width: 0; max-width: 100%; }
    .filter-row {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr)) minmax(0, 1.35fr) auto;
        gap: .55rem;
        align-items: end;
        width: 100%;
        min-width: 0;
    }
    .filter-group {
        display: flex; flex-direction: column; gap: .22rem;
        min-width: 0; width: 100%;
    }
    .filter-group--search { min-width: 0; }
    .filter-label {
        position: static !important; width: auto !important; height: auto !important;
        padding: 0 !important; margin: 0 !important;
        overflow: visible !important; clip: auto !important; white-space: nowrap !important; border: 0 !important;
        font-size: .65rem; font-weight: 800; color: var(--text-3);
        text-transform: uppercase; letter-spacing: .04em;
    }
    .filter-select, .filter-input {
        height: 36px; width: 100%; max-width: 100%;
        padding: 0 1.75rem 0 .65rem; border: 1.5px solid var(--border);
        border-radius: 8px; font-size: .8rem; font-family: var(--font);
        font-weight: 600; background: #fff; color: var(--text);
        outline: none; transition: border-color .18s, box-shadow .18s;
        appearance: none; -webkit-appearance: none;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%238896a5' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
        background-repeat: no-repeat; background-position: right .5rem center; background-size: 12px;
        box-sizing: border-box; text-overflow: ellipsis;
    }
    .filter-input { background-image: none; padding: 0 .65rem; }
    .filter-select:focus, .filter-input:focus {
        border-color: var(--indigo); box-shadow: 0 0 0 3px rgba(79,110,247,.1);
    }
    .filter-actions {
        display: flex; gap: .4rem; align-items: center; flex-wrap: wrap; min-width: 0;
    }
    .btn-filter {
        display: inline-flex; align-items: center; justify-content: center; gap: .35rem;
        height: 36px; padding: 0 .85rem;
        background: #4f46e5; border: none; border-radius: 8px; color: white;
        font-size: .78rem; font-weight: 800; font-family: var(--font);
        cursor: pointer; white-space: nowrap; box-shadow: none; margin-top: 0; align-self: auto;
    }
    .btn-filter:hover { background: #4338ca; transform: none; box-shadow: none; }
    .btn-filter svg { width: 13px; height: 13px; flex-shrink: 0; }
    .btn-clear {
        display: inline-flex; align-items: center; justify-content: center; gap: .3rem;
        height: 36px; padding: 0 .7rem;
        background: #fff; border: 1.5px solid var(--border);
        border-radius: 8px; color: var(--text-2);
        font-size: .78rem; font-weight: 700; font-family: var(--font);
        cursor: pointer; white-space: nowrap; transition: all .18s;
        text-decoration: none; margin-top: 0; align-self: auto;
    }
    .btn-clear:hover { border-color: var(--indigo); color: var(--indigo); background: var(--indigo-soft); }
    .btn-clear svg { width: 13px; height: 13px; flex-shrink: 0; }

    /* Active filters row */
    .active-filters {
        display: flex; align-items: center; gap: .4rem;
        flex-wrap: wrap; margin-top: .55rem; padding-top: .55rem;
        border-top: 1px solid var(--border);
    }
    .active-filters-label { font-size: .72rem; font-weight: 700; color: var(--text-3); }
    .filter-chip {
        display: inline-flex; align-items: center; gap: .35rem;
        padding: .2rem .65rem; border-radius: var(--r-full);
        font-size: .72rem; font-weight: 700;
        background: var(--indigo-soft); color: var(--indigo);
        border: 1px solid rgba(79,110,247,.2);
    }

    /* ── Toolbar ── */
    .toolbar {
        display: flex; align-items: center; justify-content: space-between;
        margin-bottom: 1rem; gap: 1rem; flex-wrap: wrap;
    }
    .toolbar-left { display: flex; align-items: center; gap: .75rem; }
    .toolbar-title { font-size: 1.0625rem; font-weight: 800; color: var(--text); letter-spacing: -.02em; }
    .toolbar-count {
        font-size: .75rem; font-weight: 700; color: var(--text-3);
        background: var(--surface); border: 1px solid var(--border);
        padding: .2rem .6rem; border-radius: var(--r-full);
    }

    /* ── Table ── */
    .table-wrap {
        background: var(--surface); border-radius: var(--r-xl);
        border: 1px solid var(--border); box-shadow: var(--shadow-sm);
        overflow-x: auto; overflow-y: hidden;
        -webkit-overflow-scrolling: touch;
        max-width: 100%;
    }
    .data-table { width: 100%; min-width: 960px; border-collapse: collapse; font-size: .84rem; }
    .data-table thead { background: var(--surface-raised); }
    .data-table thead th {
        padding: 1rem 1.25rem; text-align: left; font-size: .72rem; font-weight: 700;
        color: var(--text-3); text-transform: uppercase; letter-spacing: .06em;
        border-bottom: 1px solid var(--border); white-space: nowrap;
    }
    .data-table tbody tr { border-bottom: 1px solid #f3f5f9; transition: background .15s; }
    .data-table tbody tr:last-child { border-bottom: none; }
    .data-table tbody tr:hover { background: #fafbff; }
    .data-table tbody td { padding: 1rem 1.25rem; vertical-align: middle; }

    /* ── Student photo cell ── */
    .student-cell { display: flex; align-items: center; gap: .875rem; }
    .student-photo {
        width: 42px; height: 42px; border-radius: var(--r-md); flex-shrink: 0;
        object-fit: cover; border: 1.5px solid var(--border);
    }
    .student-avatar {
        width: 42px; height: 42px; border-radius: var(--r-md); flex-shrink: 0;
        display: flex; align-items: center; justify-content: center;
        font-size: .875rem; font-weight: 800; color: white;
        background: linear-gradient(135deg, var(--indigo), var(--violet));
    }
    .student-name  { font-size: .9rem; font-weight: 700; color: var(--text); }
    .student-roll  { font-size: .75rem; color: var(--text-3); font-family: var(--mono); margin-top: .1rem; }

    .cell-main { font-weight: 600; color: var(--text); }
    .cell-sub  { font-size: .8rem; color: var(--text-3); margin-top: .1rem; }

    /* ── Status badge ── */
    .share-badge {
        display: inline-flex; align-items: center; gap: .4rem;
        padding: .3rem .85rem; border-radius: var(--r-full);
        font-size: .74rem; font-weight: 700; white-space: nowrap;
    }
    .share-badge-dot { width: 6px; height: 6px; border-radius: 50%; }
    .share-paid    { background: var(--emerald-soft); color: var(--emerald-dark); border: 1px solid #b3f0de; }
    .share-paid    .share-badge-dot { background: var(--emerald); }
    .share-pending { background: var(--amber-soft); color: #92400e; border: 1px solid #fde68a; }
    .share-pending .share-badge-dot { background: var(--amber); }
    .exam-done     { background: var(--emerald-soft); color: var(--emerald-dark); border: 1px solid #b3f0de; }
    .exam-done     .share-badge-dot { background: var(--emerald); }
    .exam-pending  { background: #f1f5f9; color: #475569; border: 1px solid #e2e8f0; }
    .exam-pending  .share-badge-dot { background: #94a3b8; }
    .mat-done      { background: var(--emerald-soft); color: var(--emerald-dark); border: 1px solid #b3f0de; }
    .mat-done      .share-badge-dot { background: var(--emerald); }
    .mat-pending   { background: var(--amber-soft); color: #92400e; border: 1px solid #fde68a; }
    .mat-pending   .share-badge-dot { background: var(--amber); }
    .mat-na        { background: #f8fafc; color: #64748b; border: 1px solid #e2e8f0; }
    .mat-na        .share-badge-dot { background: #cbd5e1; }
    .btn-cert-dl {
        display: inline-flex; align-items: center; gap: .35rem;
        padding: .35rem .7rem; border-radius: var(--r-md);
        background: linear-gradient(135deg, var(--indigo), var(--indigo-dark));
        color: #fff; font-size: .72rem; font-weight: 700; font-family: var(--font);
        text-decoration: none; white-space: nowrap;
        box-shadow: 0 2px 8px rgba(79,110,247,.25);
        transition: transform .15s, box-shadow .15s;
    }
    .btn-cert-dl:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(79,110,247,.35); color: #fff; }
    .btn-cert-dl svg { width: 12px; height: 12px; flex-shrink: 0; }
    .cert-wait { font-size: .74rem; font-weight: 600; color: var(--text-3); }

    /* ── ATC/DLC cell ── */
    .org-badge {
        display: inline-block; padding: .2rem .6rem;
        border-radius: var(--r-full); font-size: .72rem; font-weight: 700;
        background: var(--indigo-soft); color: var(--indigo);
        border: 1px solid rgba(79,110,247,.15);
    }

    /* ── Empty state ── */
    .empty-state {
        text-align: center; padding: 5rem 2rem;
    }
    .empty-icon {
        width: 72px; height: 72px; border-radius: var(--r-xl);
        background: linear-gradient(135deg, var(--indigo-soft), var(--violet-soft));
        border: 1px solid rgba(79,110,247,.15);
        display: flex; align-items: center; justify-content: center;
        margin: 0 auto 1.25rem;
    }
    .empty-icon svg { width: 32px; height: 32px; stroke: var(--indigo); }
    .empty-title { font-size: 1.0625rem; font-weight: 800; color: var(--text-2); margin-bottom: .4rem; }
    .empty-sub   { font-size: .875rem; color: var(--text-3); line-height: 1.55; }

    /* ── Responsive / zoom-safe breakpoints (CSS px shrink when browser zoom ↑) ── */
    @media (max-width: 1400px) {
        .filter-row {
            grid-template-columns: repeat(3, minmax(0, 1fr)) minmax(0, 1.3fr) auto;
        }
        .filter-group--search { grid-column: span 1; }
    }
    @media (max-width: 1200px) {
        .page-content { padding: 1.25rem !important; }
        .filter-row {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
        .filter-group--search { grid-column: 1 / -1; }
        .filter-actions { grid-column: 1 / -1; }
        .btn-filter, .btn-clear { flex: 1; }
    }
    @media (max-width: 1024px) {
        .filter-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .filter-group--search, .filter-actions { grid-column: 1 / -1; }
    }
    @media (max-width: 768px) {
        .filter-row { grid-template-columns: 1fr; }
        .filter-group, .filter-group--search, .filter-actions { grid-column: 1 / -1; }
        .btn-filter, .btn-clear { flex: 1; justify-content: center; }
        .page-header-block { flex-direction: column; align-items: flex-start; gap: .75rem; }
        .data-table { min-width: 860px; }
    }
    /* ── Print styles ── */
    @media print {
        .dashboard-layout { display: block !important; }
        .sidebar, .top-header, .filter-card, .toolbar .export-btn-group { display: none !important; }
        .main-content { margin: 0 !important; padding: 0 !important; box-shadow: none !important; }
        .table-wrap { box-shadow: none !important; border: none !important; }
        .data-table th, .data-table td { font-size: 11px !important; }
        .share-badge { border: 1px solid #ccc !important; }
    }
    /* ── Export button group ── */
    .export-btn-group { display: flex; gap: .4rem; flex-wrap: wrap; }
    .exp-btn {
        display: inline-flex; align-items: center; gap: .3rem;
        padding: .45rem .8rem; border-radius: 8px; border: 1.5px solid;
        font-size: .74rem; font-weight: 700; font-family: var(--font);
        cursor: pointer; white-space: nowrap; transition: all .18s;
    }
    .exp-copy  { background:#f1f5f9; border-color:#cbd5e1; color:#475569; }
    .exp-csv   { background:#ecfdf5; border-color:#6ee7b7; color:#065f46; }
    .exp-excel { background:#eff6ff; border-color:#93c5fd; color:#1d4ed8; }
    .exp-pdf   { background:#fef2f2; border-color:#fca5a5; color:#b91c1c; }
    .exp-print { background:#f5f3ff; border-color:#c4b5fd; color:#6d28d9; }
    .exp-btn:hover { transform: translateY(-1px); box-shadow: 0 2px 8px rgba(0,0,0,.1); }
    </style>
</head>
<body>
<div class="dashboard-layout">

    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="main-content">
        <header class="top-header">
            <div class="header-left">
                <button class="hamburger" id="hamburgerBtn" aria-label="Toggle sidebar">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                </button>
                <div class="header-title-pack" style="margin-left: 1rem; display: flex; flex-direction: column; justify-content: center;">
                    <h1 style="font-size: 1.1rem; font-weight: 800; color: var(--text); margin: 0; line-height: 1.2;">Students</h1>
                    <p style="font-size: 0.75rem; color: var(--text-3); margin: 0; line-height: 1.2; margin-top: 0.15rem;">Browse admitted students by ATC Center or DLC Office</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div class="page-content">

            <?php if ($listError !== ''): ?>
            <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:var(--r-lg);padding:.75rem 1.1rem;font-size:.84rem;font-weight:700;color:#b91c1c;margin-bottom:1.25rem;">
                <?= htmlspecialchars($listError) ?>
            </div>
            <?php endif; ?>

            <!-- Optional Top Count -->
            <?php if ($filtered && $totalCount > 0): ?>
            <div style="background:var(--indigo-soft);border:1px solid rgba(79,110,247,.2);border-radius:var(--r-lg);padding:.6rem 1.1rem;font-size:.83rem;font-weight:700;color:var(--indigo);margin-bottom:1.5rem;display:inline-block;">
                <?= $totalCount ?> student<?= $totalCount !== 1 ? 's' : '' ?> found
            </div>
            <?php endif; ?>

            <!-- ── Filter Card ── -->
            <div class="filter-card">
                <div class="filter-card-title">Filter Students</div>
                <form method="GET" id="filterForm">
                    <div class="filter-row">
                        <div class="filter-group">
                            <label class="filter-label" for="dlc_id">DLC Office</label>
                            <select name="dlc_id" id="dlc_id" class="filter-select" onchange="filterATCByDLC()" title="DLC Office" aria-label="DLC Office">
                                <option value="">All DLCs</option>
                                <?php foreach ($dlcOffices as $d): ?>
                                    <option value="<?= $d['id'] ?>" <?= $filterDlc === (int)$d['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($d['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label class="filter-label" for="atc_id">ATC Center</label>
                            <select name="atc_id" id="atc_id" class="filter-select" title="ATC Center" aria-label="ATC Center">
                                <option value="">All ATCs</option>
                                <?php foreach ($atcCenters as $a):
                                    $hideAtc = $filterDlc !== null && (int)$a['dlc_id'] !== $filterDlc;
                                ?>
                                    <option value="<?= $a['id'] ?>"
                                            data-dlc="<?= (int)$a['dlc_id'] ?>"
                                            <?= $filterAtc === (int)$a['id'] ? 'selected' : '' ?>
                                            <?= $hideAtc ? 'hidden disabled' : '' ?>>
                                        <?= htmlspecialchars($a['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label class="filter-label" for="course">Course</label>
                            <select name="course" id="course" class="filter-select" title="Course" aria-label="Course">
                                <option value="">All Courses</option>
                                <?php foreach ($courseList as $c): ?>
                                    <option value="<?= htmlspecialchars($c) ?>" <?= $filterCourse === $c ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($c) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label class="filter-label" for="status">Status</label>
                            <select name="status" id="status" class="filter-select" title="Status" aria-label="Status">
                                <?php foreach (['Active', 'Inactive', 'Dropped', 'Completed', 'All'] as $stOpt): ?>
                                    <option value="<?= $stOpt ?>" <?= $filterStatus === $stOpt ? 'selected' : '' ?>><?= $stOpt ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="filter-group filter-group--search">
                            <label class="filter-label" for="search">Search</label>
                            <input type="search" name="search" id="search" class="filter-input"
                                   placeholder="Name, GYANAM# / GIIT2026#, mobile…"
                                   value="<?= htmlspecialchars($filterSearch) ?>" autocomplete="off" aria-label="Search students">
                        </div>

                        <div class="filter-actions">
                            <button type="submit" class="btn-filter" id="studentsFilterBtn">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                                Apply
                            </button>
                            <?php if ($hasSpecificFilter): ?>
                            <a href="students.php" class="btn-clear">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                Clear
                            </a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($filtered): ?>
                    <div class="active-filters">
                        <span class="active-filters-label">Active Filters:</span>
                        <?php
                        if (!$hasSpecificFilter) {
                            echo "<span class='filter-chip'>All students</span>";
                        }
                        if ($filterDlc) {
                            $dlcName = '';
                            foreach ($dlcOffices as $d) if ((int)$d['id'] === $filterDlc) { $dlcName = $d['name']; break; }
                            echo "<span class='filter-chip'>DLC: " . htmlspecialchars($dlcName) . "</span>";
                        }
                        if ($filterAtc) {
                            $atcName = '';
                            foreach ($atcCenters as $a) if ((int)$a['id'] === $filterAtc) { $atcName = $a['name']; break; }
                            echo "<span class='filter-chip'>ATC: " . htmlspecialchars($atcName) . "</span>";
                        }
                        if ($filterCourse !== '') {
                            echo "<span class='filter-chip'>Course: " . htmlspecialchars($filterCourse) . "</span>";
                        }
                        if ($filterSearch) echo "<span class='filter-chip'>Search: " . htmlspecialchars($filterSearch) . "</span>";
                        ?>
                    </div>
                    <?php endif; ?>
                </form>
            </div>

            <!-- ── Student Table ── -->
            <?php if (empty($students)): ?>
            <!-- No results -->
            <div class="table-wrap">
                <div class="empty-state">
                    <div class="empty-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="8" y1="12" x2="16" y2="12"/></svg>
                    </div>
                    <div class="empty-title">No students found</div>
                    <div class="empty-sub"><?= $hasSpecificFilter
                        ? 'No active students match the selected filters. Try adjusting your criteria.'
                        : 'No active students are available yet.' ?></div>
                </div>
            </div>

            <?php else: ?>
            <!-- Results table -->
            <div class="toolbar">
                <div class="toolbar-left">
                    <span class="toolbar-title">Student List</span>
                    <span class="toolbar-count"><?= $totalCount ?> record<?= $totalCount !== 1 ? 's' : '' ?></span>
                </div>
                <div class="export-btn-group">
                    <button class="exp-btn exp-copy"  onclick="exportCopy()"  title="Copy to clipboard">📋 Copy</button>
                    <button class="exp-btn exp-csv"   onclick="exportCSV()"   title="Download CSV">📄 CSV</button>
                    <button class="exp-btn exp-excel" onclick="exportExcel()" title="Download Excel">📊 Excel</button>
                    <button class="exp-btn exp-pdf"   onclick="exportPDF()"   title="Download PDF">📑 PDF</button>
                    <button class="exp-btn exp-print" onclick="printStudents()" title="Print">🖨️ Print</button>
                </div>
            </div>

            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Reg ID</th>
                            <th>Course</th>
                            <th>Admission Date</th>
                            <th>ATC / DLC</th>
                            <th>Contact</th>
                            <th>Share Paid</th>
                            <th>Exam</th>
                            <th>Certificate</th>
                            <th>Materials</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($students as $s):
                        $name   = trim(preg_replace('/\s+/', ' ', (string)($s['student_name'] ?? '')));
                        $parts  = array_values(array_filter(explode(' ', $name), static function ($w) {
                            return $w !== '';
                        }));
                        $initials = '';
                        foreach ($parts as $w) {
                            $ch = function_exists('mb_substr') ? mb_substr($w, 0, 1) : substr($w, 0, 1);
                            if ($ch !== '') {
                                $initials .= strtoupper($ch);
                            }
                            if (strlen($initials) >= 2) break;
                        }
                        if ($initials === '') {
                            $initials = 'ST';
                        }
                        $admDate  = $s['admission_date'] ? date('d M Y', strtotime($s['admission_date'])) : '—';
                        $displayReg = admissionDisplayRegistrationId($s);
                    ?>
                    <tr>
                        <!-- Photo + Name -->
                        <td>
                            <div class="student-cell">
                                <?php if ($s['photo']): ?>
                                    <img class="student-photo"
                                         src="../<?= htmlspecialchars($s['photo']) ?>"
                                         alt="<?= htmlspecialchars($name) ?>"
                                         onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
                                    <div class="student-avatar" style="display:none"><?= $initials ?></div>
                                <?php else: ?>
                                    <div class="student-avatar"><?= $initials ?></div>
                                <?php endif; ?>
                                <div>
                                    <div class="student-name"><?= htmlspecialchars($name) ?></div>
                                </div>
                            </div>
                        </td>

                        <!-- Reg ID -->
                        <td>
                            <span style="font-family:var(--mono);font-size:.82rem;font-weight:600;color:var(--indigo)">
                                <?= htmlspecialchars($displayReg) ?>
                            </span>
                        </td>

                        <!-- Course -->
                        <td><span class="cell-main"><?= htmlspecialchars($s['course'] ?? '—') ?></span></td>

                        <!-- Admission Date -->
                        <td><span class="cell-main"><?= $admDate ?></span></td>

                        <!-- ATC / DLC -->
                        <td>
                            <?php if ($s['atc_name']): ?>
                                <div class="cell-main"><?= htmlspecialchars($s['atc_name']) ?></div>
                                <?php if ($s['dlc_name']): ?>
                                <div class="cell-sub"><?= htmlspecialchars($s['dlc_name']) ?></div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span style="color:var(--text-3)">—</span>
                            <?php endif; ?>
                        </td>

                        <!-- Contact -->
                        <td>
                            <?php if ($s['mobile']): ?>
                                <div class="cell-main"><?= htmlspecialchars($s['mobile']) ?></div>
                            <?php else: ?>
                                <span style="color:var(--text-3)">—</span>
                            <?php endif; ?>
                        </td>

                        <!-- Share Paid Status -->
                        <td>
                            <?php if ($s['share_paid']): ?>
                                <span class="share-badge share-paid">
                                    <span class="share-badge-dot"></span>Share Paid
                                </span>
                            <?php else: ?>
                                <span class="share-badge share-pending">
                                    <span class="share-badge-dot"></span>Pending
                                </span>
                            <?php endif; ?>
                        </td>

                        <!-- Exam Status -->
                        <td>
                            <?php if (!empty($s['exam_passed'])): ?>
                                <span class="share-badge exam-done">
                                    <span class="share-badge-dot"></span>Exam Done
                                </span>
                            <?php else: ?>
                                <span class="share-badge exam-pending">
                                    <span class="share-badge-dot"></span>Not Done
                                </span>
                            <?php endif; ?>
                        </td>

                        <!-- Certificate download (Admin soft-copy when exam passed) -->
                        <td>
                            <?php if (!empty($s['exam_passed'])): ?>
                                <a class="btn-cert-dl"
                                   href="generate_course_certificate.php?reg_id=<?= urlencode($displayReg) ?>&preview=1"
                                   target="_blank" rel="noopener"
                                   title="Download / print certificate">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                    Download
                                </a>
                            <?php else: ?>
                                <span class="cert-wait">—</span>
                            <?php endif; ?>
                        </td>

                        <!-- Materials dispatch -->
                        <td>
                            <?php
                            $matStatus = $s['materials_status'] ?? 'not_dispatched';
                            if ($matStatus === 'dispatched'):
                            ?>
                                <span class="share-badge mat-done">
                                    <span class="share-badge-dot"></span>Dispatched
                                </span>
                            <?php elseif ($matStatus === 'n_a'): ?>
                                <span class="share-badge mat-na">
                                    <span class="share-badge-dot"></span>No Kit
                                </span>
                            <?php else: ?>
                                <span class="share-badge mat-pending">
                                    <span class="share-badge-dot"></span>Not Dispatched
                                </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php $stLabel = (string)($s['status'] ?? 'Active'); ?>
                            <span class="share-badge <?= $stLabel === 'Active' ? 'share-paid' : ($stLabel === 'Completed' ? 'exam-done' : 'share-pending') ?>"><?= htmlspecialchars($stLabel) ?></span>
                        </td>
                        <td style="white-space:nowrap">
                            <div style="display:flex;gap:.3rem;flex-wrap:wrap">
                                <button type="button" onclick="viewAdminStudent(<?= (int)$s['id'] ?>)" style="padding:.3rem .6rem;border-radius:7px;border:1px solid #e2e8f0;background:#fff;font-size:.73rem;font-weight:700;cursor:pointer;color:#334155">View</button>
                                <button type="button" onclick="editAdminStudent(<?= (int)$s['id'] ?>)" style="padding:.3rem .6rem;border-radius:7px;border:1px solid #c7d2fe;background:#eef2ff;font-size:.73rem;font-weight:700;cursor:pointer;color:#3730a3">Edit</button>
                                <button type="button" onclick="toggleAdminStudentStatus(<?= (int)$s['id'] ?>, <?= htmlspecialchars(json_encode($stLabel === 'Active' ? 'Inactive' : 'Active'), ENT_QUOTES, 'UTF-8') ?>)" style="padding:.3rem .6rem;border-radius:7px;border:1px solid <?= $stLabel === 'Active' ? '#fde68a' : '#a7f3d0' ?>;background:<?= $stLabel === 'Active' ? '#fffbeb' : '#ecfdf5' ?>;font-size:.73rem;font-weight:700;cursor:pointer;color:<?= $stLabel === 'Active' ? '#92400e' : '#065f46' ?>"><?= $stLabel === 'Active' ? 'Deactivate' : 'Activate' ?></button>
                                <button type="button" onclick="openDeleteAdminStudent(<?= (int)$s['id'] ?>, <?= htmlspecialchars(json_encode($name), ENT_QUOTES, 'UTF-8') ?>)" style="padding:.3rem .6rem;border-radius:7px;border:1px solid #fecdd3;background:#fff1f2;font-size:.73rem;font-weight:700;cursor:pointer;color:#be123c">Delete</button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?= renderPagination($pager, 'students') ?>
            <?php endif; ?>

        </div><!-- /page-content -->
    </main>
</div>

<!-- View / Edit / Delete Modals -->
<div id="stuViewModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.5);z-index:9999;align-items:center;justify-content:center;padding:1rem">
    <div style="background:#fff;border-radius:16px;width:min(680px,95vw);max-height:90vh;overflow-y:auto;box-shadow:0 24px 60px rgba(0,0,0,.22)">
        <div style="padding:1rem 1.35rem;border-bottom:1px solid #e5e7eb;display:flex;justify-content:space-between;align-items:center;background:#fafbfc">
            <h3 style="margin:0;font-size:1.05rem;font-weight:800" id="svTitle">Student Details</h3>
            <button type="button" onclick="document.getElementById('stuViewModal').style.display='none'" style="border:none;background:none;font-size:1.2rem;cursor:pointer">✕</button>
        </div>
        <div id="svBody" style="padding:1.25rem 1.35rem;font-size:.86rem">Loading…</div>
    </div>
</div>

<div id="stuEditModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.5);z-index:9999;align-items:center;justify-content:center;padding:1rem">
    <div style="background:#fff;border-radius:16px;width:min(720px,95vw);max-height:92vh;overflow-y:auto;box-shadow:0 24px 60px rgba(0,0,0,.22)">
        <div style="padding:1rem 1.35rem;border-bottom:1px solid #e5e7eb;display:flex;justify-content:space-between;align-items:center;background:#fafbfc">
            <h3 style="margin:0;font-size:1.05rem;font-weight:800">Edit Student</h3>
            <button type="button" onclick="document.getElementById('stuEditModal').style.display='none'" style="border:none;background:none;font-size:1.2rem;cursor:pointer">✕</button>
        </div>
        <form id="stuEditForm" style="padding:1.25rem 1.35rem">
            <input type="hidden" name="id" id="se_id">
            <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.75rem">
                <label style="font-size:.74rem;font-weight:700;color:#475569">First Name *<input type="text" name="first_name" id="se_first" required style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Middle Name<input type="text" name="middle_name" id="se_middle" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Last Name *<input type="text" name="last_name" id="se_last" required style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Father Name<input type="text" name="father_name" id="se_father" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Mother Name<input type="text" name="mother_name" id="se_mother" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">DOB<input type="date" name="dob" id="se_dob" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Gender<select name="gender" id="se_gender" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"><option value="">—</option><option>Male</option><option>Female</option><option>Other</option></select></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Mobile<input type="text" name="mobile" id="se_mobile" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Email<input type="email" name="email" id="se_email" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569;grid-column:1/-1">Course *<input type="text" name="course" id="se_course" required style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Admission Date<input type="date" name="admission_date" id="se_admdate" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Material Type<select name="material_type" id="se_mat" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"><option value="">—</option><option>With Material</option><option>Without Material</option></select></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Material Language<input type="text" name="material_language" id="se_lang" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Uniform Size<input type="text" name="uniform_size" id="se_size" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">Status<select name="status" id="se_status" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"><option>Active</option><option>Inactive</option><option>Dropped</option><option>Completed</option></select></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">PIN Code<input type="text" name="pin_code" id="se_pin" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569;grid-column:1/-1">Address<input type="text" name="address" id="se_addr" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">City<input type="text" name="city" id="se_city" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">District<input type="text" name="district" id="se_district" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
                <label style="font-size:.74rem;font-weight:700;color:#475569">State<input type="text" name="state" id="se_state" style="width:100%;height:38px;margin-top:.25rem;padding:0 .65rem;border:1.5px solid #e2e8f0;border-radius:8px"></label>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:.5rem;margin-top:1.15rem">
                <button type="button" onclick="document.getElementById('stuEditModal').style.display='none'" style="padding:.55rem 1.1rem;border:1.5px solid #e2e8f0;border-radius:8px;background:#fff;font-weight:700;cursor:pointer">Cancel</button>
                <button type="submit" style="padding:.55rem 1.25rem;border:none;border-radius:8px;background:#4f46e5;color:#fff;font-weight:700;cursor:pointer">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<div id="stuDelModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.5);z-index:9999;align-items:center;justify-content:center;padding:1rem">
    <div style="background:#fff;border-radius:16px;width:min(460px,95vw);overflow:hidden;box-shadow:0 24px 60px rgba(0,0,0,.22)">
        <div style="padding:1rem 1.35rem;background:#fff1f2;border-bottom:1px solid #fecdd3;display:flex;justify-content:space-between;align-items:center">
            <h3 style="margin:0;font-size:1rem;font-weight:800;color:#9f1239">Warning — Delete Student</h3>
            <button type="button" onclick="document.getElementById('stuDelModal').style.display='none'" style="border:none;background:none;font-size:1.2rem;cursor:pointer">✕</button>
        </div>
        <div style="padding:1.2rem 1.35rem;font-size:.86rem">
            <input type="hidden" id="sd_id">
            <p style="margin:0 0 .75rem">Delete <strong id="sd_name"></strong> permanently? Prefer <strong>Deactivate</strong> if you want to keep history.</p>
            <div id="sd_warn" style="display:none;background:#fffbeb;border:1.5px solid #fde68a;border-radius:10px;padding:.75rem;color:#92400e;margin-bottom:.75rem;font-size:.8rem"></div>
            <label id="sd_force_wrap" style="display:none;align-items:center;gap:.45rem;font-size:.8rem;font-weight:700;color:#be123c;cursor:pointer">
                <input type="checkbox" id="sd_force"> I confirm permanently deleting this student record
            </label>
            <div style="display:flex;justify-content:flex-end;gap:.5rem;margin-top:1rem">
                <button type="button" onclick="document.getElementById('stuDelModal').style.display='none'" style="padding:.5rem 1rem;border:1.5px solid #e2e8f0;border-radius:8px;background:#fff;font-weight:700;cursor:pointer">Cancel</button>
                <button type="button" onclick="confirmDeleteAdminStudent()" style="padding:.5rem 1.1rem;border:none;border-radius:8px;background:#e11d48;color:#fff;font-weight:700;cursor:pointer">Delete Student</button>
            </div>
        </div>
    </div>
</div>

<?= csrfScriptTag() ?>
<script src="../assets/js/csrf.js"></script>
<script src="../assets/js/dashboard.js"></script>
<script>
function stuEsc(v){return String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
function stuFd(obj){
    const fd=(typeof portalFormData==='function')?portalFormData():new FormData();
    if(typeof gyanamAppendCsrf==='function') gyanamAppendCsrf(fd);
    Object.entries(obj||{}).forEach(([k,v])=>fd.append(k,String(v??'')));
    return fd;
}
async function viewAdminStudent(id){
    const body=document.getElementById('svBody');
    body.innerHTML='Loading…';
    document.getElementById('stuViewModal').style.display='flex';
    const r=await(await fetch('students.php',{method:'POST',body:stuFd({action:'get_student',id})})).json();
    if(!r.success){body.innerHTML=stuEsc(r.message||'Failed');return;}
    const s=r.data;
    document.getElementById('svTitle').textContent=[s.first_name,s.middle_name,s.last_name].filter(Boolean).join(' ');
    const rows=[
        ['Reg ID / Roll', (s.registration_id||'—')+' / '+(s.roll_no||'—')],
        ['Status', s.status||'Active'],
        ['ATC / DLC', (s.atc_name||'—')+(s.dlc_name?' ('+s.dlc_name+')':'')],
        ['Course', s.course||'—'],
        ['Admission Date', s.admission_date||'—'],
        ['Father / Mother', (s.father_name||'—')+' / '+(s.mother_name||'—')],
        ['DOB / Gender', (s.dob||'—')+' / '+(s.gender||'—')],
        ['Mobile / Email', (s.mobile||'—')+' / '+(s.email||'—')],
        ['Address', [s.address,s.city,s.district,s.state,s.pin_code].filter(Boolean).join(', ')||'—'],
        ['Material / Lang / Size', [s.material_type,s.material_language,s.uniform_size].filter(Boolean).join(' · ')||'—'],
        ['Course Fees / Discount / Paid', '₹'+(s.course_fees||0)+' / ₹'+(s.discount_amount||0)+' / ₹'+(s.fees_paid||0)],
        ['Fee Receipts', (s._fee_payment_count||0)+' (₹'+(s._fee_payment_sum||0)+')'],
        ['HO Share Paid', s._ho_share_paid?'Yes':'No'],
    ];
    body.innerHTML='<div style="display:grid;grid-template-columns:1fr 1fr;gap:.55rem">' +
        rows.map(([k,v])=>`<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:.5rem .7rem"><div style="font-size:.68rem;font-weight:700;color:#64748b;text-transform:uppercase">${stuEsc(k)}</div><div style="font-weight:700;color:#0f172a;margin-top:.15rem">${stuEsc(v)}</div></div>`).join('') + '</div>';
}
async function editAdminStudent(id){
    const r=await(await fetch('students.php',{method:'POST',body:stuFd({action:'get_student',id})})).json();
    if(!r.success){alert(r.message||'Could not load student');return;}
    const s=r.data;
    const map={se_id:'id',se_first:'first_name',se_middle:'middle_name',se_last:'last_name',se_father:'father_name',se_mother:'mother_name',se_dob:'dob',se_gender:'gender',se_mobile:'mobile',se_email:'email',se_course:'course',se_admdate:'admission_date',se_mat:'material_type',se_lang:'material_language',se_size:'uniform_size',se_status:'status',se_pin:'pin_code',se_addr:'address',se_city:'city',se_district:'district',se_state:'state'};
    Object.entries(map).forEach(([elId,key])=>{const el=document.getElementById(elId);if(el)el.value=s[key]??'';});
    document.getElementById('stuEditModal').style.display='flex';
}
document.getElementById('stuEditForm')?.addEventListener('submit', async function(e){
    e.preventDefault();
    const fd=new FormData(this);
    if(typeof gyanamAppendCsrf==='function') gyanamAppendCsrf(fd);
    fd.append('action','edit_student');
    const r=await(await fetch('students.php',{method:'POST',body:fd})).json();
    alert(r.message||(r.success?'Updated':'Failed'));
    if(r.success) location.reload();
});
async function toggleAdminStudentStatus(id, nextLabel){
    if(!confirm('Mark this student as '+nextLabel+'?')) return;
    const r=await(await fetch('students.php',{method:'POST',body:stuFd({action:'toggle_student_status',id})})).json();
    alert(r.message||(r.success?'Updated':'Failed'));
    if(r.success) location.reload();
}
function openDeleteAdminStudent(id, name){
    document.getElementById('sd_id').value=id;
    document.getElementById('sd_name').textContent=name;
    document.getElementById('sd_warn').style.display='none';
    document.getElementById('sd_force_wrap').style.display='none';
    document.getElementById('sd_force').checked=false;
    document.getElementById('stuDelModal').style.display='flex';
}
async function confirmDeleteAdminStudent(){
    const id=document.getElementById('sd_id').value;
    const force=document.getElementById('sd_force').checked?'1':'';
    const r=await(await fetch('students.php',{method:'POST',body:stuFd({action:'delete_student',id,force_delete:force})})).json();
    if(r.needs_force){
        const w=document.getElementById('sd_warn');w.textContent=r.message;w.style.display='block';
        document.getElementById('sd_force_wrap').style.display='inline-flex';
        return;
    }
    alert(r.message||(r.success?'Deleted':'Failed'));
    if(r.success) location.reload();
}
</script>
<script>
/* ── ATC filter by DLC ───────────────────────────────────────────────────── */
function filterATCByDLC() {
    const dlcId  = document.getElementById('dlc_id').value;
    const atcSel = document.getElementById('atc_id');

    Array.from(atcSel.options).forEach(opt => {
        if (!opt.value) {
            opt.hidden = false;
            opt.disabled = false;
            return;
        }
        const match = !dlcId || String(opt.dataset.dlc) === String(dlcId);
        opt.hidden = !match;
        opt.disabled = !match;
    });

    // Only clear ATC when a specific DLC is chosen and ATC does not belong to it
    const sel = atcSel.options[atcSel.selectedIndex];
    if (dlcId && sel && sel.value && String(sel.dataset.dlc) !== String(dlcId)) {
        atcSel.value = '';
    }
}

// On page load, apply DLC filter to ATC dropdown if one was already selected
(function () {
    const dlcVal = document.getElementById('dlc_id').value;
    if (dlcVal) filterATCByDLC();
})();

// ── Export helpers ─────────────────────────────────────────────────────────
function getTableData() {
    const headers = ['Student Name','Reg ID','Course','Admission Date','ATC','DLC','Mobile','Share Paid','Exam','Certificate','Materials'];
    const rows = [];
    document.querySelectorAll('.data-table tbody tr').forEach(tr => {
        const tds = tr.querySelectorAll('td');
        if (!tds.length) return;
        const certCell = tds[8];
        const certText = certCell?.querySelector('a') ? 'Available' : (certCell?.textContent?.trim() || '—');
        rows.push([
            tds[0]?.querySelector('.student-name')?.textContent?.trim() || '',
            tds[1]?.textContent?.trim() || '',
            tds[2]?.textContent?.trim() || '',
            tds[3]?.textContent?.trim() || '',
            tds[4]?.querySelector('.cell-main')?.textContent?.trim() || '',
            tds[4]?.querySelector('.cell-sub')?.textContent?.trim()  || '',
            tds[5]?.textContent?.trim() || '',
            tds[6]?.textContent?.trim() || '',
            tds[7]?.textContent?.trim() || '',
            certText,
            tds[9]?.textContent?.trim() || ''
        ]);
    });
    return { headers, rows };
}

function exportCopy() {
    const { headers, rows } = getTableData();
    const text = [headers, ...rows].map(r => r.join('\t')).join('\n');
    navigator.clipboard.writeText(text).then(() => alert('✅ Copied ' + rows.length + ' rows to clipboard!'));
}

function exportCSV() {
    const { headers, rows } = getTableData();
    const csv = [headers, ...rows].map(r => r.map(c => '"'+String(c).replace(/"/g,'""')+'"').join(',')).join('\n');
    const a = Object.assign(document.createElement('a'), { href: 'data:text/csv;charset=utf-8,' + encodeURIComponent(csv), download: 'students_' + Date.now() + '.csv' });
    a.click();
}

function exportExcel() {
    const { headers, rows } = getTableData();
    const ws = XLSX.utils.aoa_to_sheet([headers, ...rows]);
    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, ws, 'Students');
    XLSX.writeFile(wb, 'students_' + Date.now() + '.xlsx');
}

function exportPDF() {
    const { jsPDF } = window.jspdf;
    const doc = new jsPDF({ orientation: 'landscape' });
    const { headers, rows } = getTableData();
    doc.setFontSize(13); doc.text('Student List — Gyanam India', 14, 14);
    doc.setFontSize(9); doc.text('Generated: ' + new Date().toLocaleString('en-IN'), 14, 21);
    doc.autoTable({ head: [headers], body: rows, startY: 26, styles: { fontSize: 8 }, headStyles: { fillColor: [79,110,247] } });
    doc.save('students_' + Date.now() + '.pdf');
}

function printStudents() {
    const { headers, rows } = getTableData();
    if (!rows.length) { alert('No student data to print.'); return; }

    const filterInfo = <?= json_encode(array_values(array_filter([
        $filterDlc ? ('DLC: ' . (function () use ($dlcOffices, $filterDlc) {
            foreach ($dlcOffices as $d) {
                if ((int)$d['id'] === (int)$filterDlc) return (string)$d['name'];
            }
            return (string)$filterDlc;
        })()) : null,
        $filterAtc ? ('ATC: ' . (function () use ($atcCenters, $filterAtc) {
            foreach ($atcCenters as $a) {
                if ((int)$a['id'] === (int)$filterAtc) return (string)$a['name'];
            }
            return (string)$filterAtc;
        })()) : null,
        $filterCourse !== '' ? ('Course: ' . $filterCourse) : null,
        $filterSearch !== '' ? ('Search: "' . $filterSearch . '"') : null,
    ])), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) ?>;

    const now = new Date().toLocaleString('en-IN', {day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'});
    const filterLine = filterInfo.length ? '<p style="margin:.2rem 0 0;font-size:12px;color:#64748b">Filters: ' + filterInfo.join(' &nbsp;|&nbsp; ') + '</p>' : '';

    const thHtml  = headers.map(h => `<th>${h}</th>`).join('');
    const rowsHtml = rows.map(r => '<tr>' + r.map(c => `<td>${c}</td>`).join('') + '</tr>').join('');

    const html = `<!DOCTYPE html><html><head><meta charset="UTF-8">
    <title>Students — Gyanam India</title>
    <style>
        body{font-family:Arial,sans-serif;margin:1cm;font-size:11px;color:#111}
        h2{margin:0;font-size:16px}p{margin:0 0 8px}
        table{width:100%;border-collapse:collapse;margin-top:12px}
        th{background:#4361ee;color:#fff;padding:6px 8px;text-align:left;font-size:10px;text-transform:uppercase;letter-spacing:.04em}
        td{padding:5px 8px;border-bottom:1px solid #e5e7eb;vertical-align:top}
        tr:nth-child(even) td{background:#f8fafc}
        .footer{margin-top:14px;font-size:10px;color:#94a3b8;text-align:right}
        @media print{@page{margin:1cm}}
    </style></head><body>
    <h2>Student List &mdash; Gyanam India</h2>
    <p style="font-size:12px;color:#64748b">Generated: ${now} &nbsp;&bull;&nbsp; ${rows.length} student(s)</p>
    ${filterLine}
    <table><thead><tr>${thHtml}</tr></thead><tbody>${rowsHtml}</tbody></table>
    <div class="footer">Gyanam India &mdash; Confidential</div>
    </body></html>`;

    const w = window.open('', '_blank', 'width=1000,height=700');
    w.document.write(html);
    w.document.close();
    w.focus();
    setTimeout(() => { w.print(); w.close(); }, 400);
}
</script>
<script src="../assets/js/live-filter.js"></script>
<script src="../assets/js/table-sort.js"></script>
<script>
GyanamLiveFilter({
    mode: 'server',
    form: '#filterForm',
    input: '#search',
    button: '#studentsFilterBtn',
    searchParam: 'search',
    debounceMs: 450,
    allValue: '',
    reloadSelects: ['#dlc_id', '#atc_id', '#course', '#status'],
});
GyanamTableSort({
    table: 'table.data-table',
    cols: [
        { index: 0,  type: 'text', dir: 'asc' },
        { index: 1,  type: 'text', dir: 'asc' },
        { index: 2,  type: 'text', dir: 'asc' },
        { index: 3,  type: 'date', dir: 'desc' },
        { index: 4,  type: 'text', dir: 'asc' },
        { index: 6,  type: 'text', dir: 'desc' },
        { index: 7,  type: 'text', dir: 'asc' },
        { index: 8,  type: 'text', dir: 'asc' },
        { index: 10, type: 'text', dir: 'asc' }
    ]
});
</script>
</body>
</html>
