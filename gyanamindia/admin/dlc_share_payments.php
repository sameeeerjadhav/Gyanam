<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['Admin']);

$pdo = getDBConnection();
$msg = '';
$msgType = '';
if (!empty($_SESSION['dlc_pay_flash']) && is_array($_SESSION['dlc_pay_flash'])) {
    $msg = (string)($_SESSION['dlc_pay_flash']['msg'] ?? '');
    $msgType = (string)($_SESSION['dlc_pay_flash']['type'] ?? '');
    unset($_SESSION['dlc_pay_flash']);
}

// Ensure dlc_share_payments.student_ids column exists (idempotent, backward-compatible)
try {
    $col = $pdo->query("SHOW COLUMNS FROM dlc_share_payments LIKE 'student_ids'")->fetch(PDO::FETCH_ASSOC);
    if (!$col) {
        $pdo->exec("ALTER TABLE dlc_share_payments ADD COLUMN student_ids LONGTEXT DEFAULT NULL AFTER dlc_id");
    }
} catch (Exception $e) {}

// Helper: map admission_id => payment_id for Completed / Pending DLC payouts
$getDlcPayoutStudentMaps = static function (PDO $pdo, int $dlcId, ?int $excludePaymentId = null): array {
    $paid = [];
    $pending = [];
    try {
        $sql = "SELECT id, status, student_ids FROM dlc_share_payments WHERE dlc_id = ?";
        $params = [$dlcId];
        if ($excludePaymentId && $excludePaymentId > 0) {
            $sql .= " AND id <> ?";
            $params[] = $excludePaymentId;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids = json_decode((string)($row['student_ids'] ?? '[]'), true);
            if (!is_array($ids)) continue;
            foreach ($ids as $sid) {
                $sid = (int)$sid;
                if ($sid <= 0) continue;
                if (($row['status'] ?? '') === 'Completed') {
                    $paid[$sid] = (int)$row['id'];
                } else {
                    $pending[$sid] = (int)$row['id'];
                }
            }
        }
    } catch (Exception $e) {}
    return ['paid' => $paid, 'pending' => $pending];
};

// Helper: validated proof upload (finfo MIME check + 5 MB cap)
$saveDlcProofUpload = static function (array $file): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'filename' => null];
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Proof upload failed.'];
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 5 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Proof file must be under 5 MB.'];
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? (string)finfo_file($finfo, $file['tmp_name']) : '';
    if ($finfo) finfo_close($finfo);
    $mimeMap = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];
    if (!isset($mimeMap[$mime])) {
        return ['ok' => false, 'error' => 'Only JPG, PNG, WEBP, or PDF proofs are allowed.'];
    }
    $proofDir = __DIR__ . '/../uploads/payment_proofs/';
    if (!is_dir($proofDir)) @mkdir($proofDir, 0755, true);
    $fname = 'proof_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $mimeMap[$mime];
    if (!move_uploaded_file($file['tmp_name'], $proofDir . $fname)) {
        return ['ok' => false, 'error' => 'Could not save uploaded proof file.'];
    }
    return ['ok' => true, 'filename' => $fname];
};

// ── Handle POST: record new payment ────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_payment'])) {
    if (!requireValidCsrf('bool')) {
        $msg = 'Invalid or expired security token. Please refresh and try again.';
        $msgType = 'error';
    } else {
    $dlcId      = (int)($_POST['dlc_id'] ?? 0);
    $amount     = (float)($_POST['amount'] ?? 0);
    $payDate    = trim((string)($_POST['payment_date'] ?? ''));
    $payMode    = trim($_POST['payment_mode'] ?? 'Bank Transfer');
    $refNo      = trim($_POST['reference_no'] ?? '');
    $remarks    = trim($_POST['remarks'] ?? '');
    $status     = in_array($_POST['status'] ?? '', ['Completed','Pending'], true) ? $_POST['status'] : 'Completed';
    $rawStuIds  = isset($_POST['student_ids']) && is_array($_POST['student_ids']) ? $_POST['student_ids'] : [];
    $selectedIds = array_values(array_unique(array_filter(array_map('intval', $rawStuIds), static fn($id) => $id > 0)));
    $allowCustom = !empty($_POST['allow_custom_amount']);

    // Validate selected students against DLC's HO-share-paid eligible students
    $storedStudentIds = null;
    if ($dlcId > 0) {
        $calcChk = calculateDlcShareSummary($pdo, $dlcId, true);
        $eligibleMap = [];
        foreach ($calcChk['students'] as $es) {
            $eligibleMap[(int)$es['id']] = (float)$es['dlc_share'];
        }
        $maps = $getDlcPayoutStudentMaps($pdo, $dlcId, null);

        if (!empty($selectedIds)) {
            $calcTotal = 0.0;
            foreach ($selectedIds as $sid) {
                if (!isset($eligibleMap[$sid])) {
                    $msg = "Student admission #{$sid} is not eligible for this DLC payout.";
                    $msgType = 'error';
                    break;
                }
                if ($status === 'Completed' && isset($maps['paid'][$sid])) {
                    $msg = "Student admission #{$sid} is already paid in DLC payment #{$maps['paid'][$sid]}.";
                    $msgType = 'error';
                    break;
                }
                $calcTotal += $eligibleMap[$sid];
            }
            if ($msgType !== 'error') {
                $storedStudentIds = json_encode($selectedIds);
                if (!$allowCustom && $calcTotal > 0) {
                    $amount = round($calcTotal, 2);
                }
            }
        } elseif (!$allowCustom) {
            $hasUnpaid = false;
            foreach (array_keys($eligibleMap) as $eid) {
                if (!isset($maps['paid'][$eid])) { $hasUnpaid = true; break; }
            }
            if ($hasUnpaid) {
                $msg = 'Select at least one student to pay (or tick "Custom lump-sum amount").';
                $msgType = 'error';
            }
        }
    }

    $proofImage = null;
    if ($msgType !== 'error' && isset($_FILES['proof_image']) && is_array($_FILES['proof_image'])) {
        $up = $saveDlcProofUpload($_FILES['proof_image']);
        if (!$up['ok']) {
            $msg = $up['error'];
            $msgType = 'error';
        } else {
            $proofImage = $up['filename'];
        }
    }

    if ($msgType !== 'error') {
        if ($dlcId && $amount > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $payDate)) {
            try {
                $stmt = $pdo->prepare("INSERT INTO dlc_share_payments (dlc_id, student_ids, amount, payment_date, payment_mode, reference_no, remarks, status, proof_image) VALUES (?,?,?,?,?,?,?,?,?)");
                $stmt->execute([$dlcId, $storedStudentIds, $amount, $payDate, $payMode, $refNo, $remarks, $status, $proofImage]);
                $_SESSION['dlc_pay_flash'] = [
                    'type' => 'success',
                    'msg'  => 'Payment recorded successfully!' . ($selectedIds ? ' (' . count($selectedIds) . ' student' . (count($selectedIds) === 1 ? '' : 's') . ')' : ''),
                ];
                header('Location: dlc_share_payments.php?history=' . $dlcId);
                exit;
            } catch (Exception $e) {
                $msg = 'Error recording payment: ' . $e->getMessage();
                $msgType = 'error';
            }
        } else {
            $msg = 'Please fill all required fields (DLC, Amount, Date).';
            $msgType = 'error';
        }
    }
    }
}

// ── Handle POST: edit existing payment ─────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_payment'])) {
    if (!requireValidCsrf('bool')) {
        $msg = 'Invalid or expired security token. Please refresh and try again.';
        $msgType = 'error';
    } else {
        $pid     = (int)($_POST['payment_id'] ?? 0);
        $amount  = (float)($_POST['amount'] ?? 0);
        $payDate = trim((string)($_POST['payment_date'] ?? ''));
        $payMode = trim((string)($_POST['payment_mode'] ?? 'Bank Transfer'));
        $refNo   = trim((string)($_POST['reference_no'] ?? ''));
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        $status  = in_array($_POST['status'] ?? '', ['Completed', 'Pending'], true) ? $_POST['status'] : 'Completed';

        $curStmt = $pdo->prepare("SELECT * FROM dlc_share_payments WHERE id = ? LIMIT 1");
        $curStmt->execute([$pid]);
        $cur = $curStmt->fetch(PDO::FETCH_ASSOC);
        if (!$cur || $amount <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $payDate)) {
            $msg = 'Valid payment, amount, and date are required.';
            $msgType = 'error';
        } else {
            $dlcIdEdit = (int)$cur['dlc_id'];
            $storedStudentIds = $cur['student_ids'] ?? null;
            $hasStudentField = !empty($_POST['student_ids_present']);
            $uploadOk = true;
            if ($hasStudentField) {
                $rawIds = isset($_POST['student_ids']) && is_array($_POST['student_ids']) ? $_POST['student_ids'] : [];
                $selIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn($id) => $id > 0)));
                $calcChk = calculateDlcShareSummary($pdo, $dlcIdEdit, true);
                $eligibleMap = [];
                foreach ($calcChk['students'] as $es) {
                    $eligibleMap[(int)$es['id']] = (float)$es['dlc_share'];
                }
                $maps = $getDlcPayoutStudentMaps($pdo, $dlcIdEdit, $pid);
                foreach ($selIds as $sid) {
                    if (!isset($eligibleMap[$sid])) {
                        $msg = "Student admission #{$sid} is not eligible for this DLC.";
                        $msgType = 'error';
                        $uploadOk = false;
                        break;
                    }
                    if ($status === 'Completed' && isset($maps['paid'][$sid])) {
                        $msg = "Student admission #{$sid} is already paid in DLC payment #{$maps['paid'][$sid]}.";
                        $msgType = 'error';
                        $uploadOk = false;
                        break;
                    }
                }
                if ($uploadOk) {
                    $storedStudentIds = !empty($selIds) ? json_encode($selIds) : null;
                }
            }

            $newProof = $cur['proof_image'] ?? null;
            $removeProof = !empty($_POST['remove_proof']);
            if ($uploadOk && isset($_FILES['proof_image']) && is_array($_FILES['proof_image']) && ($_FILES['proof_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $up = $saveDlcProofUpload($_FILES['proof_image']);
                if (!$up['ok']) {
                    $msg = $up['error'];
                    $msgType = 'error';
                    $uploadOk = false;
                } else {
                    if (!empty($newProof)) {
                        @unlink(__DIR__ . '/../uploads/payment_proofs/' . basename((string)$newProof));
                    }
                    $newProof = $up['filename'];
                }
            } elseif ($uploadOk && $removeProof && !empty($newProof)) {
                @unlink(__DIR__ . '/../uploads/payment_proofs/' . basename((string)$newProof));
                $newProof = null;
            }
            if ($uploadOk) {
                try {
                    $pdo->prepare("
                        UPDATE dlc_share_payments
                        SET student_ids = ?, amount = ?, payment_date = ?, payment_mode = ?, reference_no = ?, remarks = ?, status = ?, proof_image = ?
                        WHERE id = ?
                    ")->execute([$storedStudentIds, $amount, $payDate, $payMode, $refNo, $remarks, $status, $newProof, $pid]);
                    $_SESSION['dlc_pay_flash'] = [
                        'type' => 'success',
                        'msg'  => 'DLC payment updated successfully!',
                    ];
                    header('Location: dlc_share_payments.php?history=' . $dlcIdEdit);
                    exit;
                } catch (Exception $e) {
                    $msg = 'Error updating payment: ' . $e->getMessage();
                    $msgType = 'error';
                }
            }
        }
    }
}

// ── Handle POST: toggle Pending <-> Completed ──────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_status'])) {
    if (!requireValidCsrf('bool')) {
        $msg = 'Invalid or expired security token. Please refresh and try again.';
        $msgType = 'error';
    } else {
        $pid = (int)($_POST['payment_id'] ?? 0);
        $cur = $pdo->prepare("SELECT status FROM dlc_share_payments WHERE id = ? LIMIT 1");
        $cur->execute([$pid]);
        $curStatus = $cur->fetchColumn();
        if ($curStatus === false) {
            $msg = 'Payment record not found.';
            $msgType = 'error';
        } else {
            $next = ($curStatus === 'Completed') ? 'Pending' : 'Completed';
            $pdo->prepare("UPDATE dlc_share_payments SET status = ? WHERE id = ?")->execute([$next, $pid]);
            $msg = "Payment marked as {$next}.";
            $msgType = 'success';
        }
    }
}

// ── Handle POST: delete payment ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_payment'])) {
    if (!requireValidCsrf('bool')) {
        $msg = 'Invalid or expired security token. Please refresh and try again.';
        $msgType = 'error';
    } else {
        $pid = (int)($_POST['payment_id'] ?? 0);
        $cur = $pdo->prepare("SELECT proof_image FROM dlc_share_payments WHERE id = ? LIMIT 1");
        $cur->execute([$pid]);
        $row = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $msg = 'Payment record not found.';
            $msgType = 'error';
        } else {
            $pdo->prepare("DELETE FROM dlc_share_payments WHERE id = ?")->execute([$pid]);
            if (!empty($row['proof_image'])) {
                @unlink(__DIR__ . '/../uploads/payment_proofs/' . basename((string)$row['proof_image']));
            }
            $msg = 'DLC payment deleted.';
            $msgType = 'success';
        }
    }
}

// ── Fetch all DLCs with bank details + total paid ──────────────────────────
ensureDualMaterialCourseSchema($pdo);
$dlcs = [];
try {
    $stmt = $pdo->query("
        SELECT d.id, d.name, d.bank_name, d.account_holder, d.account_no, d.ifsc_code, d.upi_id, d.bank_updated_at,
               COALESCE(SUM(CASE WHEN sp.status='Completed' THEN sp.amount ELSE 0 END),0) AS total_paid,
               COUNT(sp.id) AS payment_count
        FROM dlc_offices d
        LEFT JOIN dlc_share_payments sp ON sp.dlc_id = d.id
        WHERE d.status='Active'
        GROUP BY d.id
        ORDER BY d.name
    ");
    $dlcs = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Enrich each DLC with per-student calculated due / pending + payout student map for picker
$grandDue = 0;
$grandPending = 0;
$dlcStudentsByDlc = [];
$dlcStudentNameMap = [];
foreach ($dlcs as &$d) {
    $did = (int)$d['id'];
    $calc = calculateDlcShareSummary($pdo, $did);
    $maps = $getDlcPayoutStudentMaps($pdo, $did, null);
    $d['share_due']      = $calc['due'];
    $d['share_pending']  = $calc['pending'];
    $d['share_students'] = $calc['student_count'];
    $d['payout_paid_map']    = $maps['paid'];
    $d['payout_pending_map'] = $maps['pending'];
    $grandDue     += $calc['due'];
    $grandPending += $calc['pending'];

    $dlcStudentsByDlc[$did] = [];
    foreach ($calc['students'] as $s) {
        $sid = (int)$s['id'];
        $fmtName = formatPersonNameTitleCase((string)$s['student_name']);
        $dlcStudentNameMap[$sid] = [
            'name' => $fmtName,
            'roll_no' => (string)($s['roll_no'] ?? ''),
            'course' => (string)($s['course'] ?? ''),
            'atc_name' => (string)($s['atc_name'] ?? ''),
            'share' => (float)$s['dlc_share'],
        ];
        $dlcStudentsByDlc[$did][] = [
            'id'         => $sid,
            'name'       => $fmtName,
            'roll_no'    => (string)($s['roll_no'] ?? ''),
            'reg_id'     => (string)($s['registration_id'] ?? ''),
            'atc_name'   => (string)($s['atc_name'] ?? ''),
            'course'     => (string)($s['course'] ?? ''),
            'dlc_share'  => (float)$s['dlc_share'],
            'paid_by'    => $maps['paid'][$sid] ?? 0,
            'pending_by' => $maps['pending'][$sid] ?? 0,
        ];
    }
}
unset($d);

// ── Fetch payment history (for modal/history view) ─────────────────────────
$histDlcId = (int)($_GET['history'] ?? 0);
$history   = [];
$histDlcName = '';
if ($histDlcId) {
    try {
        $s = $pdo->prepare("SELECT sp.*, d.name as dlc_name FROM dlc_share_payments sp JOIN dlc_offices d ON d.id=sp.dlc_id WHERE sp.dlc_id=? ORDER BY sp.payment_date DESC");
        $s->execute([$histDlcId]);
        $history = $s->fetchAll(PDO::FETCH_ASSOC);
        $histDlcName = $history[0]['dlc_name'] ?? '';
    } catch (Exception $e) {}
}

// Student-wise breakdown for a DLC
$stuDlcId = (int)($_GET['students'] ?? 0);
$stuRows  = [];
$stuDlcName = '';
$stuSummary = null;
$stuPaidMap = [];
$stuPendingMap = [];
if ($stuDlcId) {
    $stuSummary = calculateDlcShareSummary($pdo, $stuDlcId);
    $stuRows = $stuSummary['students'];
    $sMaps = $getDlcPayoutStudentMaps($pdo, $stuDlcId, null);
    $stuPaidMap = $sMaps['paid'];
    $stuPendingMap = $sMaps['pending'];
    foreach ($dlcs as $d) {
        if ((int)$d['id'] === $stuDlcId) {
            $stuDlcName = $d['name'];
            break;
        }
    }
}

// ── Full-page Record (?record=dlc_id) or Edit (?edit=payment_id) mode ──────
$recordDlcId = (int)($_GET['record'] ?? 0);
$editPayId   = (int)($_GET['edit'] ?? 0);
$formMode    = ''; // '' | 'record' | 'edit'
$formDlc     = null;
$formPayment = null;
$formStudents = [];
$formSelectedIds = [];

if ($editPayId > 0) {
    $epSt = $pdo->prepare("SELECT * FROM dlc_share_payments WHERE id = ? LIMIT 1");
    $epSt->execute([$editPayId]);
    $formPayment = $epSt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($formPayment) {
        $formMode = 'edit';
        $did = (int)$formPayment['dlc_id'];
        foreach ($dlcs as $d) {
            if ((int)$d['id'] === $did) { $formDlc = $d; break; }
        }
        $formStudents = $dlcStudentsByDlc[$did] ?? [];
        $dec = json_decode((string)($formPayment['student_ids'] ?? '[]'), true);
        $formSelectedIds = is_array($dec) ? array_map('intval', $dec) : [];
    } else {
        $msg = 'Payment record not found.';
        $msgType = 'error';
    }
} elseif ($recordDlcId > 0) {
    foreach ($dlcs as $d) {
        if ((int)$d['id'] === $recordDlcId) { $formDlc = $d; break; }
    }
    if ($formDlc) {
        $formMode = 'record';
        $formStudents = $dlcStudentsByDlc[$recordDlcId] ?? [];
    } else {
        $msg = 'DLC office not found.';
        $msgType = 'error';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>DLC Share Payments — Admin | Gyanam India</title>
    <?php include __DIR__ . '/../includes/head_fonts.php'; ?>
<link href="https://fonts.googleapis.com/css2?family=Sora:wght@400;600;700;800&family=JetBrains+Mono:wght@500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../assets/css/global.css">
<link rel="stylesheet" href="../assets/css/dashboard.css">
<link rel="stylesheet" href="../assets/css/management.css">
<link rel="stylesheet" href="../assets/css/notifications.css">

<style>
:root{
  --ind:#4f6ef7;--ind-dk:#3a57e8;--ind-soft:#eef1fe;
  --vio:#7c3aed;--em:#00c48c;--em-dk:#00a376;--em-soft:#e6faf4;
  --amb:#f59e0b;--amb-soft:#fffbeb;
  --r-md:10px;--r-lg:14px;--r-xl:20px;--r-full:9999px;
  --mono:'JetBrains Mono',monospace;
  --sh:0 1px 3px rgba(0,0,0,.06),0 1px 2px rgba(0,0,0,.04);
}
/* Card */
.mc{background:#fff;border-radius:var(--r-xl);border:1px solid var(--border-color);box-shadow:var(--sh);margin-bottom:1.5rem;overflow:hidden}
/* Table */
.dtable{width:100%;border-collapse:collapse;font-size:.875rem}
.dtable thead th{padding:.85rem 1rem;text-align:left;font-size:.7rem;font-weight:700;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.05em;border-bottom:1px solid var(--border-color);background:#fafbfc;white-space:nowrap}
.dtable tbody tr{border-bottom:1px solid #f3f5f9;transition:background .12s}
.dtable tbody tr:last-child{border-bottom:none}
.dtable tbody tr:hover{background:#fafbff}
.dtable tbody td{padding:.85rem 1rem;vertical-align:middle}
/* Badges */
.badge{display:inline-flex;align-items:center;gap:.3rem;padding:.22rem .65rem;border-radius:var(--r-full);font-size:.7rem;font-weight:700}
.badge-dot{width:5px;height:5px;border-radius:50%;background:currentColor}
.badge.done{background:var(--em-soft);color:var(--em-dk);border:1px solid #b3f0de}
.badge.pend{background:var(--amb-soft);color:#78350f;border:1px solid #fde68a}
.badge.none{background:#f3f5f9;color:var(--text-secondary);border:1px solid #e4e8f0}
/* Buttons */
.btn{display:inline-flex;align-items:center;gap:.35rem;padding:.45rem .9rem;border-radius:var(--r-md);font-size:.78rem;font-weight:700;font-family:inherit;cursor:pointer;border:none;transition:all .18s}
.btn-primary{background:linear-gradient(135deg,var(--ind),var(--ind-dk));color:#fff;box-shadow:0 3px 10px rgba(79,110,247,.25)}
.btn-primary:hover{transform:translateY(-1px);box-shadow:0 6px 16px rgba(79,110,247,.32)}
.btn-outline{background:#fff;color:var(--ind);border:1.5px solid var(--ind-soft);}
.btn-outline:hover{background:var(--ind-soft)}
.btn-sm{padding:.35rem .7rem;font-size:.76rem}
.btn svg{width:13px;height:13px}
/* Alert */
.alert{padding:.78rem 1rem;border-radius:var(--r-lg);font-size:.875rem;font-weight:600;margin-bottom:1.2rem;display:flex;align-items:center;gap:.5rem}
.alert svg{width:14px;height:14px;flex-shrink:0}
.alert.success{background:var(--em-soft);color:var(--em-dk);border:1px solid #b3f0de}
.alert.error{background:#fff0f0;color:#c0392b;border:1px solid #f5c6cb}
/* Bank info chip */
.bank-chip{display:flex;flex-direction:column;gap:.1rem}
.bank-chip .bn{font-weight:700;font-size:.85rem}
.bank-chip .ba{font-size:.78rem;color:var(--text-secondary);font-family:var(--mono)}
.no-bank{font-size:.78rem;color:#aaa;font-style:italic}
/* Amount */
.amt{font-family:var(--mono);font-weight:700;color:var(--em-dk);font-size:.9rem}
.ref{font-family:var(--mono);font-size:.78rem;color:var(--ind)}
/* Modal overlay */
.modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.45);backdrop-filter:blur(3px);z-index:1000;display:none;align-items:center;justify-content:center;padding:1rem}
.modal-overlay.open{display:flex}
.modal-box{background:#fff;border-radius:var(--r-xl);box-shadow:0 20px 60px rgba(0,0,0,.2);width:100%;max-width:520px;overflow:hidden;animation:slideUp .25s ease}
@keyframes slideUp{from{opacity:0;transform:translateY(20px)}to{opacity:1;transform:translateY(0)}}
.modal-head{padding:1.1rem 1.4rem;display:flex;align-items:center;justify-content:space-between;background:linear-gradient(135deg,var(--ind),var(--vio))}
.modal-head-title{color:#fff;font-weight:800;font-size:1rem}
.modal-head-sub{color:rgba(255,255,255,.75);font-size:.75rem;margin-top:.1rem}
.modal-close{background:rgba(255,255,255,.2);border:none;border-radius:var(--r-md);padding:.35rem .55rem;cursor:pointer;color:#fff;display:flex;align-items:center}
.modal-close svg{width:14px;height:14px}
.modal-body{padding:1.4rem}
/* Form */
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:.85rem}
.fg{display:flex;flex-direction:column;gap:.3rem}
.fg.full{grid-column:1/-1}
.fl{font-size:.7rem;font-weight:700;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.04em}
.fc{padding:.7rem .9rem;border:1.5px solid var(--border-color);border-radius:var(--r-md);font-size:.875rem;font-family:inherit;background:#fafbfc;outline:none;transition:border-color .15s,box-shadow .15s;width:100%}
.fc:focus{border-color:var(--ind);box-shadow:0 0 0 3px rgba(79,110,247,.1)}
/* History modal table */
.hist-table{width:100%;border-collapse:collapse;font-size:.82rem}
.hist-table th{padding:.65rem .8rem;text-align:left;font-size:.68rem;font-weight:700;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.05em;border-bottom:1px solid var(--border-color)}
.hist-table td{padding:.65rem .8rem;border-bottom:1px solid #f3f5f9}
.hist-table tr:last-child td{border-bottom:none}
/* Bank detail modal */
.bank-row{display:flex;align-items:start;gap:.6rem;padding:.6rem 0;border-bottom:1px solid #f3f5f9}
.bank-row:last-child{border-bottom:none}
.bank-row-label{font-size:.72rem;font-weight:700;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.04em;width:110px;flex-shrink:0;padding-top:.1rem}
.bank-row-value{font-size:.9rem;font-weight:600;font-family:var(--mono);color:var(--text-primary)}
.bank-row-value.na{font-family:inherit;color:var(--text-secondary);font-style:italic;font-weight:400}
/* Summary counter */
.summary-bar{display:flex;align-items:center;gap:1rem;padding:.85rem 1.2rem;border-bottom:1px solid var(--border-color);background:#fafbfc;flex-wrap:wrap}
.sb-item{display:flex;flex-direction:column;gap:.1rem}
.sb-label{font-size:.68rem;font-weight:700;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.05em}
.sb-value{font-size:1.1rem;font-weight:800;color:var(--text-primary)}
.sb-value.green{color:var(--em-dk)}
.sb-div{width:1px;height:36px;background:var(--border-color)}
/* Proof image upload zone */
.proof-drop{border:1.5px dashed var(--border-color);border-radius:var(--r-md);padding:.85rem;text-align:center;cursor:pointer;transition:border-color .2s,background .2s;background:#fafbfc;position:relative}
.proof-drop:hover,.proof-drop.drag-over{border-color:var(--ind);background:var(--ind-soft)}
.proof-drop input[type=file]{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%;height:100%}
.proof-drop p{margin:.35rem 0 0;font-size:.75rem;color:var(--text-secondary)}
.proof-preview{width:100%;max-height:140px;object-fit:cover;border-radius:var(--r-md);border:1px solid var(--border-color);display:none;margin-top:.5rem}
/* Proof thumbnail in table */
.proof-thumb{width:36px;height:36px;object-fit:cover;border-radius:6px;border:1px solid var(--border-color);cursor:pointer;transition:transform .15s;display:block}
.proof-thumb:hover{transform:scale(1.1)}
/* Lightbox */
.lb-overlay{position:fixed;inset:0;background:rgba(0,0,0,.85);z-index:9999;display:none;align-items:center;justify-content:center;cursor:zoom-out}
.lb-overlay.open{display:flex}
.lb-overlay img{max-width:92vw;max-height:92vh;border-radius:var(--r-xl);box-shadow:0 20px 60px rgba(0,0,0,.5)}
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
      <div style="margin-left:.9rem">
        <h2 style="font-size:1.05rem;font-weight:800;margin:0;color:var(--text-primary)">DLC Share Payments</h2>
        <p style="font-size:.74rem;color:var(--text-secondary);margin:0">View DLC bank details &amp; record HO → DLC payments</p>
      </div>
    </div>
    <div class="header-right">
      <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
      <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
    </div>
  </header>

  <div class="page-content">

    <?php if ($msg): ?>
    <div class="alert <?= $msgType ?>">
      <?php if ($msgType === 'success'): ?>
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
      <?php else: ?>
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/></svg>
      <?php endif; ?>
      <?= htmlspecialchars($msg) ?>
    </div>
    <?php endif; ?>

<?php if ($formMode === 'record' || $formMode === 'edit'):
    $isEditForm = ($formMode === 'edit');
    $fDlcId = (int)($formDlc['id'] ?? ($formPayment['dlc_id'] ?? 0));
    $fDlcName = (string)($formDlc['name'] ?? 'DLC');
    $fSelectedSet = array_fill_keys($formSelectedIds, true);
    $fCurPayId = $isEditForm ? (int)$formPayment['id'] : 0;
    $fAmount = $isEditForm ? number_format((float)$formPayment['amount'], 2, '.', '') : '';
    $fDate = $isEditForm ? date('Y-m-d', strtotime($formPayment['payment_date'])) : date('Y-m-d');
    $fMode = $isEditForm ? (string)($formPayment['payment_mode'] ?? 'Bank Transfer') : 'Bank Transfer';
    $fStatus = $isEditForm ? (string)($formPayment['status'] ?? 'Completed') : 'Completed';
    $fRef = $isEditForm ? (string)($formPayment['reference_no'] ?? '') : '';
    $fRemarks = $isEditForm ? (string)($formPayment['remarks'] ?? '') : '';
    $fHasProof = $isEditForm && !empty($formPayment['proof_image']);
    $fProofFile = $fHasProof ? (string)$formPayment['proof_image'] : '';
    $fBackUrl = $isEditForm ? ('dlc_share_payments.php?history=' . $fDlcId) : 'dlc_share_payments.php';
    $fHasEligible = !empty($formStudents);
    $fAutoStartCustom = (!$isEditForm && !$fHasEligible);
?>
    <div style="display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;margin-bottom:1.15rem">
      <div>
        <h3 style="margin:0;font-size:1.25rem;font-weight:800;color:var(--text-primary)">
          <?= $isEditForm ? ('Edit DLC Payment #' . $fCurPayId) : 'Record HO → DLC Payment' ?>
        </h3>
        <p style="margin:.2rem 0 0;font-size:.82rem;color:var(--text-secondary)">
          <?= htmlspecialchars($fDlcName) ?>
          <?php if ($formDlc): ?>
            · Due &#8377;<?= number_format((float)$formDlc['share_due'], 0) ?>
            · Paid &#8377;<?= number_format((float)$formDlc['total_paid'], 0) ?>
            · Pending &#8377;<?= number_format((float)$formDlc['share_pending'], 0) ?>
          <?php endif; ?>
        </p>
      </div>
      <div style="display:flex;gap:.5rem;flex-wrap:wrap">
        <?php if ($formDlc && !empty($formDlc['account_no'])): ?>
          <button type="button" class="btn btn-outline" onclick='showBankModal(<?= htmlspecialchars(json_encode([
            "name" => $formDlc["name"],
            "bank_name" => $formDlc["bank_name"] ?? "",
            "account_holder" => $formDlc["account_holder"] ?? "",
            "account_no" => $formDlc["account_no"] ?? "",
            "ifsc_code" => $formDlc["ifsc_code"] ?? "",
            "upi_id" => $formDlc["upi_id"] ?? "",
          ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE), ENT_QUOTES, "UTF-8") ?>)'>View Bank Info</button>
        <?php endif; ?>
        <a href="<?= htmlspecialchars($fBackUrl) ?>" class="btn btn-outline">← Back</a>
      </div>
    </div>

    <form method="POST" enctype="multipart/form-data" id="dlcFullForm">
      <?= csrfField() ?>
      <?php if ($isEditForm): ?>
        <input type="hidden" name="edit_payment" value="1">
        <input type="hidden" name="payment_id" value="<?= $fCurPayId ?>">
        <input type="hidden" name="student_ids_present" value="1">
      <?php else: ?>
        <input type="hidden" name="record_payment" value="1">
        <input type="hidden" name="dlc_id" value="<?= $fDlcId ?>">
      <?php endif; ?>

      <!-- Card 1: Student Selection -->
      <div class="mc">
        <div class="summary-bar" style="justify-content:space-between">
          <div>
            <div style="font-weight:800;font-size:.95rem;color:var(--text-primary)">1. Select Students to Pay</div>
            <div style="font-size:.75rem;color:var(--text-secondary);margin-top:.15rem">Only students whose ATC has already paid HO share are listed.</div>
          </div>
          <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
            <input type="search" id="stuPickSearch" class="fc" placeholder="Search student, roll, ATC…" style="width:220px;padding:.42rem .75rem;font-size:.8rem" oninput="filterDlcFullStudents()">
            <button type="button" class="btn btn-outline btn-sm" onclick="toggleDlcFullStudents(true)">Select Unpaid</button>
            <button type="button" class="btn btn-outline btn-sm" onclick="toggleDlcFullStudents(false)">Clear</button>
            <?php if ($isEditForm): ?>
              <button type="button" class="btn btn-primary btn-sm" onclick="recalcDlcFullAmount(true)">Recalc Amount</button>
            <?php endif; ?>
          </div>
        </div>
        <div style="overflow-x:auto">
          <table class="dtable" id="dlcFullStuTable">
            <thead>
              <tr>
                <th style="width:44px"></th>
                <th>#</th>
                <th>Student</th>
                <th>Roll / Reg</th>
                <th>ATC Center</th>
                <th>Course</th>
                <th>DLC Share</th>
                <th>Payout Status</th>
              </tr>
            </thead>
            <tbody>
            <?php if (empty($formStudents)): ?>
              <tr><td colspan="8" style="text-align:center;padding:2.5rem;color:var(--text-secondary)">No HO-share-paid eligible students found for this DLC yet.</td></tr>
            <?php else: $sn = 0; foreach ($formStudents as $fs): $sn++;
              $fsid = (int)$fs['id'];
              $paidOther = ((int)$fs['paid_by'] > 0 && (int)$fs['paid_by'] !== $fCurPayId);
              $pendOther = ((int)$fs['pending_by'] > 0 && (int)$fs['pending_by'] !== $fCurPayId);
              $isChecked = $isEditForm ? isset($fSelectedSet[$fsid]) : (!$fs['paid_by'] && !$fs['pending_by']);
              $blob = strtolower(trim($fs['name'] . ' ' . $fs['roll_no'] . ' ' . $fs['reg_id'] . ' ' . $fs['atc_name'] . ' ' . $fs['course']));
            ?>
              <tr class="dlc-stu-pick-row" data-search="<?= htmlspecialchars($blob, ENT_QUOTES, 'UTF-8') ?>" style="<?= $paidOther ? 'opacity:.55' : '' ?>">
                <td>
                  <input type="checkbox" class="dlc-full-cb" name="student_ids[]" value="<?= $fsid ?>" data-share="<?= (float)$fs['dlc_share'] ?>" <?= $isChecked ? 'checked' : '' ?> <?= $paidOther ? 'disabled' : '' ?> onchange="recalcDlcFullAmount(<?= $isEditForm ? 'false' : 'true' ?>)" style="width:17px;height:17px;accent-color:var(--ind);cursor:<?= $paidOther ? 'not-allowed' : 'pointer' ?>">
                </td>
                <td style="color:var(--text-secondary)"><?= $sn ?></td>
                <td style="font-weight:700"><?= htmlspecialchars($fs['name']) ?></td>
                <td style="font-family:var(--mono);font-size:.78rem">
                  <?= htmlspecialchars($fs['roll_no']) ?>
                  <?php if ($fs['reg_id'] !== ''): ?><div style="color:var(--text-secondary)"><?= htmlspecialchars($fs['reg_id']) ?></div><?php endif; ?>
                </td>
                <td><?= htmlspecialchars($fs['atc_name']) ?></td>
                <td><?= htmlspecialchars($fs['course']) ?></td>
                <td class="amt">&#8377;<?= number_format((float)$fs['dlc_share'], 0) ?></td>
                <td>
                  <?php if ($paidOther): ?>
                    <span class="badge done"><span class="badge-dot"></span>Paid #<?= (int)$fs['paid_by'] ?></span>
                  <?php elseif ($pendOther): ?>
                    <span class="badge pend"><span class="badge-dot"></span>Pending #<?= (int)$fs['pending_by'] ?></span>
                  <?php elseif ($isEditForm && isset($fSelectedSet[$fsid])): ?>
                    <span class="badge done"><span class="badge-dot"></span>In this payout</span>
                  <?php else: ?>
                    <span class="badge none">Unpaid</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
        <div class="summary-bar" style="justify-content:space-between;border-top:1px solid var(--border-color);border-bottom:none">
          <div id="dlcFullSelSummary" style="font-weight:800;font-size:.9rem;color:var(--ind)">0 student(s) selected · &#8377;0</div>
          <?php if (!$isEditForm): ?>
          <label style="display:inline-flex;align-items:center;gap:.4rem;font-size:.82rem;font-weight:600;color:var(--text-secondary);cursor:pointer">
            <input type="checkbox" name="allow_custom_amount" id="dlcFullAllowCustom" value="1" <?= $fAutoStartCustom ? 'checked' : '' ?> onchange="onDlcFullCustomToggle()"> Custom lump-sum amount (manual override)
          </label>
          <?php endif; ?>
        </div>
      </div>

      <!-- Card 2: Payment Details & Proof -->
      <div class="mc">
        <div class="summary-bar">
          <div style="font-weight:800;font-size:.95rem;color:var(--text-primary)">2. Payment Details &amp; Proof</div>
        </div>
        <div style="padding:1.35rem 1.4rem">
          <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:1rem">
            <div class="fg">
              <label class="fl" for="dlcFullAmount">Amount (₹) *</label>
              <input type="number" id="dlcFullAmount" name="amount" class="fc" min="0.01" step="0.01" value="<?= htmlspecialchars($fAmount) ?>" required <?= (!$isEditForm && !$fAutoStartCustom) ? 'readonly style="background:#f1f5f9;font-family:var(--mono);font-weight:800;color:var(--em-dk)"' : 'style="font-family:var(--mono);font-weight:800;color:var(--em-dk)"' ?>>
            </div>
            <div class="fg">
              <label class="fl" for="dlcFullDate">Payment Date *</label>
              <input type="date" id="dlcFullDate" name="payment_date" class="fc" value="<?= htmlspecialchars($fDate) ?>" required>
            </div>
            <div class="fg">
              <label class="fl" for="dlcFullMode">Payment Mode</label>
              <select id="dlcFullMode" name="payment_mode" class="fc">
                <?php foreach (['Bank Transfer','UPI','NEFT','RTGS','IMPS','Cheque','Cash'] as $pm): ?>
                  <option <?= $fMode === $pm ? 'selected' : '' ?>><?= $pm ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="fg">
              <label class="fl" for="dlcFullStatus">Status</label>
              <select id="dlcFullStatus" name="status" class="fc">
                <option value="Completed" <?= $fStatus === 'Completed' ? 'selected' : '' ?>>Completed</option>
                <option value="Pending" <?= $fStatus === 'Pending' ? 'selected' : '' ?>>Pending</option>
              </select>
            </div>
            <div class="fg">
              <label class="fl" for="dlcFullRef">Reference / UTR No.</label>
              <input type="text" id="dlcFullRef" name="reference_no" class="fc" value="<?= htmlspecialchars($fRef) ?>" placeholder="Transaction / UTR ID">
            </div>
            <div class="fg">
              <label class="fl" for="dlcFullRemarks">Remarks</label>
              <input type="text" id="dlcFullRemarks" name="remarks" class="fc" value="<?= htmlspecialchars($fRemarks) ?>" placeholder="Optional note">
            </div>
          </div>

          <div class="fg" style="margin-top:1.1rem">
            <label class="fl">Payment Proof <span style="color:#94a3b8;font-weight:500;text-transform:none">(screenshot/receipt — optional, JPG/PNG/WEBP/PDF, max 5 MB)</span></label>
            <div class="proof-drop" id="proofDrop">
              <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:var(--ind)"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
              <p>Click or drag &amp; drop screenshot / receipt here</p>
              <input type="file" name="proof_image" id="proofFile" accept="image/jpeg,image/png,image/webp,application/pdf">
            </div>
            <img id="proofPreview" class="proof-preview" alt="Proof preview" style="max-width:340px">
            <?php if ($fHasProof): ?>
              <div style="display:flex;align-items:center;gap:1rem;margin-top:.65rem;flex-wrap:wrap">
                <a href="../uploads/payment_proofs/<?= rawurlencode($fProofFile) ?>" target="_blank" rel="noopener" class="btn btn-outline btn-sm">View Current Proof</a>
                <label style="display:inline-flex;align-items:center;gap:.35rem;font-size:.8rem;color:#be123c;cursor:pointer">
                  <input type="checkbox" name="remove_proof" value="1"> Remove existing proof file
                </label>
              </div>
            <?php endif; ?>
          </div>

          <div style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;margin-top:1.4rem;padding-top:1.1rem;border-top:1px solid var(--border-color)">
            <a href="<?= htmlspecialchars($fBackUrl) ?>" class="btn btn-outline" style="padding:.72rem 1.25rem">Cancel</a>
            <button type="submit" class="btn btn-primary" style="padding:.78rem 1.75rem;font-size:.88rem">
              <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
              <?= $isEditForm ? 'Save Changes' : 'Save Payment Record' ?>
            </button>
          </div>
        </div>
      </div>
    </form>
<?php else: ?>
<?php
// Summary stats
$totalDLCs        = count($dlcs);
$dlcsWithBank     = count(array_filter($dlcs, function($d){ return !empty($d['account_no']); }));
$grandTotal       = array_sum(array_column($dlcs, 'total_paid'));
?>
    <!-- Summary Bar -->
    <div class="mc">
      <div class="summary-bar">
        <div class="sb-item">
          <span class="sb-label">Active DLCs</span>
          <span class="sb-value"><?= $totalDLCs ?></span>
        </div>
        <div class="sb-div"></div>
        <div class="sb-item">
          <span class="sb-label">Bank Details Submitted</span>
          <span class="sb-value"><?= $dlcsWithBank ?> / <?= $totalDLCs ?></span>
        </div>
        <div class="sb-div"></div>
        <div class="sb-item">
          <span class="sb-label">Total DLC Due (share-paid students)</span>
          <span class="sb-value">&#8377;<?= number_format($grandDue, 0) ?></span>
        </div>
        <div class="sb-div"></div>
        <div class="sb-item">
          <span class="sb-label">Total Paid to DLCs</span>
          <span class="sb-value green">&#8377;<?= number_format($grandTotal, 0) ?></span>
        </div>
        <div class="sb-div"></div>
        <div class="sb-item">
          <span class="sb-label">Pending to Pay</span>
          <span class="sb-value" style="color:#c2410c">&#8377;<?= number_format($grandPending, 0) ?></span>
        </div>
      </div>

      <!-- DLCs Table -->
      <div style="overflow-x:auto">
        <table class="dtable" id="dlcOverviewTable">
          <thead>
            <tr>
              <th>DLC Office</th>
              <th>Bank Details</th>
              <th>Students (HO paid)</th>
              <th>DLC Due</th>
              <th>Paid</th>
              <th>Pending</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($dlcs as $d): ?>
          <?php $hasBank = !empty($d['account_no']); ?>
          <tr>
            <td>
              <div style="font-weight:700;font-size:.9rem"><?= htmlspecialchars($d['name']) ?></div>
              <?php if ($d['bank_updated_at']): ?>
              <div style="font-size:.72rem;color:var(--text-secondary);margin-top:.15rem">
                Updated <?= date('d M Y', strtotime($d['bank_updated_at'])) ?>
              </div>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($hasBank): ?>
              <div class="bank-chip">
                <span class="bn"><?= htmlspecialchars($d['bank_name'] ?: 'N/A') ?></span>
                <span class="ba">A/C: ****<?= substr($d['account_no'], -4) ?></span>
                <?php if ($d['upi_id']): ?><span style="font-size:.72rem;color:var(--ind)"><?= htmlspecialchars($d['upi_id']) ?></span><?php endif; ?>
              </div>
              <?php else: ?>
              <span class="no-bank">Not submitted yet</span>
              <?php endif; ?>
            </td>
            <td>
              <a href="dlc_share_payments.php?students=<?= (int)$d['id'] ?>" style="font-weight:800;color:#3730a3;text-decoration:none">
                <?= (int)$d['share_students'] ?> student<?= (int)$d['share_students'] === 1 ? '' : 's' ?>
              </a>
            </td>
            <td class="amt" style="color:#1f2937">&#8377;<?= number_format((float)$d['share_due'], 0) ?></td>
            <td class="amt">&#8377;<?= number_format($d['total_paid'], 0) ?></td>
            <td class="amt" style="color:#c2410c">&#8377;<?= number_format((float)$d['share_pending'], 0) ?></td>
            <td>
              <div style="display:flex;gap:.4rem;flex-wrap:wrap">
                <?php if ($hasBank): ?>
                <button class="btn btn-outline btn-sm" onclick='showBankModal(<?= htmlspecialchars(json_encode($d)) ?>)'>
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg>
                  Bank Info
                </button>
                <?php endif; ?>
                <a href="dlc_share_payments.php?record=<?= (int)$d['id'] ?>" class="btn btn-primary btn-sm">
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                  Record Payment
                </a>
                <a href="dlc_share_payments.php?students=<?= (int)$d['id'] ?>" class="btn btn-outline btn-sm">Per student</a>
                <?php if ($d['payment_count'] > 0): ?>
                <a href="dlc_share_payments.php?history=<?= $d['id'] ?>" class="btn btn-outline btn-sm">
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                  History
                </a>
                <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($dlcs)): ?>
          <tr><td colspan="7" style="text-align:center;padding:2.5rem;color:var(--text-secondary)">No active DLC offices found.</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php if ($stuDlcId): ?>
    <div class="mc" style="margin-top:1.25rem">
      <div class="summary-bar" style="justify-content:space-between">
        <div>
          <div class="sb-label">Per-student DLC share</div>
          <div class="sb-value" style="font-size:1rem"><?= htmlspecialchars($stuDlcName ?: 'DLC') ?></div>
          <div style="font-size:.75rem;color:var(--text-secondary);margin-top:.2rem">
            Only students whose ATC has already paid HO share are listed. Due &#8377;<?= number_format((float)($stuSummary['due'] ?? 0), 0) ?>
            · Paid &#8377;<?= number_format((float)($stuSummary['paid'] ?? 0), 0) ?>
            · Pending &#8377;<?= number_format((float)($stuSummary['pending'] ?? 0), 0) ?>
          </div>
        </div>
        <a href="dlc_share_payments.php" class="btn btn-outline btn-sm">← Back</a>
      </div>
      <div style="overflow-x:auto">
        <table class="dtable" id="dlcStudentsTable">
          <thead>
            <tr>
              <th>#</th>
              <th>Student</th>
              <th>Roll / Reg</th>
              <th>ATC</th>
              <th>Course</th>
              <th>Material</th>
              <th>DLC Share</th>
              <th>Payout Status</th>
              <th>Admitted</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($stuRows)): ?>
              <tr><td colspan="9" style="text-align:center;padding:2rem;color:var(--text-secondary)">No HO-share-paid students with DLC share yet for this DLC.</td></tr>
            <?php else: $n=0; foreach ($stuRows as $s): $n++; $sid = (int)$s['id']; ?>
              <tr>
                <td><?= $n ?></td>
                <td style="font-weight:700"><?= htmlspecialchars(formatPersonNameTitleCase((string)$s['student_name'])) ?></td>
                <td style="font-family:var(--mono);font-size:.78rem">
                  <?= htmlspecialchars($s['roll_no']) ?>
                  <?php if (!empty($s['registration_id'])): ?><div style="color:var(--text-secondary)"><?= htmlspecialchars($s['registration_id']) ?></div><?php endif; ?>
                </td>
                <td><?= htmlspecialchars($s['atc_name']) ?></td>
                <td><?= htmlspecialchars($s['course']) ?></td>
                <td><?= htmlspecialchars($s['material_type'] ?: '—') ?></td>
                <td class="amt">&#8377;<?= number_format((float)$s['dlc_share'], 0) ?></td>
                <td>
                  <?php if (isset($stuPaidMap[$sid])): ?>
                    <span class="badge done"><span class="badge-dot"></span>Paid #<?= (int)$stuPaidMap[$sid] ?></span>
                  <?php elseif (isset($stuPendingMap[$sid])): ?>
                    <span class="badge pend"><span class="badge-dot"></span>Pending #<?= (int)$stuPendingMap[$sid] ?></span>
                  <?php else: ?>
                    <span class="badge none">Unpaid</span>
                  <?php endif; ?>
                </td>
                <td><?= $s['admission_date'] ? date('d M Y', strtotime($s['admission_date'])) : '—' ?></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>

    <!-- Payment History (shown when ?history=X) -->
    <?php if ($histDlcId && !empty($history)): ?>
    <div class="mc">
      <div style="padding:.9rem 1.2rem;border-bottom:1px solid var(--border-color);background:#fafbfc;display:flex;align-items:center;justify-content:space-between">
        <div>
          <span style="font-weight:800;font-size:.95rem">Payment History — <?= htmlspecialchars($histDlcName) ?></span>
          <span style="font-size:.75rem;color:var(--text-secondary);margin-left:.75rem"><?= count($history) ?> records</span>
        </div>
        <a href="dlc_share_payments.php" class="btn btn-outline btn-sm">
          <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
          Close
        </a>
      </div>
      <div style="overflow-x:auto">
        <table class="hist-table" id="dlcHistTable">
          <thead><tr><th>#</th><th>Date</th><th>Students</th><th>Amount</th><th>Mode</th><th>Reference / UTR</th><th>Remarks</th><th>Proof</th><th>Status</th><th>Actions</th></tr></thead>
          <tbody>
          <?php foreach ($history as $i => $h):
            $hStuIds = json_decode((string)($h['student_ids'] ?? '[]'), true);
            $hStuIds = is_array($hStuIds) ? array_values(array_map('intval', $hStuIds)) : [];
            $hStuTooltip = [];
            foreach ($hStuIds as $hsid) {
              if (isset($dlcStudentNameMap[$hsid])) {
                $hStuTooltip[] = $dlcStudentNameMap[$hsid]['name'] . ' (₹' . number_format($dlcStudentNameMap[$hsid]['share'], 0) . ')';
              }
            }
          ?>
          <tr>
            <td style="color:var(--text-secondary)"><?= $i+1 ?></td>
            <td style="font-weight:600"><?= date('d M Y', strtotime($h['payment_date'])) ?></td>
            <td>
              <?php if (!empty($hStuIds)): ?>
                <span class="badge done" title="<?= htmlspecialchars(implode(', ', $hStuTooltip), ENT_QUOTES, 'UTF-8') ?>" style="cursor:help"><?= count($hStuIds) ?> student<?= count($hStuIds)===1?'':'s' ?></span>
              <?php else: ?>
                <span class="badge none">Manual</span>
              <?php endif; ?>
            </td>
            <td class="amt">&#8377;<?= number_format($h['amount'], 2) ?></td>
            <td><?= htmlspecialchars($h['payment_mode']) ?></td>
            <td class="ref"><?= htmlspecialchars($h['reference_no'] ?? '—') ?></td>
            <td style="color:var(--text-secondary)"><?= htmlspecialchars($h['remarks'] ?? '—') ?></td>
            <td>
              <?php if (!empty($h['proof_image'])): ?>
              <?php $proofExt = strtolower(pathinfo((string)$h['proof_image'], PATHINFO_EXTENSION)); ?>
              <?php if ($proofExt === 'pdf'): ?>
              <a href="../uploads/payment_proofs/<?= rawurlencode($h['proof_image']) ?>" target="_blank" rel="noopener" class="btn btn-outline btn-sm">PDF</a>
              <?php else: ?>
              <img src="../uploads/payment_proofs/<?= htmlspecialchars($h['proof_image']) ?>" class="proof-thumb" onclick="openLightbox(this.src)" title="Click to enlarge">
              <?php endif; ?>
              <?php else: ?>
              <span style="color:#ccc;font-size:.75rem">—</span>
              <?php endif; ?>
            </td>
            <td><span class="badge <?= $h['status']==='Completed'?'done':'pend' ?>"><span class="badge-dot"></span><?= htmlspecialchars($h['status']) ?></span></td>
            <td style="white-space:nowrap">
              <div style="display:flex;gap:.35rem;flex-wrap:wrap">
                <form method="POST" style="display:inline;margin:0">
                  <?= csrfField() ?>
                  <input type="hidden" name="toggle_status" value="1">
                  <input type="hidden" name="payment_id" value="<?= (int)$h['id'] ?>">
                  <button type="submit" class="btn btn-outline btn-sm" title="<?= $h['status']==='Completed' ? 'Mark Pending' : 'Mark Completed' ?>">
                    <?= $h['status']==='Completed' ? 'Mark Pending' : 'Mark Completed' ?>
                  </button>
                </form>
                <a href="dlc_share_payments.php?edit=<?= (int)$h['id'] ?>" class="btn btn-outline btn-sm">Edit</a>
                <form method="POST" style="display:inline;margin:0" onsubmit="return confirm('Delete this DLC payment record of ₹<?= number_format((float)$h['amount'], 2) ?>?');">
                  <?= csrfField() ?>
                  <input type="hidden" name="delete_payment" value="1">
                  <input type="hidden" name="payment_id" value="<?= (int)$h['id'] ?>">
                  <button type="submit" class="btn btn-outline btn-sm" style="color:#be123c;border-color:#fecdd3">Delete</button>
                </form>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>
<?php endif; /* end overview vs full-page record/edit */ ?>

  </div><!-- /page-content -->
</main>
</div>

<!-- ── Bank Info Modal ── -->
<div class="modal-overlay" id="bankModal">
  <div class="modal-box">
    <div class="modal-head">
      <div>
        <div class="modal-head-title">Bank Details</div>
        <div class="modal-head-sub" id="bankModalDlcName"></div>
      </div>
      <button class="modal-close" onclick="closeBankModal()">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <div class="modal-body" id="bankModalBody"></div>
  </div>
</div>

<script src="../assets/js/dashboard.js"></script>
<script>
function showBankModal(d) {
    document.getElementById('bankModalDlcName').textContent = d.name;
    const rows = [
        ['Bank Name',       d.bank_name       || '—'],
        ['Account Holder',  d.account_holder  || '—'],
        ['Account Number',  d.account_no      || '—'],
        ['IFSC Code',       d.ifsc_code       || '—'],
        ['UPI ID',          d.upi_id          || '—'],
    ];
    document.getElementById('bankModalBody').innerHTML = rows.map(([l,v]) =>
        `<div class="bank-row">
          <span class="bank-row-label">${l}</span>
          <span class="bank-row-value${v==='—'?' na':''}">${String(v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]))}</span>
        </div>`).join('');
    document.getElementById('bankModal').classList.add('open');
}
function closeBankModal() { document.getElementById('bankModal').classList.remove('open'); }
document.getElementById('bankModal').addEventListener('click', e => { if (e.target.id === 'bankModal') closeBankModal(); });

// ── Full-page Record / Edit student picker controls ──
function recalcDlcFullAmount(updateInput) {
    const sumEl = document.getElementById('dlcFullSelSummary');
    if (!sumEl) return;
    let count = 0, total = 0;
    document.querySelectorAll('.dlc-full-cb:checked').forEach(cb => {
        count++;
        total += parseFloat(cb.dataset.share || '0') || 0;
    });
    sumEl.textContent = `${count} student(s) selected · ₹${total.toLocaleString('en-IN', { maximumFractionDigits: 2 })}`;
    const customEl = document.getElementById('dlcFullAllowCustom');
    const amtEl = document.getElementById('dlcFullAmount');
    if (updateInput && amtEl && (!customEl || !customEl.checked)) {
        amtEl.value = total > 0 ? total.toFixed(2) : '';
    }
}

function toggleDlcFullStudents(selectAll) {
    document.querySelectorAll('.dlc-stu-pick-row').forEach(row => {
        if (row.style.display === 'none') return;
        const cb = row.querySelector('.dlc-full-cb:not(:disabled)');
        if (cb) cb.checked = !!selectAll;
    });
    recalcDlcFullAmount(<?= $formMode === 'edit' ? 'false' : 'true' ?>);
}

function onDlcFullCustomToggle() {
    const customEl = document.getElementById('dlcFullAllowCustom');
    const amtEl = document.getElementById('dlcFullAmount');
    if (!customEl || !amtEl) return;
    amtEl.readOnly = !customEl.checked;
    amtEl.style.background = customEl.checked ? '#fafbfc' : '#f1f5f9';
    if (!customEl.checked) recalcDlcFullAmount(true);
}

function filterDlcFullStudents() {
    const q = (document.getElementById('stuPickSearch')?.value || '').trim().toLowerCase();
    document.querySelectorAll('.dlc-stu-pick-row').forEach(row => {
        row.style.display = (!q || (row.dataset.search || '').includes(q)) ? '' : 'none';
    });
}

// Initialise summary on full-page load
recalcDlcFullAmount(<?= $formMode === 'record' ? 'true' : 'false' ?>);

// Proof image preview (present only on full-page Record/Edit)
const proofFile    = document.getElementById('proofFile');
const proofPreview = document.getElementById('proofPreview');
const proofDrop    = document.getElementById('proofDrop');
if (proofFile && proofPreview && proofDrop) {
    proofFile.addEventListener('change', function() {
        const file = this.files[0];
        if (file && file.type.startsWith('image/')) {
            const reader = new FileReader();
            reader.onload = e => { proofPreview.src = e.target.result; proofPreview.style.display = 'block'; };
            reader.readAsDataURL(file);
        } else {
            proofPreview.style.display = 'none';
        }
    });
    proofDrop.addEventListener('dragover',  e => { e.preventDefault(); proofDrop.classList.add('drag-over'); });
    proofDrop.addEventListener('dragleave', () => proofDrop.classList.remove('drag-over'));
    proofDrop.addEventListener('drop', e => {
        e.preventDefault(); proofDrop.classList.remove('drag-over');
        const file = e.dataTransfer.files[0];
        if (file) { proofFile.files = e.dataTransfer.files; proofFile.dispatchEvent(new Event('change')); }
    });
}

// Lightbox
const lb = Object.assign(document.createElement('div'), {className:'lb-overlay'});
lb.innerHTML = '<img id="lbImg">';
document.body.appendChild(lb);
lb.addEventListener('click', () => lb.classList.remove('open'));
function openLightbox(src) {
    document.getElementById('lbImg').src = src;
    lb.classList.add('open');
}
</script>
<script src="../assets/js/table-sort.js"></script>
<script>
GyanamTableSort({
    table: '#dlcOverviewTable',
    cols: [
        { index: 0, type: 'text',   dir: 'asc' },
        { index: 2, type: 'number', dir: 'desc' },
        { index: 3, type: 'number', dir: 'desc' },
        { index: 4, type: 'number', dir: 'desc' },
        { index: 5, type: 'number', dir: 'desc' }
    ]
});
GyanamTableSort({
    table: '#dlcStudentsTable',
    cols: [
        { index: 1, type: 'text',   dir: 'asc' },
        { index: 2, type: 'text',   dir: 'asc' },
        { index: 3, type: 'text',   dir: 'asc' },
        { index: 4, type: 'text',   dir: 'asc' },
        { index: 5, type: 'text',   dir: 'asc' },
        { index: 6, type: 'number', dir: 'desc' },
        { index: 7, type: 'text',   dir: 'asc' },
        { index: 8, type: 'date',   dir: 'desc' }
    ]
});
GyanamTableSort({
    table: '#dlcHistTable',
    cols: [
        { index: 1, type: 'date',   dir: 'desc' },
        { index: 2, type: 'number', dir: 'desc' },
        { index: 3, type: 'number', dir: 'desc' },
        { index: 4, type: 'text',   dir: 'asc' },
        { index: 8, type: 'text',   dir: 'asc' }
    ]
});
GyanamTableSort({
    table: '#dlcFullStuTable',
    cols: [
        { index: 1, type: 'text',   dir: 'asc' },
        { index: 2, type: 'text',   dir: 'asc' },
        { index: 3, type: 'text',   dir: 'asc' },
        { index: 4, type: 'text',   dir: 'asc' },
        { index: 5, type: 'number', dir: 'desc' },
        { index: 6, type: 'text',   dir: 'asc' }
    ]
});
</script>
</body>
</html>
