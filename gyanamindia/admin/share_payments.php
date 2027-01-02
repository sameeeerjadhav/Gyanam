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
        $txnStmt = $pdo->prepare("
            SELECT sp.*, atc.name AS atc_name, atc.district AS atc_district, dlc.name AS dlc_name
            FROM share_payments sp
            JOIN atc_centers atc ON sp.atc_id = atc.id
            LEFT JOIN dlc_offices dlc ON atc.dlc_id = dlc.id
            WHERE sp.id = ?
            LIMIT 1
        ");
        $txnStmt->execute([$paymentId]);
        $txnRow = $txnStmt->fetch(PDO::FETCH_ASSOC);
        if (!$txnRow) { echo json_encode(['success'=>false, 'message'=>'Payment record not found.']); exit; }

        $studentIds = json_decode((string)($txnRow['student_ids'] ?? '[]'), true);
        if (!is_array($studentIds)) { $studentIds = []; }
        $studentIds = array_values(array_filter(array_map('intval', $studentIds), static fn($id) => $id > 0));
        if (empty($studentIds)) { echo json_encode(['success'=>true, 'transaction'=>$txnRow, 'students'=>[]]); exit; }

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
        echo json_encode(['success'=>true, 'transaction'=>$txnRow, 'students'=>$processed]);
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
ensureSharePaymentSchema($pdo);
if (function_exists('ensureIndiaTimezone')) {
    ensureIndiaTimezone($pdo);
}

// Dedicated full-page transaction view (?view=<id>)
$viewTxnId = (isset($_GET['view']) && ctype_digit((string)$_GET['view'])) ? (int)$_GET['view'] : 0;
$viewTxn = null;
$viewTxnStudents = [];
$viewTxnStuTotal = 0.0;
$viewTxnIdsCount = 0;
if ($viewTxnId > 0) {
    $vtStmt = $pdo->prepare("
        SELECT sp.*,
               atc.name AS atc_name,
               atc.district AS atc_district,
               atc.atc_code AS atc_code,
               atc.mobile AS atc_mobile,
               dlc.name AS dlc_name
        FROM share_payments sp
        JOIN atc_centers atc ON sp.atc_id = atc.id
        LEFT JOIN dlc_offices dlc ON atc.dlc_id = dlc.id
        WHERE sp.id = ?
        LIMIT 1
    ");
    $vtStmt->execute([$viewTxnId]);
    $viewTxn = $vtStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($viewTxn) {
        $vtIds = json_decode((string)($viewTxn['student_ids'] ?? '[]'), true);
        if (!is_array($vtIds)) $vtIds = [];
        $vtIds = array_values(array_filter(array_map('intval', $vtIds), static fn($id) => $id > 0));
        $viewTxnIdsCount = count($vtIds);
        if (!empty($vtIds)) {
            ensureHoShareSnapshotColumn($pdo);
            $vtIn = implode(',', array_fill(0, count($vtIds), '?'));
            $vtStuStmt = $pdo->prepare("
                SELECT a.id, a.atc_id, a.roll_no, a.registration_id, a.course, a.material_type,
                       a.first_name, a.middle_name, a.last_name,
                       COALESCE(a.ho_share_snapshot, 0) AS ho_share_snapshot
                FROM admissions a
                WHERE a.id IN ($vtIn)
                ORDER BY FIELD(a.id, $vtIn)
            ");
            $vtStuStmt->execute(array_merge($vtIds, $vtIds));
            $vtRows = $vtStuStmt->fetchAll(PDO::FETCH_ASSOC);
            $vtPackCache = [];
            foreach ($vtRows as $s) {
                $sAtc = (int)($s['atc_id'] ?? 0);
                if (!isset($vtPackCache[$sAtc])) {
                    $vtPackCache[$sAtc] = buildHoShareAmountMap($pdo, $sAtc > 0 ? $sAtc : null);
                }
                $pack = $vtPackCache[$sAtc];
                $snap = ((float)$s['ho_share_snapshot'] > 0) ? (float)$s['ho_share_snapshot'] : null;
                $amt = resolveAdmissionHoShareAmount(
                    (string)($s['course'] ?? ''),
                    $pack['map'],
                    (float)$pack['default'],
                    $snap,
                    $s['material_type'] ?? null
                );
                $viewTxnStuTotal += $amt;
                $dispName = function_exists('studentDisplayNameFrom')
                    ? studentDisplayNameFrom($s)
                    : preg_replace('/\s+/', ' ', trim(($s['first_name'] ?? '') . ' ' . ($s['middle_name'] ?? '') . ' ' . ($s['last_name'] ?? '')));
                $viewTxnStudents[] = [
                    'id' => (int)$s['id'],
                    'roll_no' => (string)($s['roll_no'] ?? ''),
                    'registration_id' => (string)($s['registration_id'] ?? ''),
                    'student_name' => $dispName,
                    'course' => (string)($s['course'] ?? ''),
                    'share_amount' => $amt,
                ];
            }
            if (count($viewTxnStudents) > $viewTxnIdsCount) {
                $viewTxnIdsCount = count($viewTxnStudents);
            }
        }
    }
}
$searchQuery = trim((string)($_GET['search'] ?? ''));
$rawDlc = trim((string)($_GET['dlc'] ?? 'all'));
$dlcFilter = ($rawDlc !== 'all' && ctype_digit($rawDlc) && (int)$rawDlc > 0) ? (string)(int)$rawDlc : 'all';

$centerTypeFilter = trim((string)($_GET['center_type'] ?? 'all'));
if ($centerTypeFilter === '') $centerTypeFilter = 'all';

$rawAtc = trim((string)($_GET['atc'] ?? 'all'));
$atcFilter = ($rawAtc !== 'all' && ctype_digit($rawAtc) && (int)$rawAtc > 0) ? (string)(int)$rawAtc : 'all';

$allowedModes = ['all', 'Online', 'Razorpay', 'Cash', 'UPI', 'Bank Transfer', 'Cheque'];
$rawMode = trim((string)($_GET['mode'] ?? 'all'));
$modeFilter = in_array($rawMode, $allowedModes, true) ? $rawMode : 'all';

$allowedStatuses = ['all', 'Completed', 'Pending', 'Failed', 'Cancelled'];
$rawStatus = trim((string)($_GET['status'] ?? 'all'));
$statusFilter = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : 'all';

$stuCountSql = "CASE WHEN JSON_VALID(sp.student_ids) THEN JSON_LENGTH(sp.student_ids) ELSE 0 END";
$allowedSorts = ['id_desc', 'id_asc', 'amt_desc', 'amt_asc', 'paid_desc', 'atc_asc', 'atc_desc', 'stu_desc', 'stu_asc'];
$rawSort = trim((string)($_GET['sort'] ?? 'id_desc'));
$sortFilter = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'id_desc';
$orderBySql = match ($sortFilter) {
    'id_asc'    => 'sp.id ASC',
    'amt_desc'  => 'sp.total_amount DESC, sp.id DESC',
    'amt_asc'   => 'sp.total_amount ASC, sp.id DESC',
    'atc_asc'   => 'atc.name ASC, sp.id DESC',
    'atc_desc'  => 'atc.name DESC, sp.id DESC',
    'stu_desc'  => "$stuCountSql DESC, sp.id DESC",
    'stu_asc'   => "$stuCountSql ASC, sp.id DESC",
    'paid_desc' => 'COALESCE(sp.paid_at, sp.created_at) DESC, sp.id DESC',
    default     => 'sp.id DESC',
};

$stuMinRaw = trim((string)($_GET['stu_min'] ?? ''));
$stuMaxRaw = trim((string)($_GET['stu_max'] ?? ''));
$stuMin = ($stuMinRaw !== '' && ctype_digit($stuMinRaw)) ? (int)$stuMinRaw : null;
$stuMax = ($stuMaxRaw !== '' && ctype_digit($stuMaxRaw)) ? (int)$stuMaxRaw : null;
if ($stuMin !== null && $stuMax !== null && $stuMin > $stuMax) {
    [$stuMin, $stuMax] = [$stuMax, $stuMin];
}

$amtMinRaw = trim((string)($_GET['amt_min'] ?? ''));
$amtMaxRaw = trim((string)($_GET['amt_max'] ?? ''));
$amtMin = ($amtMinRaw !== '' && is_numeric($amtMinRaw) && (float)$amtMinRaw >= 0) ? (float)$amtMinRaw : null;
$amtMax = ($amtMaxRaw !== '' && is_numeric($amtMaxRaw) && (float)$amtMaxRaw >= 0) ? (float)$amtMaxRaw : null;
if ($amtMin !== null && $amtMax !== null && $amtMin > $amtMax) {
    [$amtMin, $amtMax] = [$amtMax, $amtMin];
}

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

$activeFilterCount = 0;
if ($dlcFilter !== 'all') $activeFilterCount++;
if ($centerTypeFilter !== 'all') $activeFilterCount++;
if ($atcFilter !== 'all') $activeFilterCount++;
if ($modeFilter !== 'all') $activeFilterCount++;
if ($statusFilter !== 'all') $activeFilterCount++;
if ($dateFrom !== '') $activeFilterCount++;
if ($dateTo !== '') $activeFilterCount++;
if ($stuMin !== null) $activeFilterCount++;
if ($stuMax !== null) $activeFilterCount++;
if ($amtMin !== null) $activeFilterCount++;
if ($amtMax !== null) $activeFilterCount++;
if ($sortFilter !== 'id_desc') $activeFilterCount++;

// Build column-header sort links preserving all current filters
$txSortUrl = static function (string $nextSort): string {
    $q = $_GET;
    $q['sort'] = $nextSort;
    unset($q['page'], $q['view']);
    return 'share_payments.php?' . http_build_query($q) . '#allTransactions';
};
$renderSortHeader = static function (string $label, string $colKey, string $defaultDir = 'asc'): string {
    return '<button type="button" class="th-sort-link" data-sort-col="' . htmlspecialchars($colKey, ENT_QUOTES, 'UTF-8')
         . '" data-default-dir="' . htmlspecialchars($defaultDir, ENT_QUOTES, 'UTF-8')
         . '" onclick="sortTxTable(this)" title="Sort by ' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ' (click 3× to reset)">'
         . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
         . ' <span class="th-sort-arrow">↕</span></button>';
};

// Fetch DLC offices & center types for cascading filters
$dlcList = [];
try {
    $dlcList = $pdo->query("SELECT id, name FROM dlc_offices ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}
$centerTypeList = [];
try {
    $centerTypeList = $pdo->query("
        SELECT DISTINCT TRIM(center_type) AS ct
        FROM atc_centers
        WHERE center_type IS NOT NULL AND TRIM(center_type) <> ''
        ORDER BY ct ASC
    ")->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {}
if ($centerTypeFilter !== 'all' && !in_array($centerTypeFilter, $centerTypeList, true)) {
    $centerTypeFilter = 'all';
    $activeFilterCount = max(0, $activeFilterCount - 1);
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
if ($modeFilter !== 'all') {
    $spFilterSql .= " AND COALESCE(NULLIF(TRIM(sp.payment_mode), ''), 'Online') = ?";
    $spFilterParams[] = $modeFilter;
}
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
if ($dlcFilter !== 'all') {
    $atcWhere .= ' AND atc.dlc_id = ?';
    $atcWhereParams[] = (int)$dlcFilter;
}
if ($centerTypeFilter !== 'all') {
    $atcWhere .= ' AND TRIM(atc.center_type) = ?';
    $atcWhereParams[] = $centerTypeFilter;
}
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
if ($dlcFilter !== 'all') {
    $txWhere .= ' AND atc.dlc_id = ?';
    $params[] = (int)$dlcFilter;
}
if ($centerTypeFilter !== 'all') {
    $txWhere .= ' AND TRIM(atc.center_type) = ?';
    $params[] = $centerTypeFilter;
}
if ($atcFilter !== 'all') {
    $txWhere .= ' AND sp.atc_id = ?';
    $params[] = (int)$atcFilter;
}
if ($stuMin !== null) {
    $txWhere .= " AND ($stuCountSql) >= ?";
    $params[] = $stuMin;
}
if ($stuMax !== null) {
    $txWhere .= " AND ($stuCountSql) <= ?";
    $params[] = $stuMax;
}
if ($amtMin !== null) {
    $txWhere .= ' AND sp.total_amount >= ?';
    $params[] = $amtMin;
}
if ($amtMax !== null) {
    $txWhere .= ' AND sp.total_amount <= ?';
    $params[] = $amtMax;
}
if ($searchQuery !== '') {
    $cleanSearch = ltrim($searchQuery, '#');
    $like = '%' . $cleanSearch . '%';
    $txWhere .= ' AND (CAST(sp.id AS CHAR) LIKE ? OR atc.name LIKE ? OR COALESCE(dlc.name, \'\') LIKE ? OR COALESCE(sp.razorpay_payment_id, \'\') LIKE ? OR COALESCE(sp.razorpay_order_id, \'\') LIKE ? OR COALESCE(sp.remarks, \'\') LIKE ? OR COALESCE(sp.payment_mode, \'\') LIKE ?)';
    array_push($params, $like, $like, $like, $like, $like, $like, $like);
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
    ORDER BY $orderBySql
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
        'Search: ' . ($searchQuery !== '' ? $searchQuery : 'All'),
        'DLC: ' . ($dlcFilter === 'all' ? 'All' : '#' . $dlcFilter),
        'Center Type: ' . $centerTypeFilter,
        'ATC: ' . ($atcFilter === 'all' ? 'All' : '#' . $atcFilter),
        'Mode: ' . $modeFilter,
        'Status: ' . $statusFilter,
        'From: ' . ($dateFrom !== '' ? $dateFrom : 'All'),
        'To: ' . ($dateTo !== '' ? $dateTo : 'All'),
        'Students: ' . ($stuMin ?? '0') . '-' . ($stuMax ?? 'Any'),
        'Total: ' . ($amtMin ?? '0') . '-' . ($amtMax ?? 'Any'),
        'Sort: ' . $sortFilter,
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
    SELECT id, name, dlc_id, COALESCE(TRIM(center_type), '') AS center_type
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
            padding: 1.25rem 1.5rem 1.35rem;
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 1rem 1.15rem;
            align-items: end;
        }
        .sp-filter-toolbar {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            flex-wrap: wrap;
            padding: 0.9rem 1.25rem;
            background: var(--color-surface);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-xl);
            box-shadow: var(--shadow-sm);
            margin-bottom: 0.85rem;
        }
        .sp-search-wrap {
            position: relative;
            flex: 1 1 280px;
            min-width: 200px;
        }
        .sp-search-wrap svg {
            position: absolute;
            left: 0.85rem;
            top: 50%;
            transform: translateY(-50%);
            width: 16px;
            height: 16px;
            stroke: #94a3b8;
            pointer-events: none;
        }
        .sp-search-input {
            width: 100%;
            height: 40px;
            padding: 0 0.85rem 0 2.45rem;
            border: 1.5px solid var(--color-border);
            border-radius: 10px;
            font-size: 0.85rem;
            font-family: inherit;
            color: var(--color-text-primary);
            background: var(--color-surface-raised);
            outline: none;
            transition: border-color .15s, box-shadow .15s, background .15s;
        }
        .sp-search-input:focus {
            background: #fff;
            border-color: #6366f1;
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.12);
        }
        .sp-filter-toggle {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            height: 40px;
            padding: 0 0.95rem;
            border: 1.5px solid var(--color-border);
            border-radius: 10px;
            background: #fff;
            color: var(--color-text-primary);
            font-size: 0.83rem;
            font-weight: 700;
            font-family: inherit;
            cursor: pointer;
            transition: all .15s;
            white-space: nowrap;
        }
        .sp-filter-toggle:hover { border-color: #c7d2fe; background: #f8faff; color: #4338ca; }
        .sp-filter-toggle.open { border-color: #6366f1; background: #eef2ff; color: #4338ca; }
        .sp-filter-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.12rem 0.48rem;
            border-radius: 99px;
            background: #4361ee;
            color: #fff;
            font-size: 0.68rem;
            font-weight: 800;
        }
        .sp-filter-drawer {
            display: none;
            background: var(--color-surface);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-xl);
            box-shadow: var(--shadow-sm);
            margin-bottom: 1.1rem;
            overflow: hidden;
        }
        .sp-filter-drawer.open { display: block; }
        .sp-filter-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 0.6rem;
            padding: 0.85rem 1.5rem;
            border-top: 1px solid var(--color-border);
            background: var(--color-surface-raised);
        }
        .th-sort-link {
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            background: none;
            border: none;
            padding: 0;
            font: inherit;
            text-transform: inherit;
            letter-spacing: inherit;
            color: inherit;
            text-decoration: none;
            cursor: pointer;
            transition: color .15s;
            white-space: nowrap;
        }
        .th-sort-link:hover { color: #4338ca; }
        .th-sort-link.active { color: #4338ca; }
        .th-sort-arrow {
            font-size: 0.72rem;
            opacity: 0.45;
            font-weight: 800;
        }
        .th-sort-link:hover .th-sort-arrow,
        .th-sort-link.active .th-sort-arrow { opacity: 1; }
        @media (max-width: 1024px) {
            .filter-panel-body { grid-template-columns: repeat(2, minmax(0, 1fr)); }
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

        .badge.cancelled { background: var(--color-rose-soft); color: #9f1239; border: 1px solid #fecdd3; }
        .badge.cancelled .badge-dot { background: var(--color-rose); }

        /* Action button */
        .sp-actions-row {
            display: inline-flex;
            align-items: center;
            justify-content: flex-end;
            gap: 0.35rem;
            flex-wrap: nowrap;
        }
        .btn-action {
            width: 32px;
            height: 32px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            background: var(--color-surface-raised);
            border: 1.5px solid var(--color-border);
            border-radius: var(--radius-md);
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .btn-action.danger svg { stroke: #be123c; }
        .btn-action.danger:hover { background: #fff1f2; border-color: #fda4af; }
        .btn-action.danger:hover svg { stroke: #9f1239; }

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
            border-radius: 20px;
            border: 1px solid var(--color-border);
            box-shadow: 0 28px 70px rgba(15, 23, 42, 0.24);
            width: 100%;
            max-width: 820px;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            animation: modalIn 0.22s cubic-bezier(0.22, 1, 0.36, 1);
        }

        @keyframes modalIn {
            from { opacity: 0; transform: scale(0.96) translateY(8px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }

        .modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            padding: 1.15rem 1.5rem;
            border-bottom: 1px solid var(--color-border);
            background: linear-gradient(135deg, #ffffff 0%, #f8faff 100%);
            flex-shrink: 0;
        }

        .modal-header-left {
            display: flex;
            align-items: center;
            gap: 0.875rem;
            min-width: 0;
        }

        .modal-icon {
            width: 42px;
            height: 42px;
            flex-shrink: 0;
            background: linear-gradient(135deg, #eef2ff 0%, #e0e7ff 100%);
            border: 1px solid #c7d2fe;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .modal-icon svg { width: 20px; height: 20px; stroke: #4338ca; }

        .modal-title-row {
            display: flex;
            align-items: center;
            gap: 0.6rem;
            flex-wrap: wrap;
        }

        .modal-title {
            font-size: 1.0625rem;
            font-weight: 800;
            color: var(--color-text-primary);
            letter-spacing: -0.02em;
        }

        .modal-subtitle {
            font-size: 0.8rem;
            color: var(--color-text-muted);
            margin-top: 0.15rem;
        }

        .btn-close {
            width: 34px;
            height: 34px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--color-surface-raised);
            border: 1px solid var(--color-border);
            border-radius: 10px;
            cursor: pointer;
            transition: all 0.2s;
        }

        .btn-close:hover { background: var(--color-rose-soft); border-color: #fca5a5; }
        .btn-close:hover svg { stroke: var(--color-rose); }
        .btn-close svg { width: 16px; height: 16px; stroke: var(--color-text-muted); }

        .modal-body {
            padding: 1.25rem 1.5rem;
            overflow-y: auto;
            flex: 1 1 auto;
            min-height: 0;
        }

        .modal-footer {
            padding: 0.95rem 1.5rem;
            border-top: 1px solid var(--color-border);
            background: #fafbfc;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            flex-wrap: wrap;
            flex-shrink: 0;
        }

        /* Transaction Detail Card Redesign */
        .txn-hero {
            display: grid;
            grid-template-columns: 1.35fr 1fr 1fr;
            gap: 0.75rem;
            margin-bottom: 1.1rem;
        }
        .txn-hero-card {
            border-radius: 14px;
            padding: 0.95rem 1.1rem;
            border: 1px solid #e2e8f0;
            background: #f8fafc;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }
        .txn-hero-card.primary {
            background: linear-gradient(135deg, #ecfdf5 0%, #f0fdf4 100%);
            border-color: #a7f3d0;
        }
        .txn-hero-card.primary.is-pending {
            background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%);
            border-color: #fde68a;
        }
        .txn-hero-card.primary.is-cancelled,
        .txn-hero-card.primary.is-failed {
            background: linear-gradient(135deg, #fff1f2 0%, #ffe4e6 100%);
            border-color: #fecdd3;
        }
        .txn-hero-label {
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #64748b;
            margin-bottom: 0.3rem;
        }
        .txn-hero-card.primary .txn-hero-label { color: #047857; }
        .txn-hero-card.primary.is-pending .txn-hero-label { color: #b45309; }
        .txn-hero-card.primary.is-cancelled .txn-hero-label,
        .txn-hero-card.primary.is-failed .txn-hero-label { color: #be123c; }
        .txn-hero-val {
            font-size: 1.35rem;
            font-weight: 800;
            color: #0f172a;
            font-variant-numeric: tabular-nums;
            letter-spacing: -0.02em;
            line-height: 1.15;
        }
        .txn-hero-card.primary .txn-hero-val { font-size: 1.65rem; color: #065f46; }
        .txn-hero-card.primary.is-pending .txn-hero-val { color: #92400e; }
        .txn-hero-card.primary.is-cancelled .txn-hero-val,
        .txn-hero-card.primary.is-failed .txn-hero-val { color: #9f1239; }
        .txn-hero-sub {
            font-size: 0.72rem;
            color: #64748b;
            margin-top: 0.25rem;
        }

        .txn-meta-panel {
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            background: #fff;
            overflow: hidden;
            margin-bottom: 1.1rem;
        }
        .txn-meta-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
        .txn-meta-cell {
            padding: 0.75rem 1rem;
            border-bottom: 1px solid #f1f5f9;
            border-right: 1px solid #f1f5f9;
            min-width: 0;
        }
        .txn-meta-cell:nth-child(2n) { border-right: none; }
        .txn-meta-cell.wide {
            grid-column: 1 / -1;
            border-right: none;
        }
        .txn-meta-cell:last-child,
        .txn-meta-grid > .txn-meta-cell:nth-last-child(2):nth-child(odd) {
            border-bottom: none;
        }
        .txn-meta-k {
            font-size: 0.68rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #94a3b8;
            margin-bottom: 0.22rem;
        }
        .txn-meta-v {
            font-size: 0.87rem;
            font-weight: 700;
            color: #1e293b;
            word-break: break-word;
        }
        .txn-meta-sub {
            font-size: 0.75rem;
            font-weight: 500;
            color: #64748b;
            margin-top: 0.1rem;
        }
        .txn-mode-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.2rem 0.6rem;
            border-radius: 99px;
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1d4ed8;
            font-size: 0.75rem;
            font-weight: 700;
        }
        .txn-ref-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            flex-wrap: wrap;
        }
        .txn-ref-code {
            font-family: var(--font-mono);
            font-size: 0.82rem;
            font-weight: 600;
            color: #0f172a;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            padding: 0.28rem 0.6rem;
            border-radius: 8px;
            word-break: break-all;
        }
        .txn-copy-btn {
            display: inline-flex;
            align-items: center;
            gap: 0.32rem;
            padding: 0.3rem 0.65rem;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
            background: #fff;
            color: #475569;
            font-size: 0.73rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.15s;
            font-family: inherit;
        }
        .txn-copy-btn:hover { background: #eef2ff; border-color: #c7d2fe; color: #4338ca; }
        .txn-copy-btn.copied { background: #ecfdf5; border-color: #a7f3d0; color: #047857; }
        .txn-alert-note {
            margin-bottom: 1.1rem;
            padding: 0.7rem 0.95rem;
            border-radius: 12px;
            font-size: 0.8rem;
            font-weight: 500;
            line-height: 1.45;
        }
        .txn-alert-note.danger {
            background: #fff1f2;
            border: 1px solid #fecdd3;
            color: #9f1239;
        }
        .txn-alert-note.info {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            color: #334155;
        }

        .txn-stu-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            flex-wrap: wrap;
            margin-bottom: 0.65rem;
        }
        .txn-stu-title {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-size: 0.78rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #475569;
        }
        .txn-stu-count {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 24px;
            height: 22px;
            padding: 0 0.45rem;
            border-radius: 99px;
            background: #eef2ff;
            color: #4338ca;
            font-size: 0.72rem;
            font-weight: 800;
        }
        .txn-stu-search {
            padding: 0.35rem 0.7rem;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 0.78rem;
            font-family: inherit;
            outline: none;
            width: 200px;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        .txn-stu-search:focus { border-color: #6366f1; box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.12); }
        .txn-stu-table-wrap {
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            overflow: hidden;
            background: #fff;
        }
        .txn-stu-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.82rem;
        }
        .txn-stu-table thead th {
            background: #f8fafc;
            color: #64748b;
            font-size: 0.69rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 0.6rem 0.85rem;
            text-align: left;
            border-bottom: 1px solid #e2e8f0;
        }
        .txn-stu-table thead th:last-child,
        .txn-stu-table tbody td:last-child,
        .txn-stu-table tfoot td:last-child { text-align: right; }
        .txn-stu-table tbody td {
            padding: 0.65rem 0.85rem;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: top;
            color: #1e293b;
        }
        .txn-stu-table tbody tr:last-child td { border-bottom: none; }
        .txn-stu-table tbody tr:hover { background: #f8faff; }
        .txn-stu-num { color: #94a3b8; font-weight: 700; width: 32px; font-variant-numeric: tabular-nums; }
        .txn-stu-name { font-weight: 700; color: #0f172a; line-height: 1.3; }
        .txn-stu-course { color: #64748b; font-size: 0.76rem; margin-top: 0.12rem; line-height: 1.35; }
        .txn-stu-id { font-family: var(--font-mono); font-size: 0.74rem; font-weight: 600; color: #475569; white-space: nowrap; }
        .txn-stu-amt { font-weight: 800; color: #059669; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .txn-stu-table tfoot td {
            padding: 0.65rem 0.85rem;
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            font-weight: 800;
            font-size: 0.82rem;
            color: #0f172a;
        }
        .txn-page-topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            flex-wrap: wrap;
            margin-bottom: 1.15rem;
        }
        .txn-back-link {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            padding: 0.5rem 0.9rem;
            border-radius: 10px;
            border: 1.5px solid var(--color-border);
            background: #fff;
            color: var(--color-text-primary);
            font-size: 0.83rem;
            font-weight: 700;
            text-decoration: none;
            transition: all .15s;
        }
        .txn-back-link:hover { border-color: #c7d2fe; background: #f8faff; color: #4338ca; }
        .txn-page-actions {
            display: flex;
            align-items: center;
            gap: 0.55rem;
            flex-wrap: wrap;
        }
        .txn-page-card {
            background: #fff;
            border: 1px solid var(--color-border);
            border-radius: 18px;
            box-shadow: var(--shadow-sm);
            overflow: hidden;
            margin-bottom: 1.25rem;
        }
        .txn-page-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            flex-wrap: wrap;
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid var(--color-border);
            background: linear-gradient(135deg, #ffffff 0%, #f8faff 100%);
        }
        .txn-page-card-body {
            padding: 1.35rem 1.5rem;
        }
        @media print {
            .txn-page-topbar, .sp-filter-toolbar, .sp-filter-drawer { display: none !important; }
        }
        @media (max-width: 640px) {
            .txn-hero { grid-template-columns: 1fr; }
            .txn-meta-grid { grid-template-columns: 1fr; }
            .txn-meta-cell { border-right: none; }
            .txn-stu-search { width: 100%; }
            .txn-stu-table .hide-sm { display: none; }
            .txn-page-card-head, .txn-page-card-body { padding: 1rem; }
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
            .sidebar, .top-header, .filter-panel, .sp-filter-toolbar, .sp-filter-drawer, .btn-action, .btn-outline, .btn-export, .modal-overlay { display: none !important; }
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
                    <h2><?= $viewTxnId > 0 ? 'Transaction #' . $viewTxnId : 'Share Payments' ?></h2>
                    <p><?= $viewTxnId > 0 ? 'Payment details &amp; included students' : 'Track &amp; manage ATC share payments' ?></p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div class="page-content">

            <?php if ($viewTxnId > 0): ?>
                <div class="txn-page-topbar">
                    <a href="share_payments.php" class="txn-back-link">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
                        Back to Share Payments
                    </a>
                    <?php if ($viewTxn):
                        $vtStatus = (string)($viewTxn['status'] ?? '');
                        $vtStatusLower = strtolower($vtStatus);
                        $vtIsRzpCaptured = str_starts_with((string)($viewTxn['razorpay_payment_id'] ?? ''), 'pay_');
                    ?>
                    <div class="txn-page-actions">
                        <?php if ($vtStatus === 'Completed'): ?>
                        <a href="../atc/print_share_receipt.php?id=<?= (int)$viewTxn['id'] ?>" target="_blank" rel="noopener" class="btn-outline" style="text-decoration:none;height:38px;display:inline-flex;align-items:center;gap:.4rem">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                            Print Receipt
                        </a>
                        <?php endif; ?>
                        <button type="button" class="btn-outline" style="height:38px" onclick="openEditSharePayment(<?= (int)$viewTxn['id'] ?>)">
                            <?= $vtIsRzpCaptured ? 'Edit Remarks' : 'Edit Payment' ?>
                        </button>
                        <?php if (in_array($vtStatus, ['Cancelled', 'Failed', 'Pending'], true) && !empty($viewTxn['razorpay_order_id'])): ?>
                        <button type="button" class="btn-outline" style="height:38px;color:#2563eb;border-color:#bfdbfe" onclick="reconcileRazorpayPayment(<?= (int)$viewTxn['id'] ?>, this)">
                            Check Razorpay
                        </button>
                        <?php endif; ?>
                        <?php if (!$vtIsRzpCaptured): ?>
                        <button type="button" class="btn-outline" style="height:38px;color:#be123c;border-color:#fecdd3" onclick="deleteSharePayment(<?= (int)$viewTxn['id'] ?>)">
                            Delete / Void
                        </button>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if (!$viewTxn): ?>
                    <div class="txn-page-card">
                        <div class="txn-page-card-body" style="text-align:center;padding:3rem 1.5rem">
                            <div class="empty-title" style="margin-bottom:.4rem">Transaction #<?= (int)$viewTxnId ?> not found</div>
                            <div class="empty-sub" style="margin-bottom:1.25rem">This payment record may have been deleted or the ID is invalid.</div>
                            <a href="share_payments.php" class="btn-primary" style="text-decoration:none;display:inline-flex">Return to Share Payments</a>
                        </div>
                    </div>
                <?php else:
                    $vtCreatedFmt = !empty($viewTxn['created_at']) ? date('d M Y, h:i A', strtotime((string)$viewTxn['created_at'])) : '—';
                    $vtPaidRaw = (string)($viewTxn['paid_at'] ?? '');
                    $vtPaidHasTime = ($vtPaidRaw !== '' && !preg_match('/\s00:00:00$/', $vtPaidRaw));
                    $vtPaidFmt = $vtPaidHasTime ? date('d M Y, h:i A', strtotime($vtPaidRaw)) : ($vtPaidRaw !== '' ? date('d M Y', strtotime($vtPaidRaw)) : '—');
                    $vtPrimaryWhen = $vtPaidHasTime ? $vtPaidFmt : $vtCreatedFmt;
                    $vtMode = (string)($viewTxn['payment_mode'] ?? ($vtIsRzpCaptured ? 'Online' : '—'));
                    $vtRefs = [];
                    if (!empty($viewTxn['razorpay_payment_id'])) {
                        $vtRefs[] = ['label' => 'Razorpay Payment ID', 'value' => (string)$viewTxn['razorpay_payment_id']];
                    }
                    if (!empty($viewTxn['razorpay_order_id'])) {
                        $vtRefs[] = ['label' => 'Razorpay Order ID', 'value' => (string)$viewTxn['razorpay_order_id']];
                    }
                ?>
                    <!-- Summary Card -->
                    <div class="txn-page-card">
                        <div class="txn-page-card-head">
                            <div class="modal-header-left">
                                <div class="modal-icon">
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                                </div>
                                <div>
                                    <div class="modal-title-row">
                                        <h1 style="margin:0;font-size:1.35rem;font-weight:800;color:#0f172a;letter-spacing:-0.02em">Transaction #<?= (int)$viewTxn['id'] ?></h1>
                                        <span class="badge <?= htmlspecialchars($vtStatusLower) ?>"><span class="badge-dot"></span><?= htmlspecialchars($vtStatus) ?></span>
                                    </div>
                                    <div class="modal-subtitle" style="font-size:.86rem;margin-top:.2rem">
                                        <?= htmlspecialchars((string)($viewTxn['atc_name'] ?? '—')) ?> · <?= htmlspecialchars($vtMode) ?> · <?= (int)$viewTxnIdsCount ?> student<?= $viewTxnIdsCount === 1 ? '' : 's' ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="txn-page-card-body">
                            <div class="txn-hero">
                                <div class="txn-hero-card primary is-<?= htmlspecialchars($vtStatusLower) ?>">
                                    <div class="txn-hero-label">Total Amount</div>
                                    <div class="txn-hero-val">₹<?= number_format((float)$viewTxn['total_amount'], 0) ?></div>
                                    <div class="txn-hero-sub"><?= htmlspecialchars($vtStatus) ?> · <?= htmlspecialchars($vtPrimaryWhen) ?></div>
                                </div>
                                <div class="txn-hero-card">
                                    <div class="txn-hero-label">HO Share</div>
                                    <div class="txn-hero-val" style="color:#059669">₹<?= number_format((float)$viewTxn['total_share_amount'], 0) ?></div>
                                    <div class="txn-hero-sub"><?= (int)$viewTxnIdsCount ?> student<?= $viewTxnIdsCount === 1 ? '' : 's' ?></div>
                                </div>
                                <div class="txn-hero-card">
                                    <div class="txn-hero-label">Transaction Fee</div>
                                    <div class="txn-hero-val" style="color:#475569">₹<?= number_format((float)$viewTxn['transaction_fee'], 0) ?></div>
                                    <div class="txn-hero-sub">Gateway / handling</div>
                                </div>
                            </div>

                            <?php if (!empty($viewTxn['failure_reason']) && in_array($vtStatusLower, ['cancelled', 'failed'], true)): ?>
                                <div class="txn-alert-note danger"><strong>Reason:</strong> <?= htmlspecialchars((string)$viewTxn['failure_reason']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($viewTxn['remarks'])): ?>
                                <div class="txn-alert-note info"><strong>Remarks:</strong> <?= htmlspecialchars((string)$viewTxn['remarks']) ?></div>
                            <?php endif; ?>

                            <div class="txn-meta-panel" style="margin-bottom:0">
                                <div class="txn-meta-grid">
                                    <div class="txn-meta-cell">
                                        <div class="txn-meta-k">ATC Center</div>
                                        <div class="txn-meta-v">
                                            <a href="atc_view.php?id=<?= (int)$viewTxn['atc_id'] ?>" style="color:#1e293b;text-decoration:none" onmouseover="this.style.color='#4338ca'" onmouseout="this.style.color='#1e293b'">
                                                <?= htmlspecialchars((string)($viewTxn['atc_name'] ?? '—')) ?>
                                            </a>
                                        </div>
                                        <?php
                                        $atcSub = array_filter([
                                            !empty($viewTxn['atc_code']) ? $viewTxn['atc_code'] : null,
                                            !empty($viewTxn['atc_district']) ? $viewTxn['atc_district'] : null,
                                            !empty($viewTxn['atc_mobile']) ? $viewTxn['atc_mobile'] : null,
                                        ]);
                                        if (!empty($atcSub)): ?>
                                            <div class="txn-meta-sub"><?= htmlspecialchars(implode(' · ', $atcSub)) ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="txn-meta-cell">
                                        <div class="txn-meta-k">DLC Office</div>
                                        <div class="txn-meta-v"><?= htmlspecialchars((string)($viewTxn['dlc_name'] ?? '—')) ?></div>
                                    </div>
                                    <div class="txn-meta-cell">
                                        <div class="txn-meta-k">Payment Mode</div>
                                        <div class="txn-meta-v"><span class="txn-mode-pill"><?= htmlspecialchars($vtMode) ?></span></div>
                                    </div>
                                    <div class="txn-meta-cell">
                                        <div class="txn-meta-k">Date &amp; Time</div>
                                        <div class="txn-meta-v"><?= htmlspecialchars($vtPaidFmt !== '—' ? $vtPaidFmt : $vtCreatedFmt) ?></div>
                                        <?php if ($vtPaidFmt !== '—' && $vtPaidFmt !== $vtCreatedFmt): ?>
                                            <div class="txn-meta-sub">Created: <?= htmlspecialchars($vtCreatedFmt) ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <?php foreach ($vtRefs as $ref): ?>
                                    <div class="txn-meta-cell wide">
                                        <div class="txn-meta-k"><?= htmlspecialchars($ref['label']) ?></div>
                                        <div class="txn-ref-row">
                                            <span class="txn-ref-code"><?= htmlspecialchars($ref['value']) ?></span>
                                            <button type="button" class="txn-copy-btn" data-copy="<?= htmlspecialchars($ref['value'], ENT_QUOTES) ?>" onclick="copyTxnText(this.getAttribute('data-copy'), this)">
                                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                                Copy
                                            </button>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Students Included Card -->
                    <div class="txn-page-card">
                        <div class="txn-page-card-head" style="padding:1rem 1.5rem">
                            <div class="txn-stu-title">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                Students Included
                                <span class="txn-stu-count"><?= count($viewTxnStudents) ?></span>
                            </div>
                            <?php if (count($viewTxnStudents) > 5): ?>
                                <input type="search" class="txn-stu-search" style="width:260px" placeholder="Search student, course, or ID…" oninput="filterTxnStudents(this.value)">
                            <?php endif; ?>
                        </div>
                        <div class="txn-page-card-body" style="padding:0">
                            <?php if (empty($viewTxnStudents)): ?>
                                <div style="padding:2rem;text-align:center;color:#64748b;font-size:.88rem">No students linked to this payment.</div>
                            <?php else: ?>
                                <table class="txn-stu-table">
                                    <thead>
                                        <tr>
                                            <th style="width:46px">#</th>
                                            <th>Student &amp; Course</th>
                                            <th class="hide-sm">Reg / Roll ID</th>
                                            <th>HO Share</th>
                                        </tr>
                                    </thead>
                                    <tbody id="txnStuTbody">
                                        <?php foreach ($viewTxnStudents as $i => $s):
                                            $roll = trim($s['roll_no']);
                                            $reg = trim($s['registration_id']);
                                            $searchHay = strtolower(trim(implode(' ', array_filter([$s['student_name'], $roll, $reg, $s['course']]))));
                                        ?>
                                        <tr data-stu-search="<?= htmlspecialchars($searchHay, ENT_QUOTES) ?>">
                                            <td class="txn-stu-num"><?= $i + 1 ?></td>
                                            <td>
                                                <div class="txn-stu-name"><?= htmlspecialchars($s['student_name'] ?: '—') ?></div>
                                                <div class="txn-stu-course"><?= htmlspecialchars($s['course'] ?: '—') ?></div>
                                            </td>
                                            <td class="txn-stu-id hide-sm">
                                                <?php if ($roll !== '' && $reg !== '' && strcasecmp($roll, $reg) !== 0): ?>
                                                    <?= htmlspecialchars($roll) ?><div class="txn-stu-course" style="font-family:var(--font-mono)"><?= htmlspecialchars($reg) ?></div>
                                                <?php elseif ($reg !== '' || $roll !== ''): ?>
                                                    <?= htmlspecialchars($reg !== '' ? $reg : $roll) ?>
                                                <?php else: ?>
                                                    —
                                                <?php endif; ?>
                                            </td>
                                            <td class="txn-stu-amt">₹<?= number_format((float)$s['share_amount'], 2) ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <td colspan="3" class="hide-sm" style="color:#64748b;font-weight:600">
                                                Total across <?= count($viewTxnStudents) ?> student<?= count($viewTxnStudents) === 1 ? '' : 's' ?>
                                                <?php if (abs($viewTxnStuTotal - (float)$viewTxn['total_share_amount']) >= 0.01): ?>
                                                    <span style="font-weight:500;color:#b45309;margin-left:.5rem">(Captured share: ₹<?= number_format((float)$viewTxn['total_share_amount'], 2) ?>)</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="txn-stu-amt">₹<?= number_format($viewTxnStuTotal, 2) ?></td>
                                        </tr>
                                    </tfoot>
                                </table>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php else: ?>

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

            <!-- Transactions Section -->
            <div class="section-head" id="allTransactions" style="scroll-margin-top:80px">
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

            <!-- Search + Collapsible Filters -->
            <form method="GET" action="share_payments.php#allTransactions" id="txFilterForm">
                <div class="sp-filter-toolbar">
                    <div class="sp-search-wrap">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                        <input type="search" name="search" class="sp-search-input" placeholder="Search #ID, ATC, DLC, Razorpay ID, or remarks…" value="<?= htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <button type="submit" class="btn-primary" style="height:40px;padding:0 1rem">Search</button>
                    <button type="button" class="sp-filter-toggle <?= $activeFilterCount > 0 ? 'open' : '' ?>" id="txFilterToggle" onclick="toggleTxFilters()" aria-expanded="<?= $activeFilterCount > 0 ? 'true' : 'false' ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                        Filters
                        <?php if ($activeFilterCount > 0): ?>
                            <span class="sp-filter-badge"><?= $activeFilterCount ?> active</span>
                        <?php endif; ?>
                    </button>
                    <?php if ($activeFilterCount > 0 || $searchQuery !== ''): ?>
                        <a href="share_payments.php#allTransactions" class="btn-ghost" style="height:40px;text-decoration:none;display:inline-flex;align-items:center">Reset</a>
                    <?php endif; ?>
                </div>

                <div class="sp-filter-drawer <?= $activeFilterCount > 0 ? 'open' : '' ?>" id="txFilterDrawer">
                    <div class="filter-panel-body">
                        <div class="filter-group">
                            <label class="filter-label">DLC Office</label>
                            <select name="dlc" id="flt_dlc" class="form-control" onchange="filterAtcDropdown()">
                                <option value="all" <?= $dlcFilter === 'all' ? 'selected' : '' ?>>All DLC Offices</option>
                                <?php foreach ($dlcList as $dlc): ?>
                                    <option value="<?= (int)$dlc['id'] ?>" <?= $dlcFilter === (string)(int)$dlc['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($dlc['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label class="filter-label">Center Type</label>
                            <select name="center_type" id="flt_center_type" class="form-control" onchange="filterAtcDropdown()">
                                <option value="all" <?= $centerTypeFilter === 'all' ? 'selected' : '' ?>>All Types</option>
                                <?php foreach ($centerTypeList as $ct): ?>
                                    <option value="<?= htmlspecialchars($ct, ENT_QUOTES, 'UTF-8') ?>" <?= $centerTypeFilter === $ct ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($ct) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label class="filter-label">ATC Center</label>
                            <select name="atc" id="flt_atc" class="form-control">
                                <option value="all" <?= $atcFilter === 'all' ? 'selected' : '' ?>>All ATC Centers</option>
                                <?php foreach ($atcList as $atc): ?>
                                    <option value="<?= (int)$atc['id'] ?>"
                                            data-dlc="<?= (int)($atc['dlc_id'] ?? 0) ?>"
                                            data-type="<?= htmlspecialchars((string)($atc['center_type'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            <?= $atcFilter === (string)(int)$atc['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($atc['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label class="filter-label">Payment Mode</label>
                            <select name="mode" class="form-control">
                                <option value="all" <?= $modeFilter === 'all' ? 'selected' : '' ?>>All Modes</option>
                                <?php foreach (array_slice($allowedModes, 1) as $m): ?>
                                    <option value="<?= htmlspecialchars($m, ENT_QUOTES, 'UTF-8') ?>" <?= $modeFilter === $m ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($m) ?>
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
                        <div class="filter-group">
                            <label class="filter-label">Min Students</label>
                            <input type="number" name="stu_min" min="0" step="1" class="form-control" placeholder="e.g. 2" value="<?= $stuMin !== null ? (int)$stuMin : '' ?>">
                        </div>
                        <div class="filter-group">
                            <label class="filter-label">Max Students</label>
                            <input type="number" name="stu_max" min="0" step="1" class="form-control" placeholder="e.g. 20" value="<?= $stuMax !== null ? (int)$stuMax : '' ?>">
                        </div>
                        <div class="filter-group">
                            <label class="filter-label">Min Total (₹)</label>
                            <input type="number" name="amt_min" min="0" step="1" class="form-control" placeholder="e.g. 500" value="<?= $amtMin !== null ? htmlspecialchars((string)$amtMin, ENT_QUOTES, 'UTF-8') : '' ?>">
                        </div>
                        <div class="filter-group">
                            <label class="filter-label">Max Total (₹)</label>
                            <input type="number" name="amt_max" min="0" step="1" class="form-control" placeholder="e.g. 5000" value="<?= $amtMax !== null ? htmlspecialchars((string)$amtMax, ENT_QUOTES, 'UTF-8') : '' ?>">
                        </div>
                        <div class="filter-group">
                            <label class="filter-label">Sort By</label>
                            <select name="sort" class="form-control">
                                <option value="id_desc" <?= $sortFilter === 'id_desc' ? 'selected' : '' ?>>Newest First</option>
                                <option value="id_asc" <?= $sortFilter === 'id_asc' ? 'selected' : '' ?>>Oldest First</option>
                                <option value="paid_desc" <?= $sortFilter === 'paid_desc' ? 'selected' : '' ?>>Recently Paid</option>
                                <option value="atc_asc" <?= $sortFilter === 'atc_asc' ? 'selected' : '' ?>>ATC Center (A–Z)</option>
                                <option value="atc_desc" <?= $sortFilter === 'atc_desc' ? 'selected' : '' ?>>ATC Center (Z–A)</option>
                                <option value="stu_desc" <?= $sortFilter === 'stu_desc' ? 'selected' : '' ?>>Students (High–Low)</option>
                                <option value="stu_asc" <?= $sortFilter === 'stu_asc' ? 'selected' : '' ?>>Students (Low–High)</option>
                                <option value="amt_desc" <?= $sortFilter === 'amt_desc' ? 'selected' : '' ?>>Total (High–Low)</option>
                                <option value="amt_asc" <?= $sortFilter === 'amt_asc' ? 'selected' : '' ?>>Total (Low–High)</option>
                            </select>
                        </div>
                    </div>
                    <div class="sp-filter-actions">
                        <a href="share_payments.php#allTransactions" class="btn-ghost" style="text-decoration:none">Reset Filters</a>
                        <button type="submit" class="btn-primary">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                            Apply Filters
                        </button>
                    </div>
                </div>
            </form>

            <div class="table-wrap">
                <table class="data-table" id="txDataTable">
                    <thead>
                        <tr>
                            <th>Payment ID</th>
                            <th>Date &amp; Time</th>
                            <th><?= $renderSortHeader('ATC Center', 'atc', 'asc') ?></th>
                            <th><?= $renderSortHeader('Students', 'stu', 'desc') ?></th>
                            <th>Share Amount</th>
                            <th>Txn Fee</th>
                            <th><?= $renderSortHeader('Total', 'amt', 'desc') ?></th>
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
                            <?php foreach ($transactions as $txRowIdx => $txn):
                                $studentIds = json_decode((string)($txn['student_ids'] ?? '[]'), true);
                                if (!is_array($studentIds)) {
                                    $studentIds = [];
                                }
                                $statusClass = strtolower((string)$txn['status']);
                            ?>
                                <tr data-orig-idx="<?= (int)$txRowIdx ?>"
                                    data-atc="<?= htmlspecialchars(mb_strtolower((string)($txn['atc_name'] ?? '')), ENT_QUOTES, 'UTF-8') ?>"
                                    data-stu="<?= count($studentIds) ?>"
                                    data-amt="<?= (float)($txn['total_amount'] ?? 0) ?>">
                                    <td><a href="share_payments.php?view=<?= (int)$txn['id'] ?>" class="cell-mono" style="text-decoration:none">#<?= (int)$txn['id'] ?></a></td>
                                    <td style="white-space:nowrap">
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
                                            <div class="cell-secondary" style="max-width:170px;margin-top:.2rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="<?= htmlspecialchars($txn['failure_reason']) ?>">
                                                <?= htmlspecialchars($txn['failure_reason']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="white-space:nowrap;text-align:right">
                                        <div class="sp-actions-row">
                                        <?php $isRzpCapturedRow = str_starts_with((string)($txn['razorpay_payment_id'] ?? ''), 'pay_'); ?>
                                        <a class="btn-action" href="share_payments.php?view=<?= (int)$txn['id'] ?>" title="View Details" style="text-decoration:none">
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        </a>
                                        <button type="button" class="btn-action" onclick="openEditSharePayment(<?= (int)$txn['id'] ?>)" title="<?= $isRzpCapturedRow ? 'Edit Remarks' : 'Edit Payment' ?>">
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                        </button>
                                        <?php if (!$isRzpCapturedRow): ?>
                                        <button type="button" class="btn-action danger" onclick="deleteSharePayment(<?= (int)$txn['id'] ?>)" title="Delete / Void Payment">
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                                        </button>
                                        <?php endif; ?>
                                        <?php if (in_array($txn['status'], ['Cancelled', 'Failed', 'Pending'], true) && !empty($txn['razorpay_order_id'])): ?>
                                        <button type="button" class="btn-action" onclick="reconcileRazorpayPayment(<?= (int)$txn['id'] ?>, this)" title="Check Razorpay &amp; mark Completed if paid">
                                            ↻
                                        </button>
                                        <?php endif; ?>
                                        </div>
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
                <table class="data-table" id="atcSummaryTable">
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
                    <div class="modal-title-row">
                        <div class="modal-title" id="modalTitle">Transaction Details</div>
                        <span id="modalStatusBadge"></span>
                    </div>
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
        <div class="modal-footer" id="modalFooter">
            <div id="modalFooterLeft" style="display:flex;align-items:center;gap:0.5rem;flex-wrap:wrap"></div>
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
const transactions = <?= json_encode($viewTxnId > 0 ? ($viewTxn ? [$viewTxn] : []) : $transactions) ?>;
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

function formatTxnDateTime(raw) {
    if (!raw) return '—';
    const d = new Date(String(raw).replace(' ', 'T'));
    if (isNaN(d.getTime())) return String(raw);
    return d.toLocaleString('en-IN', {
        day: '2-digit', month: 'short', year: 'numeric',
        hour: '2-digit', minute: '2-digit', hour12: true
    });
}

function formatInr(val, showDecimals = false) {
    const n = Number(val || 0);
    return '₹' + n.toLocaleString('en-IN', showDecimals
        ? { minimumFractionDigits: 2, maximumFractionDigits: 2 }
        : { maximumFractionDigits: 2 });
}

function copyTxnText(text, btn) {
    const done = () => {
        if (!btn) return;
        const orig = btn.innerHTML;
        btn.classList.add('copied');
        btn.textContent = 'Copied!';
        setTimeout(() => { btn.classList.remove('copied'); btn.innerHTML = orig; }, 1600);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done).catch(() => {});
    } else {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed'; ta.style.opacity = '0';
        document.body.appendChild(ta); ta.select();
        try { document.execCommand('copy'); done(); } catch (_) {}
        ta.remove();
    }
}

function filterTxnStudents(query) {
    const q = String(query || '').trim().toLowerCase();
    const rows = document.querySelectorAll('#txnStuTbody tr[data-stu-search]');
    rows.forEach(tr => {
        tr.style.display = (!q || tr.getAttribute('data-stu-search').includes(q)) ? '' : 'none';
    });
}

function viewTransactionDetails(txnId) {
    const cachedTxn = transactions.find(t => String(t.id) === String(txnId)) || null;
    const modal = document.getElementById('transactionModal');
    const titleEl = document.getElementById('modalTitle');
    const badgeEl = document.getElementById('modalStatusBadge');
    const subEl = document.getElementById('modalSubtitle');
    const bodyEl = document.getElementById('modalBody');
    const footerLeft = document.getElementById('modalFooterLeft');

    const applyHeader = (t, stuCount) => {
        const st = String(t.status || '');
        const stCls = st.toLowerCase();
        titleEl.textContent = `Transaction #${t.id}`;
        badgeEl.innerHTML = st ? `<span class="badge ${escHtml(stCls)}"><span class="badge-dot"></span>${escHtml(st)}</span>` : '';
        const parts = [t.atc_name || '—'];
        if (t.payment_mode) parts.push(t.payment_mode);
        if (typeof stuCount === 'number') parts.push(`${stuCount} student${stuCount === 1 ? '' : 's'}`);
        subEl.textContent = parts.join(' · ');
    };

    if (cachedTxn) {
        let ids = [];
        try { ids = JSON.parse(cachedTxn.student_ids || '[]'); } catch (_) { ids = []; }
        applyHeader(cachedTxn, Array.isArray(ids) ? ids.length : 0);
    } else {
        titleEl.textContent = `Transaction #${txnId}`;
        badgeEl.innerHTML = '';
        subEl.textContent = 'Loading transaction…';
    }
    footerLeft.innerHTML = '';

    bodyEl.innerHTML = `
        <div class="loading-state">
            <div class="spinner"></div>
            <span style="font-size: 0.875rem; color: var(--color-text-muted);">Loading details…</span>
        </div>
    `;
    modal.classList.add('active');

    const stuFd = portalFd();
    stuFd.append('action', 'get_payment_students');
    stuFd.append('payment_id', String(txnId));
    fetch('share_payments.php', {
        method: 'POST',
        body: stuFd
    })
    .then(r => r.json())
    .then(res => {
        if (!res.success) {
            bodyEl.innerHTML = `<div class="txn-alert-note danger">${escHtml(res.message || 'Failed to load transaction details.')}</div>`;
            return;
        }
        const txn = res.transaction || cachedTxn;
        if (!txn) {
            bodyEl.innerHTML = `<div class="txn-alert-note danger">Payment record not found.</div>`;
            return;
        }
        if (!transactions.some(t => String(t.id) === String(txn.id))) {
            transactions.push(txn);
        }

        const students = Array.isArray(res.students) ? res.students : [];
        let idsCount = students.length;
        try {
            const parsedIds = JSON.parse(txn.student_ids || '[]');
            if (Array.isArray(parsedIds) && parsedIds.length > idsCount) idsCount = parsedIds.length;
        } catch (_) {}

        applyHeader(txn, idsCount);

        const stLower = String(txn.status || '').toLowerCase();
        const isRzpCaptured = String(txn.razorpay_payment_id || '').startsWith('pay_');
        const createdLabel = formatTxnDateTime(txn.created_at);
        const paidLabel = txn.paid_at && !/\s00:00:00$/.test(String(txn.paid_at))
            ? formatTxnDateTime(txn.paid_at)
            : (txn.paid_at ? String(txn.paid_at).slice(0, 10) : '—');
        const txnWhenPrimary = (txn.paid_at && !/\s00:00:00$/.test(String(txn.paid_at))) ? paidLabel : createdLabel;

        let stuTotal = 0;
        const studentsRowsHtml = students.map((s, i) => {
            const amt = parseFloat(s.share_amount || 0);
            stuTotal += amt;
            const roll = String(s.roll_no || '').trim();
            const reg = String(s.registration_id || '').trim();
            let idLabel = '—';
            if (roll && reg && roll.toLowerCase() !== reg.toLowerCase()) {
                idLabel = `${escHtml(roll)}<div class="txn-stu-course" style="font-family:var(--font-mono)">${escHtml(reg)}</div>`;
            } else if (reg || roll) {
                idLabel = escHtml(reg || roll);
            }
            const searchHay = escHtml([s.student_name, roll, reg, s.course].filter(Boolean).join(' ').toLowerCase());
            return `
                <tr data-stu-search="${searchHay}">
                    <td class="txn-stu-num">${i + 1}</td>
                    <td>
                        <div class="txn-stu-name">${escHtml(s.student_name || '—')}</div>
                        <div class="txn-stu-course">${escHtml(s.course || '—')}</div>
                    </td>
                    <td class="txn-stu-id hide-sm">${idLabel}</td>
                    <td class="txn-stu-amt">${formatInr(amt, true)}</td>
                </tr>`;
        }).join('');

        const studentsSectionHtml = students.length === 0
            ? `<div style="padding:1.5rem;text-align:center;color:#64748b;font-size:.84rem;border:1px dashed #cbd5e1;border-radius:12px;">No students linked to this payment.</div>`
            : `
                <div class="txn-stu-table-wrap">
                    <table class="txn-stu-table">
                        <thead>
                            <tr>
                                <th style="width:36px">#</th>
                                <th>Student &amp; Course</th>
                                <th class="hide-sm">Reg / Roll ID</th>
                                <th>HO Share</th>
                            </tr>
                        </thead>
                        <tbody id="txnStuTbody">${studentsRowsHtml}</tbody>
                        <tfoot>
                            <tr>
                                <td colspan="3" class="hide-sm" style="color:#64748b;font-weight:600">
                                    Total across ${students.length} student${students.length === 1 ? '' : 's'}
                                    ${Math.abs(stuTotal - Number(txn.total_share_amount || 0)) >= 0.01
                                        ? `<span style="font-weight:500;color:#b45309;margin-left:.5rem">(Captured share: ${formatInr(txn.total_share_amount, true)})</span>`
                                        : ''}
                                </td>
                                <td class="txn-stu-amt">${formatInr(stuTotal, true)}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>`;

        const failureHtml = (txn.failure_reason && ['cancelled', 'failed'].includes(stLower))
            ? `<div class="txn-alert-note danger"><strong>Reason:</strong> ${escHtml(txn.failure_reason)}</div>` : '';
        const remarksHtml = txn.remarks
            ? `<div class="txn-alert-note info"><strong>Remarks:</strong> ${escHtml(txn.remarks)}</div>` : '';

        const refs = [];
        if (txn.razorpay_payment_id) refs.push({ label: 'Razorpay Payment ID', value: String(txn.razorpay_payment_id) });
        if (txn.razorpay_order_id) refs.push({ label: 'Razorpay Order ID', value: String(txn.razorpay_order_id) });
        const refsHtml = refs.map(r => `
            <div class="txn-meta-cell wide">
                <div class="txn-meta-k">${escHtml(r.label)}</div>
                <div class="txn-ref-row">
                    <span class="txn-ref-code">${escHtml(r.value)}</span>
                    <button type="button" class="txn-copy-btn" data-copy="${escHtml(r.value)}" onclick="copyTxnText(this.getAttribute('data-copy'), this)">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                        Copy
                    </button>
                </div>
            </div>`).join('');

        bodyEl.innerHTML = `
            <div class="txn-hero">
                <div class="txn-hero-card primary is-${escHtml(stLower)}">
                    <div class="txn-hero-label">Total Amount</div>
                    <div class="txn-hero-val">${formatInr(txn.total_amount)}</div>
                    <div class="txn-hero-sub">${escHtml(txn.status || '—')} · ${escHtml(txnWhenPrimary)}</div>
                </div>
                <div class="txn-hero-card">
                    <div class="txn-hero-label">HO Share</div>
                    <div class="txn-hero-val" style="color:#059669">${formatInr(txn.total_share_amount)}</div>
                    <div class="txn-hero-sub">${idsCount} student${idsCount === 1 ? '' : 's'}</div>
                </div>
                <div class="txn-hero-card">
                    <div class="txn-hero-label">Transaction Fee</div>
                    <div class="txn-hero-val" style="color:#475569">${formatInr(txn.transaction_fee)}</div>
                    <div class="txn-hero-sub">Gateway / handling</div>
                </div>
            </div>

            ${failureHtml}
            ${remarksHtml}

            <div class="txn-meta-panel">
                <div class="txn-meta-grid">
                    <div class="txn-meta-cell">
                        <div class="txn-meta-k">ATC Center</div>
                        <div class="txn-meta-v">${escHtml(txn.atc_name || '—')}</div>
                        ${txn.atc_district ? `<div class="txn-meta-sub">${escHtml(txn.atc_district)}</div>` : ''}
                    </div>
                    <div class="txn-meta-cell">
                        <div class="txn-meta-k">DLC Office</div>
                        <div class="txn-meta-v">${escHtml(txn.dlc_name || '—')}</div>
                    </div>
                    <div class="txn-meta-cell">
                        <div class="txn-meta-k">Payment Mode</div>
                        <div class="txn-meta-v"><span class="txn-mode-pill">${escHtml(txn.payment_mode || (isRzpCaptured ? 'Online' : '—'))}</span></div>
                    </div>
                    <div class="txn-meta-cell">
                        <div class="txn-meta-k">Date &amp; Time</div>
                        <div class="txn-meta-v">${escHtml(paidLabel !== '—' ? paidLabel : createdLabel)}</div>
                        ${paidLabel !== '—' && paidLabel !== createdLabel ? `<div class="txn-meta-sub">Created: ${escHtml(createdLabel)}</div>` : ''}
                    </div>
                    ${refsHtml}
                </div>
            </div>

            <div>
                <div class="txn-stu-head">
                    <div class="txn-stu-title">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                        Students Included
                        <span class="txn-stu-count">${students.length}</span>
                    </div>
                    ${students.length > 5 ? `<input type="search" class="txn-stu-search" placeholder="Search student or ID…" oninput="filterTxnStudents(this.value)">` : ''}
                </div>
                ${studentsSectionHtml}
            </div>
        `;

        // Contextual footer actions
        const leftBtns = [];
        leftBtns.push(`<button type="button" class="btn-outline" style="padding:.48rem .9rem;font-size:.82rem" onclick="closeModal();openEditSharePayment(${Number(txn.id)})">${isRzpCaptured ? 'Edit Remarks' : 'Edit Payment'}</button>`);
        if (['cancelled', 'failed', 'pending'].includes(stLower) && txn.razorpay_order_id) {
            leftBtns.push(`<button type="button" class="btn-outline" style="padding:.48rem .9rem;font-size:.82rem;color:#2563eb;border-color:#bfdbfe" onclick="reconcileRazorpayPayment(${Number(txn.id)}, this)">Check Razorpay</button>`);
        }
        footerLeft.innerHTML = leftBtns.join('');
    }).catch(() => {
        bodyEl.innerHTML = `<div class="txn-alert-note danger">Failed to fetch transaction details. Please try again.</div>`;
    });
}

function closeModal() {
    document.getElementById('transactionModal').classList.remove('active');
    try {
        const url = new URL(window.location.href);
        if (url.searchParams.has('view')) {
            url.searchParams.delete('view');
            history.replaceState(null, '', url.pathname + url.search);
        }
    } catch (_) {}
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
        if (res.success) {
            if (new URLSearchParams(window.location.search).has('view')) {
                window.location.href = 'share_payments.php';
            } else {
                location.reload();
            }
        }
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

// Filter toggle & cascading DLC / Center Type → ATC dropdown
function toggleTxFilters() {
    const drawer = document.getElementById('txFilterDrawer');
    const btn = document.getElementById('txFilterToggle');
    if (!drawer || !btn) return;
    const isOpen = drawer.classList.toggle('open');
    btn.classList.toggle('open', isOpen || btn.querySelectorAll('.sp-filter-badge').length > 0);
    btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
}

function filterAtcDropdown() {
    const dlcSel = document.getElementById('flt_dlc');
    const typeSel = document.getElementById('flt_center_type');
    const atcSel = document.getElementById('flt_atc');
    if (!atcSel) return;
    const dlc = dlcSel ? dlcSel.value : 'all';
    const type = typeSel ? typeSel.value : 'all';
    Array.from(atcSel.options).forEach((opt, i) => {
        if (i === 0) return;
        const okDlc = (dlc === 'all' || opt.dataset.dlc === dlc);
        const okType = (type === 'all' || opt.dataset.type === type);
        const show = okDlc && okType;
        opt.hidden = !show;
        opt.style.display = show ? '' : 'none';
    });
    const cur = atcSel.options[atcSel.selectedIndex];
    if (cur && cur.hidden) atcSel.value = 'all';
}
filterAtcDropdown();

// Instant client-side 3-state column sorting (Click 1: default dir, Click 2: reverse, Click 3: reset)
let _txSortState = { col: null, dir: null };
function sortTxTable(btn) {
    const tbl = document.getElementById('txDataTable');
    const tbody = tbl ? tbl.querySelector('tbody') : null;
    if (!tbody) return;
    const rows = Array.from(tbody.querySelectorAll('tr[data-orig-idx]'));
    if (rows.length < 2) return;

    const col = btn.getAttribute('data-sort-col');
    const defDir = btn.getAttribute('data-default-dir') || 'asc';
    const altDir = defDir === 'asc' ? 'desc' : 'asc';

    if (_txSortState.col !== col) {
        _txSortState = { col, dir: defDir };
    } else if (_txSortState.dir === defDir) {
        _txSortState = { col, dir: altDir };
    } else {
        _txSortState = { col: null, dir: null };
    }

    // Update header arrow states
    tbl.querySelectorAll('.th-sort-link').forEach(el => {
        const isActive = _txSortState.col && el.getAttribute('data-sort-col') === _txSortState.col;
        el.classList.toggle('active', Boolean(isActive));
        const arrow = el.querySelector('.th-sort-arrow');
        if (arrow) {
            arrow.textContent = isActive ? (_txSortState.dir === 'asc' ? '↑' : '↓') : '↕';
        }
    });

    rows.sort((a, b) => {
        const ia = parseInt(a.getAttribute('data-orig-idx') || '0', 10);
        const ib = parseInt(b.getAttribute('data-orig-idx') || '0', 10);
        if (!_txSortState.col) return ia - ib;

        const dirMul = _txSortState.dir === 'asc' ? 1 : -1;
        if (_txSortState.col === 'atc') {
            const va = a.getAttribute('data-atc') || '';
            const vb = b.getAttribute('data-atc') || '';
            const cmp = va.localeCompare(vb);
            return cmp !== 0 ? cmp * dirMul : ia - ib;
        }
        const va = parseFloat(a.getAttribute('data-' + _txSortState.col) || '0');
        const vb = parseFloat(b.getAttribute('data-' + _txSortState.col) || '0');
        return va !== vb ? (va - vb) * dirMul : ia - ib;
    });

    rows.forEach(r => tbody.appendChild(r));
}
</script>
<script src="../assets/js/table-sort.js"></script>
<script>
GyanamTableSort({
    table: '#atcSummaryTable',
    cols: [
        { index: 0, type: 'text',    dir: 'asc' },
        { index: 1, type: 'text',    dir: 'asc' },
        { index: 2, type: 'number',  dir: 'desc' },
        { index: 3, type: 'percent', dir: 'desc' },
        { index: 4, type: 'number',  dir: 'desc' },
        { index: 5, type: 'number',  dir: 'desc' },
        { index: 6, type: 'number',  dir: 'desc' },
        { index: 7, type: 'number',  dir: 'desc' }
    ]
});
</script>

</body>
</html>