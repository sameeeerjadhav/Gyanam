<?php
/**
 * Gyanam Portal — Admin: Share Payments Tracking
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['Admin']);

$pdo = getDBConnection();
$userName = sanitize(getUserName());

// --- AJAX for fetching students ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'get_payment_students') {
    header('Content-Type: application/json');
    requireValidCsrf('json');
    try {
        $paymentId = (int)$_POST['payment_id'];
        $stmt = $pdo->prepare("SELECT student_ids FROM share_payments WHERE id = ?");
        $stmt->execute([$paymentId]);
        $jsonIds = $stmt->fetchColumn();
        if (!$jsonIds) { echo json_encode(['success'=>false, 'message'=>'Payment record not found.']); exit; }
        
        $studentIds = json_decode($jsonIds, true);
        if (!is_array($studentIds) || empty($studentIds)) { echo json_encode(['success'=>true, 'students'=>[]]); exit; }
        $studentIds = array_values(array_filter(array_map('intval', $studentIds), static fn($id) => $id > 0));
        if (empty($studentIds)) { echo json_encode(['success'=>true, 'students'=>[]]); exit; }

        ensureHoShareSnapshotColumn($pdo);
        $inClause = implode(',', array_fill(0, count($studentIds), '?'));
        $stmt = $pdo->prepare("
            SELECT a.id, a.atc_id, a.roll_no, a.registration_id, a.course, a.material_type,
                   a.first_name, a.middle_name, a.last_name,
                   COALESCE(a.ho_share_snapshot, 0) AS ho_share_snapshot
            FROM admissions a
            WHERE a.id IN ($inClause)
        ");
        $stmt->execute($studentIds);
        $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $sharePackCache = [];
        $processed = [];
        foreach ($students as $s) {
            $atcId = (int)($s['atc_id'] ?? 0);
            if (!isset($sharePackCache[$atcId])) {
                $sharePackCache[$atcId] = buildHoShareAmountMap($pdo, $atcId > 0 ? $atcId : null);
            }
            $pack = $sharePackCache[$atcId];
            $snap = ((float)$s['ho_share_snapshot'] > 0) ? (float)$s['ho_share_snapshot'] : null;
            $shareAmt = resolveAdmissionHoShareAmount(
                (string)($s['course'] ?? ''),
                $pack['map'],
                (float)$pack['default'],
                $snap,
                $s['material_type'] ?? null
            );
            $displayName = function_exists('studentDisplayNameFrom')
                ? studentDisplayNameFrom($s)
                : preg_replace('/\s+/', ' ', trim(($s['first_name'] ?? '') . ' ' . ($s['middle_name'] ?? '') . ' ' . ($s['last_name'] ?? '')));
            $processed[] = [
                'roll_no' => $s['roll_no'],
                'registration_id' => $s['registration_id'],
                'student_name' => $displayName,
                'course' => $s['course'],
                'share_amount' => $shareAmt
            ];
        }
        echo json_encode(['success'=>true, 'students'=>$processed]);
    } catch (Exception $e) { echo json_encode(['success'=>false, 'message'=>$e->getMessage()]); }
    exit;
}

// Sync Cancelled/Failed/Pending payment against Razorpay (admin recovery)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reconcile_razorpay') {
    header('Content-Type: application/json');
    requireValidCsrf('json');
    try {
        ensureSharePaymentSchema($pdo);
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        if ($paymentId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid payment id']);
            exit;
        }
        if (!function_exists('reconcileSharePaymentFromRazorpay')) {
            echo json_encode(['success' => false, 'message' => 'Reconcile helper not available']);
            exit;
        }
        $result = reconcileSharePaymentFromRazorpay($pdo, $paymentId, null);
        echo json_encode([
            'success'   => (bool)($result['success'] ?? false),
            'completed' => (bool)($result['completed'] ?? false),
            'message'   => $result['message'] ?? 'Done',
            'data'      => $result,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// Link a Razorpay pay_xxx id (from Dashboard / PhonePe may show via Razorpay) to local share payment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'link_razorpay_payment') {
    header('Content-Type: application/json');
    requireValidCsrf('json');
    try {
        ensureSharePaymentSchema($pdo);
        $rzpId = trim((string)($_POST['razorpay_payment_id'] ?? ''));
        $prefer = (int)($_POST['local_payment_id'] ?? 0);
        $result = completeSharePaymentFromRazorpayPaymentId($pdo, $rzpId, $prefer > 0 ? $prefer : null);
        echo json_encode($result);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'completed' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// Scan recent Razorpay captures and complete matching portal rows
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'heal_razorpay_payments') {
    header('Content-Type: application/json');
    requireValidCsrf('json');
    try {
        ensureSharePaymentSchema($pdo);
        $result = healRecentSharePaymentsFromRazorpay($pdo, null, 20);
        echo json_encode($result);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage(), 'completed_ids' => []]);
    }
    exit;
}

// Helper: re-sync admissions.ho_share_paid & share_payment_date for affected admission IDs
$syncAdmissionsHoShare = static function (PDO $pdo, int $atcId, array $admissionIds): void {
    $admissionIds = array_values(array_unique(array_filter(array_map('intval', $admissionIds), static fn($id) => $id > 0)));
    if ($atcId <= 0 || empty($admissionIds)) {
        return;
    }
    $paidMap = [];
    $st = $pdo->prepare("SELECT student_ids, paid_at, created_at FROM share_payments WHERE atc_id = ? AND status = 'Completed'");
    $st->execute([$atcId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $pr) {
        $ids = json_decode((string)($pr['student_ids'] ?? '[]'), true);
        if (!is_array($ids)) continue;
        $when = $pr['paid_at'] ?: $pr['created_at'] ?: date('Y-m-d H:i:s');
        foreach ($ids as $sid) {
            $sid = (int)$sid;
            if ($sid > 0 && !isset($paidMap[$sid])) {
                $paidMap[$sid] = $when;
            }
        }
    }
    $updPaid   = $pdo->prepare("UPDATE admissions SET ho_share_paid = 1, share_payment_date = ? WHERE id = ? AND atc_id = ?");
    $updUnpaid = $pdo->prepare("UPDATE admissions SET ho_share_paid = 0, share_payment_date = NULL WHERE id = ? AND atc_id = ?");
    foreach ($admissionIds as $aid) {
        if (isset($paidMap[$aid])) {
            $updPaid->execute([$paidMap[$aid], $aid, $atcId]);
        } else {
            $updUnpaid->execute([$aid, $atcId]);
        }
    }
};

// Load ATC students for editing an offline share payment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'get_atc_students_for_edit') {
    header('Content-Type: application/json');
    requireValidCsrf('json');
    try {
        ensureSharePaymentSchema($pdo);
        ensureHoShareSnapshotColumn($pdo);
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM share_payments WHERE id = ? LIMIT 1");
        $st->execute([$paymentId]);
        $pmt = $st->fetch(PDO::FETCH_ASSOC);
        if (!$pmt) {
            echo json_encode(['success' => false, 'message' => 'Payment record not found.']);
            exit;
        }
        $atcId = (int)$pmt['atc_id'];
        $currentIds = json_decode((string)($pmt['student_ids'] ?? '[]'), true);
        $currentIds = is_array($currentIds) ? array_map('intval', $currentIds) : [];
        $currentSet = array_fill_keys($currentIds, true);

        // Students already marked paid in OTHER Completed payments
        $otherPaidSet = [];
        $ost = $pdo->prepare("SELECT student_ids FROM share_payments WHERE atc_id = ? AND status = 'Completed' AND id <> ?");
        $ost->execute([$atcId, $paymentId]);
        foreach ($ost->fetchAll(PDO::FETCH_ASSOC) as $or) {
            $oids = json_decode((string)($or['student_ids'] ?? '[]'), true);
            if (!is_array($oids)) continue;
            foreach ($oids as $oid) {
                $otherPaidSet[(int)$oid] = true;
            }
        }

        $pack = buildHoShareAmountMap($pdo, $atcId);
        $ast = $pdo->prepare("
            SELECT id, roll_no, registration_id, first_name, middle_name, last_name, course, material_type,
                   COALESCE(ho_share_snapshot, 0) AS ho_share_snapshot
            FROM admissions
            WHERE atc_id = ? AND status = 'Active'
            ORDER BY roll_no ASC, id ASC
        ");
        $ast->execute([$atcId]);
        $students = [];
        foreach ($ast->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sid = (int)$row['id'];
            $snap = ((float)$row['ho_share_snapshot'] > 0) ? (float)$row['ho_share_snapshot'] : null;
            $amt = resolveAdmissionHoShareAmount(
                (string)($row['course'] ?? ''),
                $pack['map'],
                (float)$pack['default'],
                $snap,
                $row['material_type'] ?? null
            );
            $name = function_exists('studentDisplayNameFrom')
                ? studentDisplayNameFrom($row)
                : preg_replace('/\s+/', ' ', trim(($row['first_name'] ?? '') . ' ' . ($row['middle_name'] ?? '') . ' ' . ($row['last_name'] ?? '')));
            $students[] = [
                'id'           => $sid,
                'name'         => $name,
                'roll_no'      => (string)($row['roll_no'] ?? ''),
                'course'       => (string)($row['course'] ?? ''),
                'share_amount' => $amt,
                'selected'     => isset($currentSet[$sid]),
                'paid_other'   => isset($otherPaidSet[$sid]) && !isset($currentSet[$sid]),
            ];
        }
        echo json_encode(['success' => true, 'students' => $students]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// Edit share payment (full edit for offline/manual; remarks-only for captured Razorpay pay_xxx)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_share_payment') {
    header('Content-Type: application/json');
    requireValidCsrf('json');
    try {
        ensureSharePaymentSchema($pdo);
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        if ($paymentId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid payment ID.']);
            exit;
        }
        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT * FROM share_payments WHERE id = ? LIMIT 1 FOR UPDATE");
        $st->execute([$paymentId]);
        $pmt = $st->fetch(PDO::FETCH_ASSOC);
        if (!$pmt) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => 'Payment record not found.']);
            exit;
        }
        $isRzpCaptured = str_starts_with((string)($pmt['razorpay_payment_id'] ?? ''), 'pay_');
        $remarks = trim((string)($_POST['remarks'] ?? ''));

        if ($isRzpCaptured) {
            $pdo->prepare("UPDATE share_payments SET remarks = ? WHERE id = ?")
                ->execute([$remarks !== '' ? $remarks : null, $paymentId]);
            $pdo->commit();
            echo json_encode(['success' => true, 'message' => 'Remarks updated (captured Razorpay payment amounts/students are locked).']);
            exit;
        }

        $atcId = (int)$pmt['atc_id'];
        $allowedModes = ['Cash', 'Bank Transfer', 'UPI', 'Cheque', 'Razorpay', 'Online'];
        $payMode = trim((string)($_POST['payment_mode'] ?? ($pmt['payment_mode'] ?? 'Cash')));
        if (!in_array($payMode, $allowedModes, true)) {
            $payMode = 'Cash';
        }
        $allowedSt = ['Completed', 'Pending', 'Failed', 'Cancelled'];
        $status = trim((string)($_POST['status'] ?? ($pmt['status'] ?? 'Completed')));
        if (!in_array($status, $allowedSt, true)) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => 'Invalid payment status.']);
            exit;
        }
        $shareAmt = round((float)($_POST['total_share_amount'] ?? 0), 2);
        $txnFee   = max(0, round((float)($_POST['transaction_fee'] ?? 0), 2));
        if ($shareAmt <= 0) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => 'Share amount must be greater than zero.']);
            exit;
        }
        $totalAmt = round($shareAmt + $txnFee, 2);

        $paidDateRaw = trim((string)($_POST['paid_at'] ?? ''));
        $paidAtSql = $pmt['paid_at'] ?: $pmt['created_at'] ?: date('Y-m-d H:i:s');
        if ($paidDateRaw !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidDateRaw)) {
            $timePart = (!empty($pmt['paid_at']) && preg_match('/\s(\d{2}:\d{2}:\d{2})$/', (string)$pmt['paid_at'], $tm))
                ? $tm[1]
                : date('H:i:s');
            $paidAtSql = $paidDateRaw . ' ' . $timePart;
        }

        $oldIds = json_decode((string)($pmt['student_ids'] ?? '[]'), true);
        $oldIds = is_array($oldIds) ? array_values(array_unique(array_filter(array_map('intval', $oldIds), static fn($id) => $id > 0))) : [];

        $newIds = $oldIds;
        if (isset($_POST['student_ids_json'])) {
            $decoded = json_decode((string)$_POST['student_ids_json'], true);
            if (!is_array($decoded)) {
                $pdo->rollBack();
                echo json_encode(['success' => false, 'message' => 'Invalid student selection.']);
                exit;
            }
            $newIds = array_values(array_unique(array_filter(array_map('intval', $decoded), static fn($id) => $id > 0)));
            if (empty($newIds)) {
                $pdo->rollBack();
                echo json_encode(['success' => false, 'message' => 'Select at least one student for this payment.']);
                exit;
            }
            $ph = implode(',', array_fill(0, count($newIds), '?'));
            $chk = $pdo->prepare("SELECT COUNT(*) FROM admissions WHERE atc_id = ? AND id IN ($ph)");
            $chk->execute(array_merge([$atcId], $newIds));
            if ((int)$chk->fetchColumn() !== count($newIds)) {
                $pdo->rollBack();
                echo json_encode(['success' => false, 'message' => 'One or more selected students do not belong to this ATC.']);
                exit;
            }
            // Prevent double-paying a student across two Completed records
            if ($status === 'Completed') {
                $otherPaid = [];
                $ost = $pdo->prepare("SELECT id, student_ids FROM share_payments WHERE atc_id = ? AND status = 'Completed' AND id <> ?");
                $ost->execute([$atcId, $paymentId]);
                foreach ($ost->fetchAll(PDO::FETCH_ASSOC) as $or) {
                    $oids = json_decode((string)($or['student_ids'] ?? '[]'), true);
                    if (!is_array($oids)) continue;
                    foreach ($oids as $oid) {
                        $otherPaid[(int)$oid] = (int)$or['id'];
                    }
                }
                foreach ($newIds as $nid) {
                    if (isset($otherPaid[$nid])) {
                        $pdo->rollBack();
                        echo json_encode(['success' => false, 'message' => "Student admission #{$nid} is already paid in payment #{$otherPaid[$nid]}."]);
                        exit;
                    }
                }
            }
        }

        $pdo->prepare("
            UPDATE share_payments
            SET student_ids = ?,
                total_share_amount = ?,
                transaction_fee = ?,
                total_amount = ?,
                status = ?,
                payment_mode = ?,
                paid_at = ?,
                remarks = ?
            WHERE id = ?
        ")->execute([
            json_encode($newIds),
            $shareAmt,
            $txnFee,
            $totalAmt,
            $status,
            $payMode,
            $paidAtSql,
            $remarks !== '' ? $remarks : null,
            $paymentId,
        ]);

        $syncAdmissionsHoShare($pdo, $atcId, array_merge($oldIds, $newIds));
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => "Payment #{$paymentId} updated successfully."]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// Delete offline/manual (or unpaid non-captured) share payment and restore student unpaid status
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_share_payment') {
    header('Content-Type: application/json');
    requireValidCsrf('json');
    try {
        ensureSharePaymentSchema($pdo);
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        if ($paymentId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid payment ID.']);
            exit;
        }
        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT * FROM share_payments WHERE id = ? LIMIT 1 FOR UPDATE");
        $st->execute([$paymentId]);
        $pmt = $st->fetch(PDO::FETCH_ASSOC);
        if (!$pmt) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => 'Payment record not found.']);
            exit;
        }
        if (str_starts_with((string)($pmt['razorpay_payment_id'] ?? ''), 'pay_')) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => 'Captured Razorpay payments cannot be deleted here.']);
            exit;
        }
        $atcId = (int)$pmt['atc_id'];
        $oldIds = json_decode((string)($pmt['student_ids'] ?? '[]'), true);
        $oldIds = is_array($oldIds) ? array_map('intval', $oldIds) : [];

        $pdo->prepare("DELETE FROM share_payments WHERE id = ?")->execute([$paymentId]);
        $syncAdmissionsHoShare($pdo, $atcId, $oldIds);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => "Payment #{$paymentId} deleted and student HO share statuses updated."]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// Filters (validated; empty date means no bound)
$rawAtc = trim((string)($_GET['atc'] ?? 'all'));
$atcFilter = ($rawAtc !== 'all' && ctype_digit($rawAtc) && (int)$rawAtc > 0) ? (string)(int)$rawAtc : 'all';

$allowedStatuses = ['all', 'Completed', 'Pending', 'Failed', 'Cancelled'];
$rawStatus = trim((string)($_GET['status'] ?? 'all'));
$statusFilter = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : 'all';

$validDate = static function (?string $d): string {
    $d = trim((string)$d);
    if ($d === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        return '';
    }
    return $d;
};
$dateFrom = array_key_exists('date_from', $_GET) ? $validDate($_GET['date_from']) : '';
$dateTo   = array_key_exists('date_to', $_GET) ? $validDate($_GET['date_to']) : '';
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

// Get overall statistics (all time)
$stmt = $pdo->query("
    SELECT 
        COUNT(DISTINCT CASE WHEN status = 'Completed' THEN atc_id ELSE NULL END) as total_atc_paid,
        COUNT(*) as total_transactions,
        COALESCE(SUM(CASE WHEN status = 'Completed' THEN total_share_amount ELSE 0 END), 0) as total_received,
        COALESCE(SUM(CASE WHEN status = 'Completed' THEN transaction_fee ELSE 0 END), 0) as total_fees_collected,
        COALESCE(SUM(CASE WHEN status = 'Pending' THEN total_amount ELSE 0 END), 0) as pending_amount
    FROM share_payments
");
$overallStats = $stmt->fetch(PDO::FETCH_ASSOC);

// Build shared share_payments filter clauses for transactions & ATC summary subqueries
$spFilterSql = '';
$spFilterParams = [];
if ($statusFilter !== 'all') {
    $spFilterSql .= " AND sp.status = ?";
    $spFilterParams[] = $statusFilter;
}
if ($dateFrom !== '') {
    $spFilterSql .= " AND DATE(sp.created_at) >= ?";
    $spFilterParams[] = $dateFrom;
}
if ($dateTo !== '') {
    $spFilterSql .= " AND DATE(sp.created_at) <= ?";
    $spFilterParams[] = $dateTo;
}

// Get ATC-wise summary (paginated; subqueries avoid admissions x share_payments Cartesian inflation)
$atcWhere = 'WHERE 1=1';
$atcWhereParams = [];
if ($atcFilter !== 'all') {
    $atcWhere .= ' AND atc.id = ?';
    $atcWhereParams[] = (int)$atcFilter;
}

$isExportCsv = (($_GET['export'] ?? '') === 'csv');
$atcCountStmt = $pdo->prepare("SELECT COUNT(*) FROM atc_centers atc $atcWhere");
$atcCountStmt->execute($atcWhereParams);
$atcTotal = (int)$atcCountStmt->fetchColumn();
$atcPager = paginationMeta($atcTotal, paginationParams(25, 100, 'atc_page'));
$atcLimitSql = $isExportCsv ? '' : "LIMIT {$atcPager['per_page']} OFFSET {$atcPager['offset']}";

$atcSummaryQuery = "
    SELECT 
        atc.id,
        atc.name as atc_name,
        atc.district,
        dlc.name as dlc_name,
        (SELECT COUNT(*) FROM admissions a WHERE a.atc_id = atc.id AND a.status = 'Active') as total_students,
        (SELECT COUNT(*) FROM share_payments sp WHERE sp.atc_id = atc.id $spFilterSql) as payment_count,
        (SELECT COALESCE(SUM(CASE WHEN sp.status = 'Completed' THEN sp.total_share_amount ELSE 0 END), 0) FROM share_payments sp WHERE sp.atc_id = atc.id $spFilterSql) as total_paid,
        (SELECT COALESCE(SUM(CASE WHEN sp.status = 'Completed' THEN sp.transaction_fee ELSE 0 END), 0) FROM share_payments sp WHERE sp.atc_id = atc.id $spFilterSql) as fees_paid
    FROM atc_centers atc
    LEFT JOIN dlc_offices dlc ON atc.dlc_id = dlc.id
    $atcWhere
    ORDER BY total_paid DESC, atc.name ASC
    $atcLimitSql
";

$atcSummaryParams = array_merge($spFilterParams, $spFilterParams, $spFilterParams, $atcWhereParams);
$stmt = $pdo->prepare($atcSummaryQuery);
$stmt->execute($atcSummaryParams);
$atcSummary = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Accurate unique paid active student counts per ATC (avoids broken JSON_EXTRACT array counting)
foreach ($atcSummary as &$atcRow) {
    $aid = (int)$atcRow['id'];
    $paidIds = getHoSharePaidAdmissionIds($pdo, $aid);
    if (empty($paidIds)) {
        $atcRow['students_paid_count'] = 0;
        continue;
    }
    $ph = implode(',', array_fill(0, count($paidIds), '?'));
    $cntSt = $pdo->prepare("SELECT COUNT(*) FROM admissions WHERE atc_id = ? AND status = 'Active' AND id IN ($ph)");
    $cntSt->execute(array_merge([$aid], array_map('intval', array_keys($paidIds))));
    $atcRow['students_paid_count'] = (int)$cntSt->fetchColumn();
}
unset($atcRow);

// Get payment transactions
$txWhere = 'WHERE 1=1' . $spFilterSql;
$params = $spFilterParams;
if ($atcFilter !== 'all') {
    $txWhere .= ' AND sp.atc_id = ?';
    $params[] = (int)$atcFilter;
}

$countTxStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM share_payments sp
    JOIN atc_centers atc ON sp.atc_id = atc.id
    LEFT JOIN dlc_offices dlc ON atc.dlc_id = dlc.id
    $txWhere
");
$countTxStmt->execute($params);
$txPager = paginationMeta((int)$countTxStmt->fetchColumn(), paginationParams(25));
$txLimitSql = $isExportCsv ? '' : "LIMIT {$txPager['per_page']} OFFSET {$txPager['offset']}";

$transactionsQuery = "
    SELECT 
        sp.*,
        atc.name as atc_name,
        atc.district as atc_district,
        dlc.name as dlc_name
    FROM share_payments sp
    JOIN atc_centers atc ON sp.atc_id = atc.id
    LEFT JOIN dlc_offices dlc ON atc.dlc_id = dlc.id
    $txWhere
    ORDER BY sp.id DESC
    $txLimitSql
";

$stmt = $pdo->prepare($transactionsQuery);
$stmt->execute($params);
$transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

if ($isExportCsv) {
    $csvSafe = static function ($v): string {
        $s = (string)($v ?? '');
        if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
            return "'" . $s;
        }
        return $s;
    };
    $filename = 'gyanam_share_payments_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $out = fopen('php://output', 'w');
    // UTF-8 BOM for Microsoft Excel compatibility
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['ATC-wise Payment Summary']);
    fputcsv($out, [
        'Filters',
        'ATC: ' . ($atcFilter === 'all' ? 'All' : '#' . $atcFilter),
        'Status: ' . $statusFilter,
        'From: ' . ($dateFrom !== '' ? $dateFrom : 'All'),
        'To: ' . ($dateTo !== '' ? $dateTo : 'All'),
    ]);
    fputcsv($out, ['ATC Center', 'District', 'DLC Office', 'Active Students', 'Paid Students', 'Remaining', 'Progress %', 'Transactions', 'Share Paid (INR)', 'Fees Paid (INR)']);
    foreach ($atcSummary as $row) {
        $totStu = (int)$row['total_students'];
        $paidStu = (int)$row['students_paid_count'];
        $rem = max(0, $totStu - $paidStu);
        $pct = $totStu > 0 ? round(($paidStu / $totStu) * 100) : 0;
        fputcsv($out, [
            $csvSafe($row['atc_name']),
            $csvSafe($row['district']),
            $csvSafe($row['dlc_name']),
            $totStu,
            $paidStu,
            $rem,
            $pct . '%',
            (int)$row['payment_count'],
            number_format((float)$row['total_paid'], 2, '.', ''),
            number_format((float)$row['fees_paid'], 2, '.', ''),
        ]);
    }
    fputcsv($out, []);
    fputcsv($out, ['Transactions']);
    fputcsv($out, ['Payment ID', 'Date & Time', 'ATC Center', 'DLC Office', 'Students', 'Share Amount (INR)', 'Txn Fee (INR)', 'Total Amount (INR)', 'Status', 'Razorpay Payment ID', 'Failure Reason']);
    foreach ($transactions as $txn) {
        $ids = json_decode((string)($txn['student_ids'] ?? '[]'), true);
        $stuCnt = is_array($ids) ? count($ids) : 0;
        $when = (string)($txn['created_at'] ?? '');
        if (!empty($txn['paid_at']) && !preg_match('/\s00:00:00$/', (string)$txn['paid_at'])) {
            $when = (string)$txn['paid_at'];
        }
        fputcsv($out, [
            '#' . (int)$txn['id'],
            $when !== '' ? date('d-m-Y h:i A', strtotime($when)) : '',
            $csvSafe($txn['atc_name']),
            $csvSafe($txn['dlc_name']),
            $stuCnt,
            number_format((float)$txn['total_share_amount'], 2, '.', ''),
            number_format((float)$txn['transaction_fee'], 2, '.', ''),
            number_format((float)$txn['total_amount'], 2, '.', ''),
            $csvSafe($txn['status']),
            $csvSafe($txn['razorpay_payment_id'] ?? ''),
            $csvSafe($txn['failure_reason'] ?? ''),
        ]);
    }
    fclose($out);
    exit;
}

// Get ATC list for filter (active ATCs + any historical ATC with a share payment)
$stmt = $pdo->query("
    SELECT id, name
    FROM atc_centers
    WHERE status = 'Active' OR id IN (SELECT DISTINCT atc_id FROM share_payments)
    ORDER BY name
");
$atcList = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get monthly trend
$stmt = $pdo->query("
    SELECT 
        DATE_FORMAT(created_at, '%Y-%m') as month,
        COUNT(*) as transaction_count,
        SUM(CASE WHEN status = 'Completed' THEN total_share_amount ELSE 0 END) as revenue
    FROM share_payments
    WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
    GROUP BY DATE_FORMAT(created_at, '%Y-%m')
    ORDER BY month ASC
");
$monthlyTrend = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/../includes/favicon.php'; ?>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Share Payments — Admin | Gyanam India</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    

    <style>
        /* ===== CSS VARIABLES ===== */
        :root {
            --font-primary: 'Sora', sans-serif;
            --font-mono: 'JetBrains Mono', monospace;

            --color-bg: #f0f2f7;
            --color-surface: #ffffff;
            --color-surface-raised: #f8f9fc;
            --color-border: #e4e8f0;
            --color-border-strong: #cdd3e0;

            --color-text-primary: #0f1523;
            --color-text-secondary: #4a5568;
            --color-text-muted: #8896a5;

            --color-emerald: #00c48c;
            --color-emerald-dark: #00a376;
            --color-emerald-soft: #e6faf4;

            --color-indigo: #4f6ef7;
            --color-indigo-dark: #3a57e8;
            --color-indigo-soft: #eef1fe;

            --color-amber: #f59e0b;
            --color-amber-soft: #fffbeb;

            --color-rose: #f43f5e;
            --color-rose-soft: #fff1f3;

            --color-slate: #334155;
            --color-slate-soft: #f1f5f9;

            --shadow-sm: 0 1px 3px rgba(0,0,0,0.06), 0 1px 2px rgba(0,0,0,0.04);
            --shadow-md: 0 4px 16px rgba(0,0,0,0.07), 0 2px 6px rgba(0,0,0,0.04);
            --shadow-lg: 0 12px 40px rgba(0,0,0,0.10), 0 4px 12px rgba(0,0,0,0.06);
            --shadow-glow-emerald: 0 8px 24px rgba(0,196,140,0.25);
            --shadow-glow-indigo: 0 8px 24px rgba(79,110,247,0.25);

            --radius-sm: 6px;
            --radius-md: 10px;
            --radius-lg: 14px;
            --radius-xl: 20px;
            --radius-full: 9999px;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: var(--font-primary);
            background: var(--color-bg);
            color: var(--color-text-primary);
        }

        /* ===== PAGE HEADER ===== */
        .page-header-block {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 2rem;
            padding: 1.75rem 2rem;
            background: var(--color-surface);
            border-radius: var(--radius-xl);
            border: 1px solid var(--color-border);
            box-shadow: var(--shadow-sm);
        }

        .page-header-left {
            display: flex;
            align-items: center;
            gap: 1.25rem;
        }

        .page-header-icon {
            width: 52px;
            height: 52px;
            background: linear-gradient(135deg, #00c48c, #00a376);
            border-radius: var(--radius-lg);
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: var(--shadow-glow-emerald);
        }

        .page-header-icon svg {
            width: 26px;
            height: 26px;
            stroke: white;
        }

        .page-header-title {
            font-size: 1.5rem;
            font-weight: 800;
            color: var(--color-text-primary);
            letter-spacing: -0.03em;
            line-height: 1.2;
        }

        .page-header-subtitle {
            font-size: 0.875rem;
            color: var(--color-text-muted);
            margin-top: 0.2rem;
            font-weight: 400;
        }

        .page-header-right {
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .live-badge {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.5rem 1rem;
            background: var(--color-emerald-soft);
            border: 1.5px solid #b3f0de;
            border-radius: var(--radius-full);
            font-size: 0.8rem;
            font-weight: 700;
            color: var(--color-emerald-dark);
            letter-spacing: 0.02em;
        }

        .live-dot {
            width: 8px;
            height: 8px;
            background: var(--color-emerald);
            border-radius: 50%;
            animation: pulse-dot 2s infinite;
        }

        @keyframes pulse-dot {
            0%, 100% { opacity: 1; transform: scale(1); }
            50% { opacity: 0.6; transform: scale(0.85); }
        }

        /* ===== STATS GRID ===== */
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 1.25rem;
            margin-bottom: 2rem;
        }

        .kpi-card {
            background: var(--color-surface);
            border-radius: var(--radius-xl);
            padding: 1.5rem 1.75rem;
            border: 1px solid var(--color-border);
            box-shadow: var(--shadow-sm);
            position: relative;
            overflow: hidden;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .kpi-card:hover {
            transform: translateY(-3px);
            box-shadow: var(--shadow-md);
        }

        .kpi-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            border-radius: var(--radius-xl) var(--radius-xl) 0 0;
        }

        .kpi-card.emerald::before { background: linear-gradient(90deg, var(--color-emerald), #34d399); }
        .kpi-card.indigo::before { background: linear-gradient(90deg, var(--color-indigo), #818cf8); }
        .kpi-card.amber::before { background: linear-gradient(90deg, var(--color-amber), #fbbf24); }
        .kpi-card.rose::before { background: linear-gradient(90deg, var(--color-rose), #fb7185); }

        .kpi-top {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            margin-bottom: 1.25rem;
        }

        .kpi-icon {
            width: 44px;
            height: 44px;
            border-radius: var(--radius-md);
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .kpi-icon.emerald { background: var(--color-emerald-soft); }
        .kpi-icon.indigo { background: var(--color-indigo-soft); }
        .kpi-icon.amber { background: var(--color-amber-soft); }
        .kpi-icon.rose { background: var(--color-rose-soft); }

        .kpi-icon.emerald svg { stroke: var(--color-emerald-dark); }
        .kpi-icon.indigo svg { stroke: var(--color-indigo); }
        .kpi-icon.amber svg { stroke: var(--color-amber); }
        .kpi-icon.rose svg { stroke: var(--color-rose); }

        .kpi-icon svg { width: 22px; height: 22px; }

        .kpi-trend {
            font-size: 0.75rem;
            font-weight: 700;
            padding: 0.3rem 0.6rem;
            border-radius: var(--radius-full);
        }

        .kpi-trend.up { background: var(--color-emerald-soft); color: var(--color-emerald-dark); }
        .kpi-trend.neutral { background: var(--color-slate-soft); color: var(--color-text-muted); }

        .kpi-value {
            font-size: 2rem;
            font-weight: 800;
            color: var(--color-text-primary);
            letter-spacing: -0.04em;
            line-height: 1;
            margin-bottom: 0.4rem;
        }

        .kpi-label {
            font-size: 0.8rem;
            color: var(--color-text-muted);
            font-weight: 500;
            letter-spacing: 0.02em;
            text-transform: uppercase;
        }

        /* ===== FILTER PANEL ===== */
        .filter-panel {
            background: var(--color-surface);
            border-radius: var(--radius-xl);
            border: 1px solid var(--color-border);
            box-shadow: var(--shadow-sm);
            margin-bottom: 2rem;
            overflow: hidden;
        }

        .filter-panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 1.25rem 1.75rem;
            border-bottom: 1px solid var(--color-border);
            background: var(--color-surface-raised);
        }

        .filter-panel-title {
            display: flex;
            align-items: center;
            gap: 0.625rem;
            font-size: 0.9375rem;
            font-weight: 700;
            color: var(--color-text-primary);
        }

        .filter-panel-title svg {
            width: 18px;
            height: 18px;
            stroke: var(--color-indigo);
        }

        .btn-ghost {
            display: flex;
            align-items: center;
            gap: 0.4rem;
            padding: 0.5rem 1rem;
            background: transparent;
            border: 1.5px solid var(--color-border);
            border-radius: var(--radius-md);
            font-size: 0.8125rem;
            font-weight: 600;
            color: var(--color-text-secondary);
            cursor: pointer;
            font-family: var(--font-primary);
            transition: all 0.2s ease;
        }

        .btn-ghost:hover {
            background: #fff5f5;
            border-color: #fca5a5;
            color: var(--color-rose);
        }

        .filter-panel-body {
            padding: 1.5rem 1.75rem;
            display: grid;
            grid-template-columns: 2fr 1fr 1fr 1fr auto;
            gap: 1.25rem;
            align-items: end;
        }

        .filter-group {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
        }

        .filter-label {
            font-size: 0.8rem;
            font-weight: 700;
            color: var(--color-text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .form-control {
            padding: 0.75rem 1rem;
            border: 1.5px solid var(--color-border);
            border-radius: var(--radius-md);
            font-size: 0.9rem;
            background: var(--color-surface-raised);
            color: var(--color-text-primary);
            font-weight: 500;
            font-family: var(--font-primary);
            transition: all 0.2s ease;
            outline: none;
            appearance: none;
            -webkit-appearance: none;
            width: 100%;
        }

        select.form-control {
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%238896a5' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 0.75rem center;
            background-size: 16px;
            padding-right: 2.5rem;
        }

        .form-control:hover {
            border-color: var(--color-border-strong);
            background: var(--color-surface);
        }

        .form-control:focus {
            border-color: var(--color-indigo);
            background: var(--color-surface);
            box-shadow: 0 0 0 3px rgba(79,110,247,0.1);
        }

        .btn-primary {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.75rem 1.5rem;
            background: linear-gradient(135deg, var(--color-indigo), var(--color-indigo-dark));
            border: none;
            border-radius: var(--radius-md);
            color: white;
            font-size: 0.9rem;
            font-weight: 700;
            cursor: pointer;
            font-family: var(--font-primary);
            white-space: nowrap;
            transition: all 0.2s ease;
            box-shadow: var(--shadow-glow-indigo);
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 12px 32px rgba(79,110,247,0.3);
        }

        .btn-primary svg { width: 16px; height: 16px; }

        /* ===== SECTION HEADERS ===== */
        .section-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin: 2.5rem 0 1rem;
        }

        .section-head-left {
            display: flex;
            align-items: center;
            gap: 0.875rem;
        }

        .section-dot {
            width: 10px;
            height: 10px;
            border-radius: 50%;
        }

        .section-dot.emerald { background: var(--color-emerald); }
        .section-dot.indigo { background: var(--color-indigo); }
        .section-dot.amber { background: var(--color-amber); }

        .section-title {
            font-size: 1.125rem;
            font-weight: 800;
            color: var(--color-text-primary);
            letter-spacing: -0.02em;
        }

        .section-count {
            font-size: 0.8rem;
            font-weight: 600;
            padding: 0.25rem 0.625rem;
            background: var(--color-slate-soft);
            border-radius: var(--radius-full);
            color: var(--color-text-muted);
        }

        .btn-outline {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.6rem 1.25rem;
            background: var(--color-surface);
            border: 1.5px solid var(--color-border);
            border-radius: var(--radius-md);
            font-size: 0.8125rem;
            font-weight: 600;
            color: var(--color-text-secondary);
            cursor: pointer;
            font-family: var(--font-primary);
            transition: all 0.2s ease;
        }

        .btn-outline:hover {
            border-color: var(--color-indigo);
            color: var(--color-indigo);
            background: var(--color-indigo-soft);
        }

        .btn-outline svg { width: 15px; height: 15px; }

        /* ===== TABLE ===== */
        .table-wrap {
            background: var(--color-surface);
            border-radius: var(--radius-xl);
            border: 1px solid var(--color-border);
            box-shadow: var(--shadow-sm);
            overflow: hidden;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.9rem;
        }

        .data-table thead {
            background: var(--color-surface-raised);
        }

        .data-table thead th {
            padding: 1rem 1.25rem;
            text-align: left;
            font-size: 0.75rem;
            font-weight: 700;
            color: var(--color-text-muted);
            text-transform: uppercase;
            letter-spacing: 0.06em;
            border-bottom: 1px solid var(--color-border);
            white-space: nowrap;
        }

        .data-table tbody tr {
            border-bottom: 1px solid #f3f5f9;
            transition: background 0.15s ease;
        }

        .data-table tbody tr:last-child {
            border-bottom: none;
        }

        .data-table tbody tr:hover {
            background: #fafbff;
        }

        .data-table tbody td {
            padding: 1.1rem 1.25rem;
            color: var(--color-text-primary);
            font-size: 0.9rem;
        }

        /* Cell helpers */
        .cell-primary {
            font-weight: 600;
            color: var(--color-text-primary);
        }

        .cell-secondary {
            font-size: 0.8rem;
            color: var(--color-text-muted);
            margin-top: 0.15rem;
        }

        .cell-mono {
            font-family: var(--font-mono);
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--color-indigo);
        }

        .cell-amount {
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }

        .cell-amount.positive { color: var(--color-emerald-dark); }
        .cell-amount.neutral { color: var(--color-text-primary); }

        /* Progress bar */
        .progress-wrap {
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .progress-track {
            flex: 1;
            height: 6px;
            background: var(--color-border);
            border-radius: var(--radius-full);
            overflow: hidden;
            min-width: 80px;
        }

        .progress-fill {
            height: 100%;
            background: linear-gradient(90deg, var(--color-emerald), #34d399);
            border-radius: var(--radius-full);
            transition: width 0.6s cubic-bezier(0.4, 0, 0.2, 1);
        }

        .progress-text {
            font-size: 0.8rem;
            font-weight: 700;
            color: var(--color-emerald-dark);
            min-width: 40px;
            font-variant-numeric: tabular-nums;
        }

        .progress-count {
            font-weight: 700;
            color: var(--color-emerald-dark);
        }

        /* Badges */
        .badge {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.3rem 0.75rem;
            border-radius: var(--radius-full);
            font-size: 0.78rem;
            font-weight: 700;
            letter-spacing: 0.01em;
        }

        .badge-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
        }

        .badge.success { background: var(--color-emerald-soft); color: var(--color-emerald-dark); border: 1px solid #b3f0de; }
        .badge.success .badge-dot { background: var(--color-emerald); }

        .badge.warning { background: var(--color-amber-soft); color: #92400e; border: 1px solid #fde68a; }
        .badge.warning .badge-dot { background: var(--color-amber); }

        .badge.pending { background: var(--color-amber-soft); color: #92400e; border: 1px solid #fde68a; }
        .badge.pending .badge-dot { background: var(--color-amber); animation: pulse-dot 1.5s infinite; }

        .badge.failed { background: var(--color-rose-soft); color: #9f1239; border: 1px solid #fecdd3; }
        .badge.failed .badge-dot { background: var(--color-rose); }

        .badge.completed { background: var(--color-emerald-soft); color: var(--color-emerald-dark); border: 1px solid #b3f0de; }
        .badge.completed .badge-dot { background: var(--color-emerald); }

        /* Action button */
        .btn-action {
            width: 34px;
            height: 34px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--color-surface-raised);
            border: 1.5px solid var(--color-border);
            border-radius: var(--radius-md);
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .btn-action:hover {
            background: var(--color-indigo-soft);
            border-color: var(--color-indigo);
        }

        .btn-action:hover svg { stroke: var(--color-indigo); }
        .btn-action svg { width: 16px; height: 16px; stroke: var(--color-text-muted); transition: stroke 0.2s; }

        /* Empty state */
        .table-empty {
            text-align: center;
            padding: 3.5rem 2rem !important;
        }

        .empty-icon {
            width: 48px;
            height: 48px;
            background: var(--color-surface-raised);
            border-radius: var(--radius-lg);
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1rem;
            border: 1px solid var(--color-border);
        }

        .empty-icon svg { width: 24px; height: 24px; stroke: var(--color-text-muted); }
        .empty-title { font-size: 0.9rem; font-weight: 600; color: var(--color-text-secondary); }
        .empty-sub { font-size: 0.8rem; color: var(--color-text-muted); margin-top: 0.25rem; }

        /* ===== CHART ===== */
        .chart-card {
            background: var(--color-surface);
            border-radius: var(--radius-xl);
            border: 1px solid var(--color-border);
            box-shadow: var(--shadow-sm);
            padding: 1.75rem;
            margin-bottom: 2rem;
        }

        .chart-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 2rem;
        }

        .chart-area {
            display: flex;
            align-items: flex-end;
            gap: 1rem;
            height: 200px;
        }

        .chart-col {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            height: 100%;
            gap: 0.5rem;
        }

        .chart-bar-wrap {
            flex: 1;
            width: 100%;
            display: flex;
            align-items: flex-end;
            justify-content: center;
        }

        .chart-bar {
            width: 100%;
            max-width: 56px;
            background: linear-gradient(180deg, #00c48c 0%, #00a376 100%);
            border-radius: var(--radius-md) var(--radius-md) 4px 4px;
            min-height: 12px;
            position: relative;
            transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
            cursor: pointer;
        }

        .chart-bar:hover {
            filter: brightness(1.1);
            transform: scaleY(1.02);
            transform-origin: bottom;
        }

        .chart-bar-tooltip {
            position: absolute;
            top: -36px;
            left: 50%;
            transform: translateX(-50%);
            background: var(--color-slate);
            color: white;
            padding: 0.3rem 0.6rem;
            border-radius: var(--radius-sm);
            font-size: 0.75rem;
            font-weight: 700;
            white-space: nowrap;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.2s;
            font-family: var(--font-mono);
        }

        .chart-bar:hover .chart-bar-tooltip { opacity: 1; }

        .chart-bar-tooltip::after {
            content: '';
            position: absolute;
            top: 100%;
            left: 50%;
            transform: translateX(-50%);
            border: 4px solid transparent;
            border-top-color: var(--color-slate);
        }

        .chart-month {
            font-size: 0.75rem;
            font-weight: 600;
            color: var(--color-text-muted);
            text-align: center;
            white-space: nowrap;
        }

        .chart-txns {
            font-size: 0.7rem;
            color: var(--color-text-muted);
            text-align: center;
        }

        /* ===== MODAL ===== */
        .modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(15, 21, 35, 0.5);
            backdrop-filter: blur(4px);
            z-index: 1000;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
        }

        .modal-overlay.active {
            display: flex;
        }

        .modal-panel {
            background: var(--color-surface);
            border-radius: var(--radius-xl);
            border: 1px solid var(--color-border);
            box-shadow: var(--shadow-lg);
            width: 100%;
            max-width: 760px;
            max-height: 85vh;
            display: flex;
            flex-direction: column;
            animation: modalIn 0.25s cubic-bezier(0.34, 1.56, 0.64, 1);
        }

        @keyframes modalIn {
            from { opacity: 0; transform: scale(0.95) translateY(8px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }

        .modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 1.25rem 1.75rem;
            border-bottom: 1px solid var(--color-border);
        }

        .modal-header-left {
            display: flex;
            align-items: center;
            gap: 0.875rem;
        }

        .modal-icon {
            width: 40px;
            height: 40px;
            background: var(--color-indigo-soft);
            border-radius: var(--radius-md);
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .modal-icon svg { width: 20px; height: 20px; stroke: var(--color-indigo); }

        .modal-title {
            font-size: 1.0625rem;
            font-weight: 800;
            color: var(--color-text-primary);
            letter-spacing: -0.02em;
        }

        .modal-subtitle {
            font-size: 0.8rem;
            color: var(--color-text-muted);
        }

        .btn-close {
            width: 34px;
            height: 34px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--color-surface-raised);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-md);
            cursor: pointer;
            transition: all 0.2s;
        }

        .btn-close:hover { background: var(--color-rose-soft); border-color: #fca5a5; }
        .btn-close:hover svg { stroke: var(--color-rose); }
        .btn-close svg { width: 16px; height: 16px; stroke: var(--color-text-muted); }

        .modal-body {
            padding: 1.75rem;
            overflow-y: auto;
            flex: 1;
        }

        .modal-footer {
            padding: 1.25rem 1.75rem;
            border-top: 1px solid var(--color-border);
            display: flex;
            justify-content: flex-end;
        }

        /* Modal Content */
        .detail-section {
            margin-bottom: 1.75rem;
        }

        .detail-section-title {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-size: 0.8rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: var(--color-text-muted);
            margin-bottom: 1rem;
            padding-bottom: 0.625rem;
            border-bottom: 1px solid var(--color-border);
        }

        .detail-section-title svg { width: 16px; height: 16px; }

        .detail-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1rem;
        }

        .detail-item {
            background: var(--color-surface-raised);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-md);
            padding: 0.875rem 1rem;
        }

        .detail-item.wide {
            grid-column: 1 / -1;
        }

        .detail-item-label {
            font-size: 0.75rem;
            color: var(--color-text-muted);
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin-bottom: 0.35rem;
        }

        .detail-item-value {
            font-size: 0.9375rem;
            font-weight: 700;
            color: var(--color-text-primary);
        }

        .detail-item-value.mono {
            font-family: var(--font-mono);
            font-size: 0.85rem;
        }

        .detail-item-value.positive { color: var(--color-emerald-dark); }

        /* Student list in modal */
        .student-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
            gap: 0.625rem;
        }

        .student-chip {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.625rem 0.875rem;
            background: var(--color-surface-raised);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-md);
        }

        .student-chip-num {
            width: 22px;
            height: 22px;
            background: var(--color-indigo-soft);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.7rem;
            font-weight: 800;
            color: var(--color-indigo);
            flex-shrink: 0;
        }

        .student-chip-id {
            font-size: 0.8125rem;
            font-weight: 600;
            color: var(--color-text-secondary);
            font-family: var(--font-mono);
        }

        /* Loading */
        .loading-state {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 3rem;
            gap: 0.875rem;
        }

        .spinner {
            width: 36px;
            height: 36px;
            border: 3px solid var(--color-border);
            border-top-color: var(--color-indigo);
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
        }

        @keyframes spin { to { transform: rotate(360deg); } }

        /* ===== RESPONSIVE ===== */
        @media (max-width: 1280px) {
            .kpi-grid { grid-template-columns: repeat(2, 1fr); }
        }

        @media (max-width: 1024px) {
            .filter-panel-body {
                grid-template-columns: 1fr 1fr;
            }
        }

        @media (max-width: 768px) {
            .kpi-grid { grid-template-columns: 1fr; }
            .filter-panel-body { grid-template-columns: 1fr; }
            .page-header-block { flex-direction: column; align-items: flex-start; gap: 1rem; }
            .detail-grid { grid-template-columns: 1fr 1fr; }
        }

        @media print {
            .sidebar, .top-header, .filter-panel, .btn-action, .btn-outline, .btn-export, .modal-overlay { display: none !important; }
            .main-content { margin-left: 0 !important; }
            .kpi-card { box-shadow: none; border: 1px solid #ccc; }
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
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                </button>
                <div class="header-greeting">
                    <h2>Share Payments</h2>
                    <p>Track & manage ATC share payments</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div class="page-content">

            <!-- Page Header -->
            <div class="page-header-block">
                <div class="page-header-left">
                    <div class="page-header-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                    </div>
                    <div>
                        <h1 class="page-title">Share Payments</h1>
                        <p class="page-sub">Track &amp; manage ATC share payments</p>
                    </div>
                </div>
                <div class="page-header-actions" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center">
                    <button type="button" class="btn-outline" onclick="healAllRazorpay()" title="Scan Razorpay for captured payments and mark Completed">↻ Sync from Razorpay</button>
                    <a href="record_cash_share.php" class="btn-primary" style="text-decoration:none">Record Cash / UPI Receipt</a>
                </div>
            </div>

            <div class="filter-panel" style="margin-bottom:1.5rem;padding:1.25rem 1.75rem">
                <div style="display:flex;gap:.75rem;flex-wrap:wrap;align-items:flex-end">
                    <div style="flex:1;min-width:220px">
                        <label for="link-rzp-pay-id" style="display:block;margin-bottom:.35rem;font-size:.75rem;font-weight:700;color:var(--color-text-secondary)">Link Razorpay payment id (pay_…)</label>
                        <input type="text" id="link-rzp-pay-id" class="form-control" placeholder="pay_xxxxxxxx from Razorpay Dashboard">
                    </div>
                    <div style="width:140px">
                        <label for="link-local-pay-id" style="display:block;margin-bottom:.35rem;font-size:.75rem;font-weight:700;color:var(--color-text-secondary)">Local # (optional)</label>
                        <input type="number" id="link-local-pay-id" class="form-control" placeholder="e.g. 8">
                    </div>
                    <button type="button" class="btn-primary" onclick="linkRazorpayPaymentId()">Mark Completed</button>
                </div>
                <p style="margin:.75rem 0 0;font-size:.8rem;line-height:1.5;color:var(--color-text-muted)">
                    If money is in the bank but status is Cancelled: open Razorpay Dashboard → Payments → copy <strong>pay_…</strong> id, paste here.
                    Or use <strong>Record Cash / UPI Receipt</strong> with the PhonePe UTR for that ATC student.
                </p>
            </div>

            <!-- KPI Grid -->
            <div class="kpi-grid">
                <div class="kpi-card emerald">
                    <div class="kpi-top">
                        <div class="kpi-icon emerald">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                        </div>
                        <span class="kpi-trend up">↑ Share</span>
                    </div>
                    <div class="kpi-value">₹<?= number_format($overallStats['total_received'], 0) ?></div>
                    <div class="kpi-label">Total Received</div>
                </div>

                <div class="kpi-card indigo">
                    <div class="kpi-top">
                        <div class="kpi-icon indigo">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c0 2 2 3 6 3s6-1 6-3v-5"/></svg>
                        </div>
                        <span class="kpi-trend neutral">Centers</span>
                    </div>
                    <div class="kpi-value"><?= $overallStats['total_atc_paid'] ?></div>
                    <div class="kpi-label">ATCs Paid</div>
                </div>

                <div class="kpi-card amber">
                    <div class="kpi-top">
                        <div class="kpi-icon amber">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                        </div>
                        <span class="kpi-trend neutral">All time</span>
                    </div>
                    <div class="kpi-value"><?= $overallStats['total_transactions'] ?></div>
                    <div class="kpi-label">Total Transactions</div>
                </div>

                <div class="kpi-card rose">
                    <div class="kpi-top">
                        <div class="kpi-icon rose">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                        </div>
                        <span class="kpi-trend neutral">Fees</span>
                    </div>
                    <div class="kpi-value">₹<?= number_format($overallStats['total_fees_collected'], 0) ?></div>
                    <div class="kpi-label">Transaction Fees</div>
                </div>
            </div>

            <!-- Filters -->
            <div class="filter-panel">
                <div class="filter-panel-header">
                    <span class="filter-panel-title">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                        Filter Payments
                    </span>
                    <button type="button" class="btn-ghost" onclick="window.location.href='share_payments'">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px;"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>
                        Reset Filters
                    </button>
                </div>
                <form method="GET" action="share_payments" class="filter-panel-body">
                    <div class="filter-group">
                        <label class="filter-label">ATC Center</label>
                        <select name="atc" class="form-control">
                            <option value="all" <?= $atcFilter === 'all' ? 'selected' : '' ?>>All ATC Centers</option>
                            <?php foreach ($atcList as $atc): ?>
                                <option value="<?= (int)$atc['id'] ?>" <?= $atcFilter === (string)(int)$atc['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($atc['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label class="filter-label">Status</label>
                        <select name="status" class="form-control">
                            <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Status</option>
                            <option value="Completed" <?= $statusFilter === 'Completed' ? 'selected' : '' ?>>Completed</option>
                            <option value="Pending" <?= $statusFilter === 'Pending' ? 'selected' : '' ?>>Pending</option>
                            <option value="Failed" <?= $statusFilter === 'Failed' ? 'selected' : '' ?>>Failed</option>
                            <option value="Cancelled" <?= $statusFilter === 'Cancelled' ? 'selected' : '' ?>>Cancelled</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label class="filter-label">From Date</label>
                        <input type="date" name="date_from" class="form-control" value="<?= htmlspecialchars($dateFrom, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="filter-group">
                        <label class="filter-label">To Date</label>
                        <input type="date" name="date_to" class="form-control" value="<?= htmlspecialchars($dateTo, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <button type="submit" class="btn-primary">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                        Apply
                    </button>
                </form>
            </div>

            <!-- Transactions Section -->
            <div class="section-head">
                <div class="section-head-left">
                    <span class="section-dot emerald"></span>
                    <h2 class="section-title">All Transactions</h2>
                    <span class="section-count"><?= (int)$txPager['total'] ?> total</span>
                </div>
                <button class="btn-outline" onclick="exportToExcel()">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Export Excel
                </button>
            </div>

            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Payment ID</th>
                            <th>Date &amp; Time</th>
                            <th>ATC Center</th>
                            <th>Students</th>
                            <th>Share Amount</th>
                            <th>Txn Fee</th>
                            <th>Total</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($transactions)): ?>
                            <tr>
                                <td colspan="9" class="table-empty">
                                    <div class="empty-icon">
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                                    </div>
                                    <div class="empty-title">No transactions found</div>
                                    <div class="empty-sub">Try adjusting your filters.</div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($transactions as $txn):
                                $studentIds = json_decode((string)($txn['student_ids'] ?? '[]'), true);
                                if (!is_array($studentIds)) {
                                    $studentIds = [];
                                }
                                $statusClass = strtolower((string)$txn['status']);
                            ?>
                                <tr>
                                    <td><span class="cell-mono">#<?= $txn['id'] ?></span></td>
                                    <td>
                                        <?php
                                        // Prefer paid_at when it has a real clock time (not midnight from date-only forms)
                                        $txnWhen = $txn['created_at'] ?? '';
                                        if (!empty($txn['paid_at']) && !preg_match('/\s00:00:00$/', (string)$txn['paid_at'])) {
                                            $txnWhen = $txn['paid_at'];
                                        }
                                        ?>
                                        <div class="cell-primary"><?= date('d M Y', strtotime($txnWhen)) ?></div>
                                        <div class="cell-secondary"><?= date('h:i A', strtotime($txnWhen)) ?></div>
                                    </td>
                                    <td>
                                        <div class="cell-primary"><?= htmlspecialchars($txn['atc_name']) ?></div>
                                        <div class="cell-secondary"><?= htmlspecialchars($txn['dlc_name']) ?></div>
                                    </td>
                                    <td><strong><?= count($studentIds) ?></strong></td>
                                    <td class="cell-amount positive">₹<?= number_format($txn['total_share_amount'], 0) ?></td>
                                    <td class="cell-amount neutral">₹<?= number_format($txn['transaction_fee'], 0) ?></td>
                                    <td class="cell-amount neutral"><strong>₹<?= number_format($txn['total_amount'], 0) ?></strong></td>
                                    <td>
                                        <span class="badge <?= $statusClass ?>">
                                            <span class="badge-dot"></span>
                                            <?= $txn['status'] ?>
                                        </span>
                                        <?php if (!empty($txn['failure_reason']) && in_array($txn['status'], ['Cancelled','Failed'], true)): ?>
                                            <div class="cell-secondary" style="max-width:160px;margin-top:.2rem" title="<?= htmlspecialchars($txn['failure_reason']) ?>">
                                                <?= htmlspecialchars(mb_strimwidth($txn['failure_reason'], 0, 42, '…')) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="white-space:nowrap">
                                        <?php $isRzpCapturedRow = str_starts_with((string)($txn['razorpay_payment_id'] ?? ''), 'pay_'); ?>
                                        <button class="btn-action" onclick="viewTransactionDetails(<?= (int)$txn['id'] ?>)" title="View Details">
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        </button>
                                        <button type="button" class="btn-action" onclick="openEditSharePayment(<?= (int)$txn['id'] ?>)" title="<?= $isRzpCapturedRow ? 'Edit Remarks' : 'Edit Payment' ?>">
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                        </button>
                                        <?php if (!$isRzpCapturedRow): ?>
                                        <button type="button" class="btn-action" style="color:#be123c" onclick="deleteSharePayment(<?= (int)$txn['id'] ?>)" title="Delete / Void Payment">
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                                        </button>
                                        <?php endif; ?>
                                        <?php if (in_array($txn['status'], ['Cancelled', 'Failed', 'Pending'], true) && !empty($txn['razorpay_order_id'])): ?>
                                        <button type="button" class="btn-action" onclick="reconcileRazorpayPayment(<?= (int)$txn['id'] ?>, this)" title="Check Razorpay &amp; mark Completed if paid">
                                            ↻
                                        </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= renderPagination($txPager, 'transactions') ?>

            <!-- ATC Summary Section -->
            <div class="section-head">
                <div class="section-head-left">
                    <span class="section-dot indigo"></span>
                    <h2 class="section-title">ATC-wise Payment Summary</h2>
                    <span class="section-count"><?= (int)$atcPager['total'] ?> centers</span>
                </div>
            </div>

            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>ATC Center</th>
                            <th>DLC Office</th>
                            <th>Total Students</th>
                            <th>Payment Progress</th>
                            <th>Remaining</th>
                            <th>Txns</th>
                            <th>Total Paid</th>
                            <th>Fees</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($atcSummary)): ?>
                            <tr>
                                <td colspan="9" class="table-empty">
                                    <div class="empty-icon">
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c0 2 2 3 6 3s6-1 6-3v-5"/></svg>
                                    </div>
                                    <div class="empty-title">No records found</div>
                                    <div class="empty-sub">No ATC payment data available.</div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($atcSummary as $atc):
                                $remaining = max(0, (int)$atc['total_students'] - (int)$atc['students_paid_count']);
                                $paymentRate = $atc['total_students'] > 0 ? ($atc['students_paid_count'] / $atc['total_students']) * 100 : 0;
                            ?>
                                <tr>
                                    <td>
                                        <div class="cell-primary"><?= htmlspecialchars($atc['atc_name']) ?></div>
                                        <div class="cell-secondary"><?= htmlspecialchars($atc['district']) ?></div>
                                    </td>
                                    <td><?= htmlspecialchars($atc['dlc_name']) ?></td>
                                    <td><strong><?= $atc['total_students'] ?></strong></td>
                                    <td>
                                        <div class="progress-wrap">
                                            <span class="progress-count"><?= $atc['students_paid_count'] ?></span>
                                            <div class="progress-track">
                                                <div class="progress-fill" style="width: <?= min($paymentRate, 100) ?>%;"></div>
                                            </div>
                                            <span class="progress-text"><?= number_format($paymentRate, 0) ?>%</span>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($remaining > 0): ?>
                                            <span class="badge warning"><span class="badge-dot"></span><?= $remaining ?> pending</span>
                                        <?php else: ?>
                                            <span class="badge success"><span class="badge-dot"></span>All paid</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= $atc['payment_count'] ?></td>
                                    <td class="cell-amount positive">₹<?= number_format($atc['total_paid'], 0) ?></td>
                                    <td class="cell-amount neutral">₹<?= number_format($atc['fees_paid'], 0) ?></td>
                                    <td>
                                        <button class="btn-action" onclick="viewATCDetails(<?= $atc['id'] ?>)" title="View Details">
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= renderPagination($atcPager, 'ATC centers') ?>

            <!-- Monthly Trend -->
            <?php if (!empty($monthlyTrend)): ?>
            <div class="section-head">
                <div class="section-head-left">
                    <span class="section-dot amber"></span>
                    <h2 class="section-title">Monthly Revenue Trend</h2>
                    <span class="section-count">Last 6 months</span>
                </div>
            </div>

            <div class="chart-card">
                <div class="chart-area">
                    <?php
                    $maxRevenue = max(array_column($monthlyTrend, 'revenue'));
                    foreach ($monthlyTrend as $month):
                        $pct = $maxRevenue > 0 ? ($month['revenue'] / $maxRevenue) * 100 : 0;
                        $monthName = date('M Y', strtotime($month['month'] . '-01'));
                        $barHeight = max(12, round($pct * 1.6)); // scale to 160px max
                    ?>
                        <div class="chart-col">
                            <div class="chart-bar-wrap">
                                <div class="chart-bar" style="height: <?= $barHeight ?>px;">
                                    <div class="chart-bar-tooltip">₹<?= number_format($month['revenue'] / 1000, 1) ?>K</div>
                                </div>
                            </div>
                            <div class="chart-month"><?= $monthName ?></div>
                            <div class="chart-txns"><?= $month['transaction_count'] ?> txns</div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

        </div><!-- /page-content -->
    </main>
</div>

<!-- Transaction Detail Modal -->
<div class="modal-overlay" id="transactionModal">
    <div class="modal-panel">
        <div class="modal-header">
            <div class="modal-header-left">
                <div class="modal-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                </div>
                <div>
                    <div class="modal-title" id="modalTitle">Transaction Details</div>
                    <div class="modal-subtitle" id="modalSubtitle">Payment information &amp; student list</div>
                </div>
            </div>
            <button class="btn-close" onclick="closeModal()" aria-label="Close">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>
        <div class="modal-body" id="modalBody">
            <div class="loading-state">
                <div class="spinner"></div>
                <span style="font-size: 0.875rem; color: var(--color-text-muted);">Loading details…</span>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn-ghost" onclick="closeModal()">Close</button>
        </div>
    </div>
</div>

<!-- Edit Share Payment Modal -->
<div class="modal-overlay" id="editShareModal">
    <div class="modal-panel" style="max-width:680px">
        <div class="modal-header">
            <div class="modal-header-left">
                <div>
                    <div class="modal-title" id="editShareTitle">Edit Payment</div>
                    <div class="modal-subtitle" id="editShareSubtitle">Modify offline share payment or update remarks</div>
                </div>
            </div>
            <button class="btn-close" onclick="closeEditShareModal()" aria-label="Close">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="esp_id">
            <div id="esp_rzp_notice" style="display:none;background:#eff6ff;border:1px solid #bfdbfe;color:#1e3a8a;padding:.65rem .85rem;border-radius:8px;font-size:.8rem;margin-bottom:1rem">
                This is a captured Razorpay payment. Amounts, status, and linked students are locked for audit integrity; only remarks can be edited.
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:.85rem;margin-bottom:.85rem">
                <div class="filter-group">
                    <label class="filter-label">Share Amount (₹)</label>
                    <input type="number" step="0.01" min="0.01" id="esp_share" class="form-control">
                </div>
                <div class="filter-group">
                    <label class="filter-label">Transaction Fee (₹)</label>
                    <input type="number" step="0.01" min="0" id="esp_fee" class="form-control">
                </div>
                <div class="filter-group">
                    <label class="filter-label">Payment Mode</label>
                    <select id="esp_mode" class="form-control">
                        <option value="Cash">Cash</option>
                        <option value="Bank Transfer">Bank Transfer</option>
                        <option value="UPI">UPI</option>
                        <option value="Cheque">Cheque</option>
                        <option value="Razorpay">Razorpay</option>
                        <option value="Online">Online</option>
                    </select>
                </div>
                <div class="filter-group">
                    <label class="filter-label">Status</label>
                    <select id="esp_status" class="form-control">
                        <option value="Completed">Completed</option>
                        <option value="Pending">Pending</option>
                        <option value="Failed">Failed</option>
                        <option value="Cancelled">Cancelled</option>
                    </select>
                </div>
                <div class="filter-group">
                    <label class="filter-label">Paid Date</label>
                    <input type="date" id="esp_date" class="form-control">
                </div>
                <div class="filter-group">
                    <label class="filter-label">Remarks</label>
                    <input type="text" id="esp_remarks" class="form-control" placeholder="Reference / notes">
                </div>
            </div>
            <div id="esp_students_wrap" style="margin-top:.75rem">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.4rem;gap:.5rem;flex-wrap:wrap">
                    <label class="filter-label" style="margin:0">Linked Students</label>
                    <button type="button" class="btn-outline" style="padding:.3rem .65rem;font-size:.75rem" onclick="recalcShareFromChecked()">Recalc Share from Selected</button>
                </div>
                <div id="esp_students_list" style="max-height:220px;overflow-y:auto;border:1px solid var(--color-border);border-radius:10px;padding:.5rem;background:var(--color-surface-raised)">
                    <div style="padding:.75rem;color:var(--color-text-muted);font-size:.82rem">Loading students…</div>
                </div>
            </div>
        </div>
        <div class="modal-footer" style="justify-content:space-between">
            <button type="button" class="btn-ghost" onclick="closeEditShareModal()">Cancel</button>
            <button type="button" class="btn-primary" id="esp_save_btn" onclick="saveEditSharePayment()">Save Changes</button>
        </div>
    </div>
</div>

<?= csrfScriptTag() ?>
<script src="../assets/js/csrf.js"></script>
<script src="../assets/js/dashboard.js"></script>
<script>
const transactions = <?= json_encode($transactions) ?>;
function escHtml(v) {
    return String(v ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
}
function portalFd() {
    const fd = (typeof portalFormData === 'function') ? portalFormData() : new FormData();
    if (typeof gyanamAppendCsrf === 'function') gyanamAppendCsrf(fd);
    return fd;
}

function exportToExcel() {
    const params = new URLSearchParams(window.location.search);
    params.set('export', 'csv');
    params.delete('page');
    params.delete('atc_page');
    window.location.href = `share_payments?${params.toString()}`;
}

function viewATCDetails(atcId) {
    window.location.href = `atc_centers.php?action=view&id=${atcId}`;
}

function viewTransactionDetails(txnId) {
    const txn = transactions.find(t => t.id == txnId);
    if (!txn) return;

    const studentIds = JSON.parse(txn.student_ids || '[]');
    const statusClass = txn.status.toLowerCase();

    document.getElementById('modalTitle').textContent = `Transaction #${txn.id}`;
    document.getElementById('modalSubtitle').textContent = `${txn.atc_name} · ${studentIds.length} students`;
    
    // Set loading state
    document.getElementById('modalBody').innerHTML = `
        <div class="loading-state">
            <div class="spinner"></div>
            <span style="font-size: 0.875rem; color: var(--color-text-muted);">Loading details…</span>
        </div>
    `;
    document.getElementById('transactionModal').classList.add('active');

    // Fetch actual student details
    const stuFd = portalFd();
    stuFd.append('action', 'get_payment_students');
    stuFd.append('payment_id', String(txnId));
    fetch('share_payments.php', {
        method: 'POST',
        body: stuFd
    })
    .then(r => r.json())
    .then(res => {
        let studentsHtml = '';
        if (!res.success) {
            studentsHtml = `<div style="padding:1rem;color:#dc2626">${escHtml(res.message || 'Failed to load')}</div>`;
        } else if (res.students.length === 0) {
            studentsHtml = `<div style="padding:1rem;color:var(--color-text-muted)">No students found.</div>`;
        } else {
            studentsHtml = res.students.map((s, i) => `
                <div class="student-item" style="display:flex; justify-content:space-between; align-items:center; padding: 0.8rem 1rem; border-bottom: 1px solid var(--color-border); background: var(--color-surface-raised); border-radius: var(--radius-md); margin-bottom: 0.5rem;">
                    <div>
                        <div style="font-weight:700; color:var(--color-text-primary); font-size:0.9rem;">${i+1}. ${escHtml(s.student_name)}</div>
                        <div style="font-size:0.75rem; color:var(--color-text-muted); font-family:var(--font-mono); margin-top:0.2rem;">${escHtml(s.roll_no)} &bull; ${escHtml(s.registration_id)} &bull; ${escHtml(s.course)}</div>
                    </div>
                    <div style="font-weight:700; color:var(--color-emerald-dark);">₹${parseFloat(s.share_amount || 0).toFixed(2)}</div>
                </div>
            `).join('');
        }

        const html = `
            <div class="detail-section">
                <div class="detail-section-title">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                    Payment Information
                </div>
                <div class="detail-grid">
                    <div class="detail-item">
                        <div class="detail-item-label">Payment ID</div>
                        <div class="detail-item-value mono">#${txn.id}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item-label">Status</div>
                        <div class="detail-item-value">
                            <span class="badge ${statusClass}"><span class="badge-dot"></span>${txn.status}</span>
                        </div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item-label">ATC Center</div>
                        <div class="detail-item-value">${txn.atc_name}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item-label">DLC Office</div>
                        <div class="detail-item-value">${txn.dlc_name || '—'}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item-label">Created</div>
                        <div class="detail-item-value">${new Date(txn.created_at).toLocaleString('en-IN')}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item-label">Paid At</div>
                        <div class="detail-item-value">${txn.paid_at ? new Date(txn.paid_at).toLocaleString('en-IN') : '—'}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item-label">Share Amount</div>
                        <div class="detail-item-value positive">₹${Number(txn.total_share_amount).toLocaleString('en-IN')}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item-label">Transaction Fee</div>
                        <div class="detail-item-value">₹${Number(txn.transaction_fee).toLocaleString('en-IN')}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-item-label">Total Amount</div>
                        <div class="detail-item-value positive"><strong>₹${Number(txn.total_amount).toLocaleString('en-IN')}</strong></div>
                    </div>
                    ${txn.razorpay_payment_id ? `
                    <div class="detail-item wide">
                        <div class="detail-item-label">Razorpay Payment ID</div>
                        <div class="detail-item-value mono">${txn.razorpay_payment_id}</div>
                    </div>` : ''}
                </div>
            </div>

            <div class="detail-section">
                <div class="detail-section-title">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    Students Included (${studentIds.length})
                </div>
                <div style="max-height: 250px; overflow-y: auto; padding-right: 0.5rem;">
                    ${studentsHtml}
                </div>
            </div>
        `;

        document.getElementById('modalBody').innerHTML = html;
    }).catch(err => {
        document.getElementById('modalBody').innerHTML = `<div style="padding:2rem; text-align:center; color:#dc2626;">Failed to fetch details.</div>`;
    });
}

function closeModal() {
    document.getElementById('transactionModal').classList.remove('active');
}

function closeEditShareModal() {
    document.getElementById('editShareModal').classList.remove('active');
}

let espStudentsCache = [];
let espIsRzpCaptured = false;

function openEditSharePayment(txnId) {
    const txn = transactions.find(t => t.id == txnId);
    if (!txn) return;
    espIsRzpCaptured = String(txn.razorpay_payment_id || '').startsWith('pay_');

    document.getElementById('esp_id').value = txn.id;
    document.getElementById('editShareTitle').textContent = `Edit Payment #${txn.id}`;
    document.getElementById('editShareSubtitle').textContent = `${txn.atc_name || ''}`;
    document.getElementById('esp_share').value = Number(txn.total_share_amount || 0).toFixed(2);
    document.getElementById('esp_fee').value = Number(txn.transaction_fee || 0).toFixed(2);
    document.getElementById('esp_mode').value = txn.payment_mode || (espIsRzpCaptured ? 'Online' : 'Cash');
    document.getElementById('esp_status').value = txn.status || 'Completed';
    const rawDate = String(txn.paid_at || txn.created_at || '').slice(0, 10);
    document.getElementById('esp_date').value = /^\d{4}-\d{2}-\d{2}$/.test(rawDate) ? rawDate : '';
    document.getElementById('esp_remarks').value = txn.remarks || '';

    document.getElementById('esp_rzp_notice').style.display = espIsRzpCaptured ? '' : 'none';
    ['esp_share', 'esp_fee', 'esp_mode', 'esp_status', 'esp_date'].forEach(id => {
        document.getElementById(id).disabled = espIsRzpCaptured;
    });
    document.getElementById('esp_students_wrap').style.display = espIsRzpCaptured ? 'none' : '';
    document.getElementById('editShareModal').classList.add('active');

    if (espIsRzpCaptured) return;

    const listEl = document.getElementById('esp_students_list');
    listEl.innerHTML = '<div style="padding:.75rem;color:var(--color-text-muted);font-size:.82rem">Loading students…</div>';
    espStudentsCache = [];
    const fd = portalFd();
    fd.append('action', 'get_atc_students_for_edit');
    fd.append('payment_id', String(txnId));
    fetch('share_payments.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (!res.success) {
                listEl.innerHTML = `<div style="padding:.75rem;color:#dc2626">${escHtml(res.message || 'Could not load students')}</div>`;
                return;
            }
            espStudentsCache = res.students || [];
            if (!espStudentsCache.length) {
                listEl.innerHTML = '<div style="padding:.75rem;color:var(--color-text-muted);font-size:.82rem">No active students in this ATC.</div>';
                return;
            }
            listEl.innerHTML = espStudentsCache.map(s => `
                <label style="display:flex;align-items:center;gap:.55rem;padding:.45rem .55rem;border-bottom:1px solid var(--color-border);font-size:.82rem;opacity:${s.paid_other ? '0.55' : '1'};cursor:${s.paid_other ? 'not-allowed' : 'pointer'}">
                    <input type="checkbox" class="esp-stu-cb" value="${s.id}" data-amt="${Number(s.share_amount || 0)}" ${s.selected ? 'checked' : ''} ${s.paid_other ? 'disabled' : ''}>
                    <span style="flex:1"><strong>${escHtml(s.name)}</strong> <span style="color:var(--color-text-muted);font-family:var(--font-mono);font-size:.74rem">${escHtml(s.roll_no)} · ${escHtml(s.course)}</span>${s.paid_other ? ' <span style="color:#b45309;font-size:.72rem">(paid in another txn)</span>' : ''}</span>
                    <span style="font-weight:700;color:#059669;font-family:var(--font-mono)">₹${Number(s.share_amount || 0).toFixed(0)}</span>
                </label>
            `).join('');
        })
        .catch(() => {
            listEl.innerHTML = '<div style="padding:.75rem;color:#dc2626">Failed to load students.</div>';
        });
}

function recalcShareFromChecked() {
    let sum = 0;
    document.querySelectorAll('.esp-stu-cb:checked').forEach(cb => {
        sum += parseFloat(cb.dataset.amt || '0') || 0;
    });
    document.getElementById('esp_share').value = sum.toFixed(2);
}

async function saveEditSharePayment() {
    const id = document.getElementById('esp_id').value;
    const btn = document.getElementById('esp_save_btn');
    btn.disabled = true;
    try {
        const fd = portalFd();
        fd.append('action', 'edit_share_payment');
        fd.append('payment_id', id);
        fd.append('remarks', document.getElementById('esp_remarks').value.trim());
        if (!espIsRzpCaptured) {
            fd.append('total_share_amount', document.getElementById('esp_share').value);
            fd.append('transaction_fee', document.getElementById('esp_fee').value || '0');
            fd.append('payment_mode', document.getElementById('esp_mode').value);
            fd.append('status', document.getElementById('esp_status').value);
            fd.append('paid_at', document.getElementById('esp_date').value);
            if (espStudentsCache.length > 0) {
                const selectedIds = Array.from(document.querySelectorAll('.esp-stu-cb:checked')).map(cb => parseInt(cb.value, 10));
                fd.append('student_ids_json', JSON.stringify(selectedIds));
            }
        }
        const res = await (await fetch('share_payments.php', { method: 'POST', body: fd })).json();
        alert(res.message || (res.success ? 'Updated' : 'Failed'));
        if (res.success) location.reload();
    } catch (e) {
        alert('Network error: ' + e.message);
    } finally {
        btn.disabled = false;
    }
}

async function deleteSharePayment(paymentId) {
    if (!confirm(`Delete payment #${paymentId}?\n\nAny students covered only by this payment will return to unpaid HO share status.`)) return;
    try {
        const fd = portalFd();
        fd.append('action', 'delete_share_payment');
        fd.append('payment_id', String(paymentId));
        const res = await (await fetch('share_payments.php', { method: 'POST', body: fd })).json();
        alert(res.message || (res.success ? 'Deleted' : 'Failed'));
        if (res.success) location.reload();
    } catch (e) {
        alert('Network error: ' + e.message);
    }
}

async function reconcileRazorpayPayment(paymentId, btn) {
    if (!confirm('Check Razorpay for payment #' + paymentId + ' and mark Completed if money was captured?')) return;
    const prev = btn ? btn.textContent : '';
    if (btn) { btn.disabled = true; btn.textContent = '…'; }
    try {
        const fd = portalFd();
        fd.append('action', 'reconcile_razorpay');
        fd.append('payment_id', paymentId);
        const res = await (await fetch('share_payments.php', { method: 'POST', body: fd })).json();
        alert(res.message || (res.completed ? 'Completed' : 'Not completed'));
        if (res.completed) location.reload();
    } catch (e) {
        alert('Network error: ' + e.message);
    } finally {
        if (btn) { btn.disabled = false; btn.textContent = prev || '↻'; }
    }
}

async function linkRazorpayPaymentId() {
    const rzp = (document.getElementById('link-rzp-pay-id')?.value || '').trim();
    const local = (document.getElementById('link-local-pay-id')?.value || '').trim();
    if (!rzp) { alert('Paste Razorpay payment id (pay_…)'); return; }
    try {
        const fd = portalFd();
        fd.append('action', 'link_razorpay_payment');
        fd.append('razorpay_payment_id', rzp);
        if (local) fd.append('local_payment_id', local);
        const res = await (await fetch('share_payments.php', { method: 'POST', body: fd })).json();
        alert(res.message || 'Done');
        if (res.completed) location.reload();
    } catch (e) {
        alert('Network error: ' + e.message);
    }
}

async function healAllRazorpay() {
    if (!confirm('Scan recent Razorpay captures and mark matching share payments as Completed?')) return;
    try {
        const fd = portalFd();
        fd.append('action', 'heal_razorpay_payments');
        const res = await (await fetch('share_payments.php', { method: 'POST', body: fd })).json();
        alert(res.message || 'Done');
        if ((res.completed_ids || []).length) location.reload();
    } catch (e) {
        alert('Network error: ' + e.message);
    }
}

document.getElementById('transactionModal').addEventListener('click', function(e) {
    if (e.target === this) closeModal();
});
document.getElementById('editShareModal').addEventListener('click', function(e) {
    if (e.target === this) closeEditShareModal();
});

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') { closeModal(); closeEditShareModal(); }
});
</script>

</body>
</html>