<?php
/**
 * Gyanam Portal — ATC: Exam Schedules & Assignments
 * Tabular layout with bulk slot/date/time assignment.
 * Uses local exam_schedules table + optional Exam Portal API sync.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
if (file_exists(__DIR__ . '/../includes/notifications.php'))
    require_once __DIR__ . '/../includes/notifications.php';
if (file_exists(__DIR__ . '/../includes/exam_integration.php'))
    require_once __DIR__ . '/../includes/exam_integration.php';

requireLogin(['ATC CENTER']);

$pdo = getDBConnection();
$userName = sanitize(getUserName());
$atcId = $_SESSION['atc_id'] ?? null;

// Fetch ATC centre name for WhatsApp messages
$atcName = 'Gyanam ATC';
try {
    $atcNameStmt = $pdo->prepare("SELECT name FROM atc_centers WHERE id = ?");
    $atcNameStmt->execute([$atcId]);
    $atcName = $atcNameStmt->fetchColumn() ?: 'Gyanam ATC';
} catch (Exception $e) {}

// ATC details
$atcDetails = [];
try {
    $s = $pdo->prepare("SELECT * FROM atc_centers WHERE id = ?");
    $s->execute([$atcId]);
    $atcDetails = $s->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {
}

function examScheduleIsDemoPortalExam(array $pe): bool
{
    $title = (string)($pe['title'] ?? $pe['exam_id'] ?? '');
    $type = (string)($pe['exam_type'] ?? '');
    return !empty($pe['is_demo'])
        || !empty($pe['is_global_practice'])
        || stripos($type, 'demo') !== false
        || stripos($type, 'practice') !== false
        || preg_match('/\bDEMO\b/i', $title) === 1;
}

// ── Fetch available MAIN exams from Exam Portal (DEMO opens automatically) ──
$portalExams = [];
$portalExamsConfigured = function_exists('fetchAvailableExams') && defined('EXAM_API_TOKEN') && EXAM_API_TOKEN !== 'PASTE_YOUR_TOKEN_HERE';
$portalExamsError = '';
try {
    if ($portalExamsConfigured) {
        $res = fetchAvailableExams();
        if (!empty($res['success']) && !empty($res['data'])) {
            $portalExams = array_values(array_filter(
                (array)$res['data'],
                static fn($pe) => is_array($pe) && !examScheduleIsDemoPortalExam($pe)
            ));
            if (empty($portalExams)) {
                $portalExamsError = 'No MAIN exams returned by Exam Portal.';
                error_log('[ExamSchedule] fetchAvailableExams returned only demo/empty exams.');
            }
        } else {
            $portalExamsError = trim((string)($res['error'] ?? 'No exams returned by Exam Portal.'));
            error_log('[ExamSchedule] fetchAvailableExams empty/failed: ' . $portalExamsError);
        }
    }
} catch (Exception $e) {
    $portalExamsError = $e->getMessage();
    error_log('[ExamSchedule] fetchAvailableExams exception: ' . $portalExamsError);
}

// ── Auto-create & auto-migrate exam_schedules table (once per deploy) ───────
try {
    if (!isSchemaFlagSet('schema_exam_schedules_v2')) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS exam_schedules (
            id               INT AUTO_INCREMENT PRIMARY KEY,
            admission_id     INT NOT NULL,
            atc_id           INT NOT NULL,
            exam_date        DATE DEFAULT NULL,
            exam_time        TIME NOT NULL DEFAULT '10:00:00',
            exam_slot        ENUM('Morning','Afternoon','Evening') NOT NULL DEFAULT 'Morning',
            exam_hall        VARCHAR(100) DEFAULT NULL,
            exam_name        VARCHAR(255) DEFAULT NULL,
            exam_portal_id   INT DEFAULT NULL,
            allowed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 1,
            exam_status      ENUM('Scheduled','Appeared','Passed','Failed','Absent') NOT NULL DEFAULT 'Scheduled',
            notes            TEXT DEFAULT NULL,
            created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at       DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_atc_id      (atc_id),
            INDEX idx_admission_id(admission_id),
            INDEX idx_exam_date   (exam_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Add columns if they don't exist (migration for older installs)
        try {
            $pdo->query("SELECT exam_slot FROM exam_schedules LIMIT 1");
        } catch (Exception $e) {
            $pdo->exec("ALTER TABLE exam_schedules ADD COLUMN exam_slot ENUM('Morning','Afternoon','Evening') NOT NULL DEFAULT 'Morning' AFTER exam_time");
        }
        try {
            $pdo->query("SELECT exam_status FROM exam_schedules LIMIT 1");
        } catch (Exception $e) {
            $pdo->exec("ALTER TABLE exam_schedules ADD COLUMN exam_status ENUM('Scheduled','Appeared','Passed','Failed','Absent') NOT NULL DEFAULT 'Scheduled' AFTER exam_hall");
        }
        try {
            $pdo->query("SELECT exam_name FROM exam_schedules LIMIT 1");
        } catch (Exception $e) {
            $pdo->exec("ALTER TABLE exam_schedules ADD COLUMN exam_name VARCHAR(255) DEFAULT NULL AFTER exam_hall");
        }
        try {
            $pdo->query("SELECT exam_portal_id FROM exam_schedules LIMIT 1");
        } catch (Exception $e) {
            $pdo->exec("ALTER TABLE exam_schedules ADD COLUMN exam_portal_id INT DEFAULT NULL AFTER exam_name");
        }
        try {
            $pdo->query("SELECT allowed_attempts FROM exam_schedules LIMIT 1");
        } catch (Exception $e) {
            $pdo->exec("ALTER TABLE exam_schedules ADD COLUMN allowed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER exam_portal_id");
        }
        markSchemaFlag('schema_exam_schedules_v2');
    }
} catch (Exception $e) {
}

function examScheduleStatusIsDone(string $status): bool
{
    return in_array($status, ['Passed', 'Failed', 'Appeared'], true);
}

/** Derive slot (Morning / Afternoon / Evening) from 24-hour HH:MM time. */
function examScheduleSlotFromTime(string $time24): string
{
    $parts = preg_split('/[:.]/', trim($time24));
    $h = isset($parts[0]) ? (int)$parts[0] : 10;
    if ($h < 12) {
        return 'Morning';
    }
    if ($h < 17) {
        return 'Afternoon';
    }
    return 'Evening';
}

function examScheduleResultLabel(array $sub): string
{
    $raw = strtolower(trim((string)($sub['result'] ?? ($sub['status'] ?? ''))));
    if ($raw === 'pass' || $raw === 'passed') {
        return 'Passed';
    }
    if ($raw === 'fail' || $raw === 'failed') {
        return 'Failed';
    }
    if ($raw === 'absent') {
        return 'Absent';
    }
    $score = (float)($sub['score'] ?? 0);
    $passing = (float)($sub['passing_score'] ?? 60);
    if ($raw !== '' || $score > 0) {
        return $score >= $passing ? 'Passed' : 'Failed';
    }
    return 'Appeared';
}

/** Portal result for each admission: Passed, Failed, Absent, or Appeared. */
function examSchedulePortalOutcomes(PDO $pdo, int $atcId, array $students): array
{
    $outcomes = [];
    if (!function_exists('examIntegrationReady') || !examIntegrationReady()) {
        return $outcomes;
    }
    $byReg = [];
    foreach ($students as $s) {
        foreach (['registration_id', 'roll_no'] as $field) {
            $reg = strtoupper(trim((string)($s[$field] ?? '')));
            if ($reg !== '') {
                $byReg[$reg] = (int)$s['id'];
            }
        }
    }
    if ($byReg === []) {
        return $outcomes;
    }
    $atcCode = '';
    $atcName = '';
    try {
        $m = $pdo->prepare('SELECT atc_code, name FROM atc_centers WHERE id = ? LIMIT 1');
        $m->execute([$atcId]);
        $row = $m->fetch(PDO::FETCH_ASSOC) ?: [];
        $atcCode = trim((string)($row['atc_code'] ?? ''));
        $atcName = trim((string)($row['name'] ?? ''));
    } catch (Throwable $e) {}
    try {
        $subs = function_exists('fetchExamSubmissionsForCentre')
            ? fetchExamSubmissionsForCentre($atcCode, $atcName)
            : [];
        foreach ($subs as $sub) {
            if (!is_array($sub) || (function_exists('examSubmissionIsDemo') && examSubmissionIsDemo($sub))) {
                continue;
            }
            $ident = strtoupper(trim((string)($sub['student']['identifier'] ?? ($sub['identifier'] ?? ''))));
            if ($ident === '' || !isset($byReg[$ident])) {
                continue;
            }
            $admId = $byReg[$ident];
            $label = examScheduleResultLabel($sub);
            if (($outcomes[$admId] ?? '') === 'Passed') {
                continue;
            }
            $outcomes[$admId] = $label;
        }
    } catch (Throwable $e) {
    }
    return $outcomes;
}

/**
 * Write Passed/Failed from the exam portal onto the schedule and return finished admission ids.
 *
 * @param array<int, array<string, mixed>> $students
 * @return array{0: array<int, array<string, mixed>>, 1: array<int, true>}
 */
function examScheduleApplyResults(PDO $pdo, int $atcId, array $students): array
{
    $outcomes = examSchedulePortalOutcomes($pdo, $atcId, $students);
    $now = time();
    $done = [];
    foreach ($students as &$s) {
        $id = (int)$s['id'];
        $label = $outcomes[$id] ?? '';
        $current = (string)($s['exam_status'] ?? '');
        $examDate = trim((string)($s['exam_date'] ?? ''));
        $dayEnd = $examDate !== '' ? strtotime($examDate . ' 23:59:59') : false;
        $dayEnded = ($dayEnd !== false && $dayEnd < $now);

        // Do not mark Absent before the scheduled day has ended.
        if ($label === 'Absent' && !$dayEnded) {
            $label = '';
        }
        if ($current === 'Absent' && $label === '' && $examDate !== '' && !$dayEnded) {
            try {
                $pdo->prepare("UPDATE exam_schedules SET exam_status = 'Scheduled' WHERE admission_id = ? AND atc_id = ? AND exam_status = 'Absent'")
                    ->execute([$id, $atcId]);
            } catch (Throwable $e) {
            }
            $s['exam_status'] = 'Scheduled';
            $current = 'Scheduled';
        }
        if (in_array($label, ['Passed', 'Failed', 'Absent'], true) && $current !== $label && !($current === 'Passed' && $label !== 'Passed')) {
            try {
                $upd = $pdo->prepare("UPDATE exam_schedules SET exam_status = ? WHERE admission_id = ? AND atc_id = ?");
                $upd->execute([$label, $id, $atcId]);
                if ($upd->rowCount() > 0) {
                    $s['exam_status'] = $label;
                } elseif ($current === '' || $current === 'Scheduled' || $current === 'Appeared') {
                    $s['exam_status'] = $label;
                }
            } catch (Throwable $e) {
                if ($current === '' || $current === 'Scheduled' || $current === 'Appeared') {
                    $s['exam_status'] = $label;
                }
            }
        }
        if (examScheduleStatusIsDone((string)($s['exam_status'] ?? '')) || examScheduleStatusIsDone($label)) {
            $done[$id] = true;
        }
    }
    unset($s);
    return [$students, $done];
}

/** Admission ids whose exam is finished locally or on the exam portal. */
function examScheduleDoneIds(PDO $pdo, int $atcId, array $students): array
{
    [, $done] = examScheduleApplyResults($pdo, $atcId, $students);
    return $done;
}

function examScheduleDoneIdSet(PDO $pdo, int $atcId, array $admIds): array
{
    $admIds = array_values(array_filter(array_map('intval', $admIds)));
    if ($admIds === []) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($admIds), '?'));
    $st = $pdo->prepare("SELECT a.id, a.registration_id, a.roll_no, es.exam_date, es.exam_time, COALESCE(es.exam_status, '') AS exam_status
                         FROM admissions a
                         LEFT JOIN exam_schedules es ON es.admission_id = a.id AND es.atc_id = a.atc_id
                         WHERE a.atc_id = ? AND a.id IN ($ph)");
    $st->execute(array_merge([$atcId], $admIds));
    return examScheduleDoneIds($pdo, $atcId, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

// ── AJAX Handlers ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    try {
        switch ($_POST['action']) {

            case 'schedule_single':
                $admId = intval($_POST['admission_id'] ?? 0);
                $date = trim($_POST['exam_date'] ?? '');
                $time = trim($_POST['exam_time'] ?? '10:00');
                $slot = examScheduleSlotFromTime($time);
                $hall = trim($_POST['exam_hall'] ?? '');
                $examName = trim($_POST['exam_name'] ?? '');
                $examPortalId = intval($_POST['exam_portal_id'] ?? 0) ?: null;
                $allowedAttempts = max(1, min(10, intval($_POST['allowed_attempts'] ?? 1)));
                if (!$admId || !$date) {
                    echo json_encode(['success' => false, 'message' => 'Missing fields.']);
                    exit;
                }
                if ($portalExamsConfigured && (!$examPortalId || $examName === '')) {
                    $msg = !empty($portalExams)
                        ? 'Please select an exam before saving.'
                        : 'Exam list could not be loaded from Exam Portal. Please refresh the page and try again.';
                    echo json_encode(['success' => false, 'message' => $msg]);
                    exit;
                }
                // Verify student belongs to this ATC
                $chk = $pdo->prepare("SELECT id, registration_id, first_name, middle_name, last_name, course, photo FROM admissions WHERE id = ? AND atc_id = ?");
                $chk->execute([$admId, $atcId]);
                $admRow = $chk->fetch(PDO::FETCH_ASSOC);
                if (!$admRow) {
                    echo json_encode(['success' => false, 'message' => 'Student not found.']);
                    exit;
                }
                if (!empty(examScheduleDoneIdSet($pdo, (int)$atcId, [$admId]))) {
                    echo json_encode(['success' => false, 'message' => 'Exam is done. This schedule cannot be edited.']);
                    exit;
                }
                // Upsert
                $ex = $pdo->prepare("SELECT id FROM exam_schedules WHERE admission_id = ? AND atc_id = ?");
                $ex->execute([$admId, $atcId]);
                if ($row = $ex->fetch()) {
                    $pdo->prepare("UPDATE exam_schedules SET exam_date=?,exam_time=?,exam_slot=?,exam_hall=?,exam_name=?,exam_portal_id=?,allowed_attempts=?,exam_status=IF(exam_status='Absent','Scheduled',exam_status) WHERE id=?")
                        ->execute([$date, $time, $slot, $hall, $examName, $examPortalId, $allowedAttempts, $row['id']]);
                } else {
                    $pdo->prepare("INSERT INTO exam_schedules(admission_id,atc_id,exam_date,exam_time,exam_slot,exam_hall,exam_name,exam_portal_id,allowed_attempts) VALUES(?,?,?,?,?,?,?,?,?)")
                        ->execute([$admId, $atcId, $date, $time, $slot, $hall, $examName, $examPortalId, $allowedAttempts]);
                }
                // Sync to Exam Portal: upsert profile + assign exam (bypass 90s cache & report errors)
                $syncWarn = '';
                if ($examPortalId && !empty($admRow['registration_id'])) {
                    try {
                        if (function_exists('fetchExamStudents') && defined('EXAM_API_TOKEN') && EXAM_API_TOKEN !== 'PASTE_YOUR_TOKEN_HERE') {
                            $atcCodeStmt = $pdo->prepare("SELECT atc_code FROM atc_centers WHERE id = ?");
                            $atcCodeStmt->execute([$atcId]);
                            $syncAtcCode = $atcCodeStmt->fetchColumn() ?: 'ATC' . $atcId;
                            $syncName = studentDisplayNameFrom($admRow);
                            $portalSlot = (stripos($slot, 'afternoon') !== false || stripos($slot, 'slot2') !== false) ? 'SLOT2'
                                : ((stripos($slot, 'evening') !== false || stripos($slot, 'slot3') !== false) ? 'SLOT3' : 'SLOT1');
                            if (function_exists('syncStudentToExamPortal')) {
                                $sRes = syncStudentToExamPortal(
                                    $admRow['registration_id'],
                                    $syncName,
                                    $syncAtcCode,
                                    $portalSlot,
                                    strtoupper($slot),
                                    function_exists('examPortalAbsolutePhotoUrl') ? examPortalAbsolutePhotoUrl($admRow['photo'] ?? null) : null,
                                    $admRow['course'] ?? null
                                );
                                if (empty($sRes['success'])) {
                                    error_log('[ExamSchedule] sync failed for ' . $admRow['registration_id'] . ': ' . ($sRes['error'] ?? 'unknown'));
                                }
                            }
                            $esRes = fetchExamStudents(true);
                            $matchedPortalId = 0;
                            if (!empty($esRes['success']) && !empty($esRes['data'])) {
                                $regNeedle = strtolower(trim((string)$admRow['registration_id']));
                                foreach ($esRes['data'] as $es) {
                                    if (strtolower(trim((string)($es['identifier'] ?? ''))) === $regNeedle && !empty($es['id'])) {
                                        $matchedPortalId = intval($es['id']);
                                        break;
                                    }
                                }
                            }
                            if ($matchedPortalId > 0) {
                                $aRes = assignExamToStudent($matchedPortalId, $examPortalId, $allowedAttempts);
                                if (empty($aRes['success'])) {
                                    $syncWarn = ' Exam portal unlock failed: ' . ($aRes['error'] ?? 'unknown error') . '.';
                                    error_log('[ExamSchedule] assign failed for ' . $admRow['registration_id'] . ': ' . ($aRes['error'] ?? 'unknown'));
                                }
                            } else {
                                $syncWarn = ' Warning: student was not found on Exam Portal to unlock.';
                                error_log('[ExamSchedule] student missing on exam portal after sync: ' . $admRow['registration_id']);
                            }
                        }
                    } catch (Exception $e) {
                        $syncWarn = ' Exam portal sync warning: ' . $e->getMessage();
                        error_log('[ExamSchedule] exception: ' . $e->getMessage());
                    }
                }
                echo json_encode(['success' => true, 'message' => 'Schedule saved.' . $syncWarn, 'sync_warning' => $syncWarn !== '']);
                exit;

            case 'update_attempts':
                $admId = intval($_POST['admission_id'] ?? 0);
                $attempts = max(1, min(10, intval($_POST['allowed_attempts'] ?? 1)));
                if (!$admId) { echo json_encode(['success' => false, 'message' => 'Missing student.']); exit; }
                if (!empty(examScheduleDoneIdSet($pdo, (int)$atcId, [$admId]))) {
                    echo json_encode(['success' => false, 'message' => 'Exam is done. This schedule cannot be edited.']);
                    exit;
                }
                $ex = $pdo->prepare("SELECT es.id, es.exam_portal_id, a.registration_id
                                     FROM exam_schedules es
                                     INNER JOIN admissions a ON a.id = es.admission_id AND a.atc_id = es.atc_id
                                     WHERE es.admission_id = ? AND es.atc_id = ?");
                $ex->execute([$admId, $atcId]);
                if ($row = $ex->fetch(PDO::FETCH_ASSOC)) {
                    $pdo->prepare("UPDATE exam_schedules SET allowed_attempts = ? WHERE id = ?")->execute([$attempts, $row['id']]);
                    $attWarn = '';
                    $epId = intval($row['exam_portal_id'] ?? 0);
                    $regId = trim((string)($row['registration_id'] ?? ''));
                    if ($epId > 0 && $regId !== '' && function_exists('examIntegrationReady') && examIntegrationReady()) {
                        try {
                            $esRes = fetchExamStudents(true);
                            $matchedPortalId = 0;
                            if (!empty($esRes['success']) && !empty($esRes['data'])) {
                                $regNeedle = strtolower($regId);
                                foreach ($esRes['data'] as $es) {
                                    if (strtolower(trim((string)($es['identifier'] ?? ''))) === $regNeedle && !empty($es['id'])) {
                                        $matchedPortalId = intval($es['id']);
                                        break;
                                    }
                                }
                            } else {
                                $attWarn = ' Could not reach Exam Portal to sync attempts.';
                            }
                            if ($attWarn === '' && $matchedPortalId > 0 && function_exists('updateExamAttemptsOnPortal')) {
                                $uRes = updateExamAttemptsOnPortal($matchedPortalId, $epId, $attempts);
                                if (empty($uRes['success'])) {
                                    // If not assigned yet, instruct ATC to re-save schedule
                                    $attWarn = ' Exam Portal sync failed: ' . ($uRes['error'] ?? 'unknown error') . '.';
                                    error_log('[ExamSchedule] update_attempts failed for ' . $regId . ': ' . ($uRes['error'] ?? 'unknown'));
                                }
                            } elseif ($attWarn === '') {
                                $attWarn = ' Student not found on Exam Portal. Click Edit → Save Schedule to sync.';
                            }
                        } catch (Exception $e) {
                            $attWarn = ' Exam Portal sync error: ' . $e->getMessage();
                            error_log('[ExamSchedule] update_attempts exception: ' . $e->getMessage());
                        }
                    }
                    echo json_encode([
                        'success' => true,
                        'message' => "Attempts set to $attempts." . $attWarn,
                        'sync_warning' => $attWarn !== '',
                    ]);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Student not yet scheduled.']);
                }
                exit;

            case 'bulk_schedule':
                $ids = json_decode($_POST['student_ids'] ?? '[]', true);
                $date = trim($_POST['exam_date'] ?? '');
                $time = trim($_POST['exam_time'] ?? '10:00');
                $slot = examScheduleSlotFromTime($time);
                $hall = trim($_POST['exam_hall'] ?? '');
                $examName = trim($_POST['exam_name'] ?? '');
                $examPortalId = intval($_POST['exam_portal_id'] ?? 0) ?: null;
                $allowedAttempts = max(1, min(10, intval($_POST['allowed_attempts'] ?? 1)));
                if (empty($ids) || !$date) {
                    echo json_encode(['success' => false, 'message' => 'Select students and date.']);
                    exit;
                }
                if ($portalExamsConfigured && (!$examPortalId || $examName === '')) {
                    $msg = !empty($portalExams)
                        ? 'Please select an exam before saving.'
                        : 'Exam list could not be loaded from Exam Portal. Please refresh the page and try again.';
                    echo json_encode(['success' => false, 'message' => $msg]);
                    exit;
                }
                $doneIds = examScheduleDoneIdSet($pdo, (int)$atcId, $ids);
                $count = 0;
                $syncIds = []; // collect registration IDs for portal sync
                $atcCodeStmt = $pdo->prepare("SELECT atc_code FROM atc_centers WHERE id = ?");
                $atcCodeStmt->execute([$atcId]);
                $syncAtcCodeBulk = $atcCodeStmt->fetchColumn() ?: 'ATC' . $atcId;
                $portalSlotBulk = (stripos($slot, 'afternoon') !== false || stripos($slot, 'slot2') !== false) ? 'SLOT2'
                    : ((stripos($slot, 'evening') !== false || stripos($slot, 'slot3') !== false) ? 'SLOT3' : 'SLOT1');
                foreach ($ids as $admId) {
                    $admId = intval($admId);
                    if (!empty($doneIds[$admId])) {
                        continue;
                    }
                    $chk = $pdo->prepare("SELECT id, registration_id, first_name, middle_name, last_name, course, photo FROM admissions WHERE id = ? AND atc_id = ?");
                    $chk->execute([$admId, $atcId]);
                    $admRow = $chk->fetch(PDO::FETCH_ASSOC);
                    if (!$admRow)
                        continue;
                    $ex = $pdo->prepare("SELECT id FROM exam_schedules WHERE admission_id = ? AND atc_id = ?");
                    $ex->execute([$admId, $atcId]);
                    if ($row = $ex->fetch()) {
                        $pdo->prepare("UPDATE exam_schedules SET exam_date=?,exam_time=?,exam_slot=?,exam_hall=?,exam_name=?,exam_portal_id=?,allowed_attempts=?,exam_status=IF(exam_status='Absent','Scheduled',exam_status) WHERE id=?")
                            ->execute([$date, $time, $slot, $hall, $examName, $examPortalId, $allowedAttempts, $row['id']]);
                    } else {
                        $pdo->prepare("INSERT INTO exam_schedules(admission_id,atc_id,exam_date,exam_time,exam_slot,exam_hall,exam_name,exam_portal_id,allowed_attempts) VALUES(?,?,?,?,?,?,?,?,?)")
                            ->execute([$admId, $atcId, $date, $time, $slot, $hall, $examName, $examPortalId, $allowedAttempts]);
                    }
                    if (!empty($admRow['registration_id'])) {
                        $syncIds[$admRow['registration_id']] = true;
                        if ($examPortalId && function_exists('syncStudentToExamPortal') && defined('EXAM_API_TOKEN') && EXAM_API_TOKEN !== 'PASTE_YOUR_TOKEN_HERE') {
                            $syncName = studentDisplayNameFrom($admRow);
                            try {
                                syncStudentToExamPortal(
                                    $admRow['registration_id'],
                                    $syncName,
                                    $syncAtcCodeBulk,
                                    $portalSlotBulk,
                                    strtoupper($slot),
                                    function_exists('examPortalAbsolutePhotoUrl') ? examPortalAbsolutePhotoUrl($admRow['photo'] ?? null) : null,
                                    $admRow['course'] ?? null
                                );
                            } catch (Exception $e) { /* ignore */ }
                        }
                    }
                    $count++;
                }
                // Bulk sync to Exam Portal (fresh fetch bypasses 90s cache & reports skipped/failed unlocks)
                $bulkWarn = '';
                if ($examPortalId && !empty($syncIds)) {
                    try {
                        if (function_exists('fetchExamStudents') && defined('EXAM_API_TOKEN') && EXAM_API_TOKEN !== 'PASTE_YOUR_TOKEN_HERE') {
                            $esRes = fetchExamStudents(true);
                            $normSync = [];
                            foreach ($syncIds as $rid => $_) {
                                $normSync[strtolower(trim((string)$rid))] = (string)$rid;
                            }
                            $portalStudentIds = [];
                            $foundRegs = [];
                            if (!empty($esRes['success']) && !empty($esRes['data'])) {
                                foreach ($esRes['data'] as $es) {
                                    $k = strtolower(trim((string)($es['identifier'] ?? '')));
                                    if ($k !== '' && isset($normSync[$k]) && !empty($es['id'])) {
                                        $portalStudentIds[] = intval($es['id']);
                                        $foundRegs[$k] = true;
                                    }
                                }
                            } else {
                                $bulkWarn = ' Could not fetch Exam Portal student list (' . ($esRes['error'] ?? 'API error') . ').';
                                error_log('[ExamSchedule] bulk fetchExamStudents failed: ' . ($esRes['error'] ?? 'unknown'));
                            }
                            $missingRegs = array_values(array_diff_key($normSync, $foundRegs));
                            if ($bulkWarn === '' && !empty($missingRegs)) {
                                $bulkWarn .= ' ' . count($missingRegs) . ' student(s) missing on Exam Portal: ' . implode(', ', array_slice($missingRegs, 0, 5)) . '.';
                                error_log('[ExamSchedule] bulk missing on exam portal: ' . implode(', ', $missingRegs));
                            }
                            if (!empty($portalStudentIds)) {
                                $bRes = examApi_request('POST', '/assignments/bulk-assign', [
                                    'student_ids' => array_values(array_unique($portalStudentIds)),
                                    'exam_id' => $examPortalId,
                                    'max_attempts' => $allowedAttempts,
                                ], false, 15);
                                if (empty($bRes['success'])) {
                                    $bulkWarn .= ' Exam Portal unlock failed: ' . ($bRes['error'] ?? 'API error') . '.';
                                    error_log('[ExamSchedule] bulk-assign failed: ' . ($bRes['error'] ?? 'unknown'));
                                } elseif (!empty($bRes['data']['skipped'])) {
                                    $skipIds = array_map(static fn($x) => ($x['identifier'] ?? ('#' . ($x['student_id'] ?? '?'))) . ' (' . ($x['reason'] ?? 'skipped') . ')', (array)$bRes['data']['skipped']);
                                    $bulkWarn .= ' ' . count($skipIds) . ' not unlocked on Exam Portal: ' . implode(', ', array_slice($skipIds, 0, 5)) . '.';
                                    error_log('[ExamSchedule] bulk-assign skipped: ' . implode(', ', $skipIds));
                                }
                            }
                        }
                    } catch (Exception $e) {
                        $bulkWarn .= ' Exam Portal sync error: ' . $e->getMessage();
                        error_log('[ExamSchedule] bulk exception: ' . $e->getMessage());
                    }
                }
                $skipped = count($doneIds);
                $message = "Scheduled $count student(s).";
                if ($skipped > 0) {
                    $message .= " $skipped already finished and were left unchanged.";
                }
                if ($bulkWarn !== '') {
                    $message .= $bulkWarn;
                }
                echo json_encode(['success' => true, 'message' => $message, 'sync_warning' => $bulkWarn !== '']);
                exit;

            case 'bulk_slot':
                $ids = json_decode($_POST['student_ids'] ?? '[]', true);
                $slot = trim($_POST['exam_slot'] ?? '');
                if (empty($ids) || !$slot) {
                    echo json_encode(['success' => false, 'message' => 'Select students and slot.']);
                    exit;
                }
                $doneIds = examScheduleDoneIdSet($pdo, (int)$atcId, $ids);
                $count = 0;
                foreach ($ids as $admId) {
                    $admId = intval($admId);
                    if (!empty($doneIds[$admId])) {
                        continue;
                    }
                    $pdo->prepare("UPDATE exam_schedules SET exam_slot = ? WHERE admission_id = ? AND atc_id = ?")
                        ->execute([$slot, $admId, $atcId]);
                    $count += $pdo->prepare("SELECT ROW_COUNT()")->execute() ? 1 : 0;
                }
                echo json_encode(['success' => true, 'message' => "Updated slot for $count student(s)."]);
                exit;

            case 'bulk_timing':
                $ids = json_decode($_POST['student_ids'] ?? '[]', true);
                $time = trim($_POST['exam_time'] ?? '');
                if (empty($ids) || !$time) {
                    echo json_encode(['success' => false, 'message' => 'Select students and time.']);
                    exit;
                }
                $doneIds = examScheduleDoneIdSet($pdo, (int)$atcId, $ids);
                $derivedSlot = examScheduleSlotFromTime($time);
                $count = 0;
                foreach ($ids as $admId) {
                    $admId = intval($admId);
                    if (!empty($doneIds[$admId])) {
                        continue;
                    }
                    $pdo->prepare("UPDATE exam_schedules SET exam_time = ?, exam_slot = ? WHERE admission_id = ? AND atc_id = ?")
                        ->execute([$time, $derivedSlot, $admId, $atcId]);
                    $count++;
                }
                echo json_encode(['success' => true, 'message' => "Updated timing ($derivedSlot) for $count student(s)."]);
                exit;

            case 'remove_schedule':
                $admId = intval($_POST['admission_id'] ?? 0);
                if (!empty(examScheduleDoneIdSet($pdo, (int)$atcId, [$admId]))) {
                    echo json_encode(['success' => false, 'message' => 'Exam is done. This schedule cannot be edited.']);
                    exit;
                }
                $pdo->prepare("DELETE FROM exam_schedules WHERE admission_id = ? AND atc_id = ?")->execute([$admId, $atcId]);
                echo json_encode(['success' => true, 'message' => 'Schedule removed.']);
                exit;
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
}

// Students with a generated manual certificate get a filled schedule and Exam Done.
if (function_exists('syncManualCertificateExamSchedules')) {
    syncManualCertificateExamSchedules($pdo, (int)$atcId);
}

// ── Fetch all active students with their exam schedule status ─────────────────
$courseFilter = trim($_GET['course'] ?? 'all');
$allowedStatuses = ['all', 'scheduled', 'unscheduled', 'done', 'passed', 'failed', 'absent'];
$statusFilter = trim((string)($_GET['status'] ?? 'scheduled'));
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = 'scheduled';
}
$allowedSlots = ['all', 'Morning', 'Afternoon', 'Evening'];
$slotFilter = trim((string)($_GET['slot'] ?? 'all'));
if (!in_array($slotFilter, $allowedSlots, true)) {
    $slotFilter = 'all';
}

// ── Build set of student IDs whose share has been paid ──────────────────────
$paidStudentIds = getHoSharePaidAdmissionIds($pdo, (int)$atcId);

// Detect ho_share_paid column once, then cache via schema flag
if (!isSchemaFlagSet('schema_ho_share_paid_col') && !isSchemaFlagSet('schema_ho_share_paid_missing')) {
    try {
        $pdo->query('SELECT ho_share_paid FROM admissions LIMIT 1');
        markSchemaFlag('schema_ho_share_paid_col');
    } catch (Exception $e) {
        markSchemaFlag('schema_ho_share_paid_missing');
    }
}
$hasHoSharePaidCol = isSchemaFlagSet('schema_ho_share_paid_col');
$hoShareSelect = $hasHoSharePaidCol ? 'COALESCE(a.ho_share_paid, 0) AS ho_share_paid' : '0 AS ho_share_paid';

$sql = "SELECT a.id, a.roll_no, a.registration_id,
               a.first_name, a.middle_name, a.last_name,
               a.course, a.photo, a.mobile,
               {$hoShareSelect},
               es.exam_date, es.exam_time, es.exam_slot, es.exam_hall, es.exam_name, es.exam_portal_id, es.exam_status,
               COALESCE(es.allowed_attempts, 1) AS allowed_attempts
        FROM admissions a
        LEFT JOIN exam_schedules es ON es.admission_id = a.id AND es.atc_id = a.atc_id
        WHERE a.atc_id = ? AND a.status = 'Active'";
$params = [$atcId];

if ($courseFilter !== 'all') {
    $sql .= " AND a.course = ?";
    $params[] = $courseFilter;
}

$sql .= " ORDER BY a.roll_no ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$allStudents = $stmt->fetchAll(PDO::FETCH_ASSOC);

$activeStudentCount = count($allStudents);

// Only show students whose HO share is paid (same map: Razorpay + Admin cash + flag)
foreach ($allStudents as &$s) {
    $s['share_paid'] = isset($paidStudentIds[intval($s['id'])]);
}
unset($s);

$eligibleStudents = array_values(array_filter($allStudents, fn($s) => $s['share_paid']));
[$eligibleStudents, $examDoneIds] = examScheduleApplyResults($pdo, (int)$atcId, $eligibleStudents);

// Apply slot filter before KPIs/status counts when chosen
if ($slotFilter !== 'all') {
    $eligibleStudents = array_values(array_filter($eligibleStudents, fn($s) => strcasecmp((string)($s['exam_slot'] ?? ''), $slotFilter) === 0));
}

$isRowDone = static function (array $s) use ($examDoneIds): bool {
    $sid = intval($s['id'] ?? 0);
    return !empty($examDoneIds[$sid]) || examScheduleStatusIsDone((string)($s['exam_status'] ?? ''));
};

// KPIs — mutually clear counts on the filtered eligible pool
$kpiTotal = count($eligibleStudents);
$kpiDone = count(array_filter($eligibleStudents, $isRowDone));
$kpiScheduled = count(array_filter($eligibleStudents, fn($s) => !empty($s['exam_date']) && !$isRowDone($s) && ($s['exam_status'] ?? '') !== 'Absent'));
$kpiUnscheduled = count(array_filter($eligibleStudents, fn($s) => empty($s['exam_date'])));
$kpiPassed = count(array_filter($eligibleStudents, fn($s) => ($s['exam_status'] ?? '') === 'Passed'));
$kpiFailed = count(array_filter($eligibleStudents, fn($s) => ($s['exam_status'] ?? '') === 'Failed'));
$kpiAbsent = count(array_filter($eligibleStudents, fn($s) => ($s['exam_status'] ?? '') === 'Absent'));

// Build URLs preserving course, status, and slot filters
$esTabUrl = static function (string $st) use ($courseFilter, $slotFilter): string {
    return '?' . http_build_query([
        'course' => $courseFilter,
        'status' => $st,
        'slot' => $slotFilter,
    ]);
};

// Apply status filter in PHP (since LEFT JOIN makes null = unscheduled)
$allStudents = $eligibleStudents;
if ($statusFilter === 'scheduled') {
    $allStudents = array_values(array_filter($allStudents, fn($s) => !empty($s['exam_date']) && !$isRowDone($s) && ($s['exam_status'] ?? '') !== 'Absent'));
} elseif ($statusFilter === 'unscheduled') {
    $allStudents = array_values(array_filter($allStudents, fn($s) => empty($s['exam_date'])));
} elseif ($statusFilter === 'done') {
    $allStudents = array_values(array_filter($allStudents, $isRowDone));
} elseif ($statusFilter === 'passed') {
    $allStudents = array_values(array_filter($allStudents, fn($s) => ($s['exam_status'] ?? '') === 'Passed'));
} elseif ($statusFilter === 'failed') {
    $allStudents = array_values(array_filter($allStudents, fn($s) => ($s['exam_status'] ?? '') === 'Failed'));
} elseif ($statusFilter === 'absent') {
    $allStudents = array_values(array_filter($allStudents, fn($s) => ($s['exam_status'] ?? '') === 'Absent'));
}

// Courses for filter
$courses = [];
try {
    $cStmt = $pdo->prepare("SELECT DISTINCT course FROM admissions WHERE atc_id = ? AND status = 'Active' ORDER BY course");
    $cStmt->execute([$atcId]);
    $courses = $cStmt->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {
}

// KPI variables set above from share-paid eligible students.

/**
 * Fetch live Exam Portal unlock status once per page load for scheduled rows.
 * Returns ['available' => bool, 'has_unlocked_flag' => bool, 'students' => [regLower => [examId => bool]]].
 */
function examSchedulePortalUnlockMap(bool $enabled): array
{
    $empty = ['available' => false, 'has_unlocked_flag' => false, 'students' => []];
    if (!$enabled || !function_exists('examIntegrationReady') || !examIntegrationReady() || !function_exists('fetchExamStudents')) {
        return $empty;
    }
    try {
        $res = fetchExamStudents(false);
        if (empty($res['success']) || !is_array($res['data'] ?? null)) {
            return $empty;
        }
        $students = [];
        $hasUnlockedFlag = false;
        foreach ($res['data'] as $st) {
            if (!is_array($st)) {
                continue;
            }
            $ident = strtolower(trim((string)($st['identifier'] ?? '')));
            if ($ident === '') {
                continue;
            }
            $map = [];
            $assignments = is_array($st['assignments'] ?? null) ? $st['assignments'] : [];
            foreach ($assignments as $a) {
                if (!is_array($a)) {
                    continue;
                }
                $eid = intval($a['exam_id'] ?? 0);
                if ($eid <= 0) {
                    continue;
                }
                if (array_key_exists('unlocked', $a)) {
                    $hasUnlockedFlag = true;
                    $map[$eid] = (bool)$a['unlocked'];
                } else {
                    $map[$eid] = null; // Older backend without unlocked flag
                }
            }
            $students[$ident] = $map;
        }
        return ['available' => true, 'has_unlocked_flag' => $hasUnlockedFlag, 'students' => $students];
    } catch (Throwable $e) {
        return $empty;
    }
}

$needUnlockBadges = ($statusFilter === 'all' || $statusFilter === 'scheduled') && !empty($allStudents);
$portalUnlockMap = examSchedulePortalUnlockMap($needUnlockBadges);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Schedules — ATC Login | Gyanam India</title>
    <?php include __DIR__ . '/../includes/head_fonts.php'; ?>
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <?php if (file_exists(__DIR__ . '/../assets/css/notifications.css')): ?>
        <link rel="stylesheet" href="../assets/css/notifications.css">
    <?php endif; ?>

    <style>
        :root {
            --es-brand: #4f46e5;
            --es-brand-dk: #3730a3;
            --es-brand-lt: #eef2ff;
            --es-green: #059669;
            --es-green-lt: #ecfdf5;
            --es-amber: #d97706;
            --es-amber-lt: #fffbeb;
            --es-red: #dc2626;
            --es-red-lt: #fef2f2;
            --es-violet: #7c3aed;
            --es-violet-lt: #f5f3ff;
            --es-radius: 14px;
            --es-shadow-sm: 0 1px 3px rgba(0,0,0,.06), 0 1px 2px rgba(0,0,0,.04);
            --es-shadow-md: 0 4px 16px rgba(0,0,0,.06), 0 2px 4px rgba(0,0,0,.04);
            --es-shadow-lg: 0 12px 40px rgba(0,0,0,.1);
        }

        .page-content { font-family: 'Sora', -apple-system, BlinkMacSystemFont, sans-serif; }

        /* KPI */
        .es-kpi {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(185px, 1fr));
            gap: 1rem;
            margin-bottom: 1.75rem
        }

        .es-kpi-card {
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: var(--es-radius);
            padding: 1.25rem 1.4rem;
            display: flex;
            align-items: center;
            gap: .9rem;
            position: relative;
            overflow: hidden;
            transition: all .25s cubic-bezier(.4,0,.2,1);
            box-shadow: var(--es-shadow-sm)
        }

        .es-kpi-card::before {
            content: '';
            position: absolute;
            left: 0;
            top: 0;
            bottom: 0;
            width: 4px;
            border-radius: 0 4px 4px 0
        }

        .es-kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: var(--es-shadow-md)
        }

        .es-kpi-card.brand::before { background: linear-gradient(180deg, var(--es-brand), #818cf8) }
        .es-kpi-card.green::before { background: linear-gradient(180deg, var(--es-green), #34d399) }
        .es-kpi-card.amber::before { background: linear-gradient(180deg, var(--es-amber), #fbbf24) }
        .es-kpi-card.red::before { background: linear-gradient(180deg, var(--es-red), #f87171) }
        .es-kpi-card.violet::before { background: linear-gradient(180deg, var(--es-violet), #a78bfa) }

        .es-kpi-icon {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0
        }

        .es-kpi-icon svg { width: 20px; height: 20px; stroke: currentColor; fill: none; stroke-width: 2 }

        .es-kpi-card.brand .es-kpi-icon { background: var(--es-brand-lt); color: var(--es-brand) }
        .es-kpi-card.green .es-kpi-icon { background: var(--es-green-lt); color: var(--es-green) }
        .es-kpi-card.amber .es-kpi-icon { background: var(--es-amber-lt); color: var(--es-amber) }
        .es-kpi-card.red .es-kpi-icon { background: var(--es-red-lt); color: var(--es-red) }
        .es-kpi-card.violet .es-kpi-icon { background: var(--es-violet-lt); color: var(--es-violet) }

        .es-kpi-val {
            font-size: 1.65rem;
            font-weight: 800;
            color: #111827;
            line-height: 1;
            letter-spacing: -.02em
        }

        .es-kpi-lbl {
            font-size: .68rem;
            font-weight: 600;
            color: #6b7280;
            text-transform: uppercase;
            letter-spacing: .06em;
            margin-top: .2rem
        }

        /* Toolbar */
        .es-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            flex-wrap: wrap;
            margin-bottom: 1.25rem
        }

        .es-toolbar-left, .es-toolbar-right {
            display: flex;
            align-items: center;
            gap: .6rem;
            flex-wrap: wrap
        }

        .es-filter-select {
            padding: .55rem 1rem .55rem .85rem;
            border: 1.5px solid #e5e7eb;
            border-radius: 10px;
            font-size: .82rem;
            font-weight: 600;
            font-family: 'Sora', inherit;
            outline: none;
            background: #fff;
            color: #374151;
            cursor: pointer;
            transition: all .2s
        }

        .es-filter-select:focus {
            border-color: var(--es-brand);
            box-shadow: 0 0 0 3px rgba(79,70,229,.1)
        }

        .es-search-input {
            padding: .55rem 1rem;
            border: 1.5px solid #e5e7eb;
            border-radius: 10px;
            font-size: .82rem;
            font-family: 'Sora', inherit;
            outline: none;
            width: 240px;
            transition: all .2s;
            color: #374151
        }

        .es-search-input::placeholder { color: #9ca3af }

        .es-search-input:focus {
            border-color: var(--es-brand);
            box-shadow: 0 0 0 3px rgba(79,70,229,.1)
        }

        /* Status tabs */
        .es-tabs {
            display: flex;
            gap: .35rem;
            margin-bottom: 1.25rem;
            flex-wrap: wrap;
            padding: 4px;
            background: #f3f4f6;
            border-radius: 12px;
            width: fit-content;
            max-width: 100%
        }

        .es-tab {
            display: inline-flex;
            align-items: center;
            gap: .35rem;
            padding: .48rem .88rem;
            font-size: .79rem;
            font-weight: 600;
            color: #6b7280;
            border: none;
            border-radius: 9px;
            background: transparent;
            cursor: pointer;
            font-family: 'Sora', inherit;
            transition: all .2s;
            text-decoration: none
        }

        .es-tab-icon {
            width: 14px;
            height: 14px;
            stroke: currentColor;
            fill: none;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
            flex-shrink: 0
        }

        .es-inline-icon {
            width: 16px;
            height: 16px;
            stroke: currentColor;
            fill: none;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
            flex-shrink: 0
        }

        .es-exam-tag {
            display: inline-flex;
            align-items: center;
            gap: .35rem;
            padding: .2rem .6rem;
            border-radius: 6px;
            font-size: .72rem;
            font-weight: 700;
            background: #eef2ff;
            color: #4338ca;
            border: 1px solid #c7d2fe
        }

        .es-exam-tag svg {
            width: 12px;
            height: 12px;
            stroke: currentColor;
            fill: none;
            stroke-width: 2;
            flex-shrink: 0
        }

        .es-notice {
            display: flex;
            align-items: flex-start;
            gap: .6rem;
            background: var(--es-amber-lt);
            border: 1px solid #fde68a;
            border-radius: 8px;
            padding: .65rem 1rem;
            font-size: .8rem;
            color: #92400e;
            font-weight: 600;
            margin-bottom: 1.25rem
        }

        .es-notice .es-inline-icon {
            margin-top: .1rem;
            color: #d97706
        }

        .es-tab:hover {
            background: #fff;
            color: #374151;
            box-shadow: var(--es-shadow-sm)
        }

        .es-tab.active {
            background: #fff;
            color: var(--es-brand);
            box-shadow: var(--es-shadow-sm);
            font-weight: 700
        }

        .es-tab .tab-count {
            font-size: .65rem;
            font-weight: 800;
            background: #e5e7eb;
            padding: .1rem .45rem;
            border-radius: 999px;
            margin-left: .35rem;
            color: #6b7280
        }

        .es-tab.active .tab-count {
            background: var(--es-brand-lt);
            color: var(--es-brand)
        }

        /* Table */
        .es-card {
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: var(--es-radius);
            overflow: hidden;
            box-shadow: var(--es-shadow-sm)
        }

        .es-table {
            width: 100%;
            border-collapse: collapse;
            font-size: .84rem
        }

        .es-table thead th {
            padding: .8rem 1rem;
            text-align: left;
            font-size: .67rem;
            font-weight: 700;
            color: #6b7280;
            text-transform: uppercase;
            letter-spacing: .06em;
            border-bottom: 1px solid #e5e7eb;
            background: #f9fafb;
            white-space: nowrap
        }

        .es-table tbody tr {
            border-bottom: 1px solid #f3f4f6;
            transition: all .15s
        }

        .es-table tbody tr:last-child { border-bottom: none }

        .es-table tbody tr:hover {
            background: #f8fafc
        }

        .es-table tbody tr.selected { background: var(--es-brand-lt) }

        .es-table tbody td {
            padding: .75rem 1rem;
            vertical-align: middle
        }

        /* Student name cell */
        .es-stu-cell {
            display: flex;
            align-items: center;
            gap: .65rem
        }

        .es-stu-photo {
            width: 34px;
            height: 34px;
            border-radius: 10px;
            object-fit: cover;
            border: 1.5px solid #e5e7eb;
            flex-shrink: 0
        }

        .es-stu-initials {
            width: 34px;
            height: 34px;
            border-radius: 10px;
            background: linear-gradient(135deg, var(--es-brand), var(--es-violet));
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: .75rem;
            flex-shrink: 0
        }

        .es-stu-name {
            font-weight: 600;
            font-size: .82rem;
            color: #111827
        }

        .es-stu-roll {
            font-size: .7rem;
            color: #9ca3af;
            margin-top: .1rem
        }

        /* Badges */
        .es-badge {
            display: inline-flex;
            align-items: center;
            gap: .3rem;
            padding: .25rem .65rem;
            border-radius: 999px;
            font-size: .67rem;
            font-weight: 700;
            white-space: nowrap;
            letter-spacing: .01em
        }

        .es-badge-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: currentColor
        }

        .es-badge-scheduled { background: var(--es-brand-lt); color: var(--es-brand); border: 1px solid #c7d2fe }
        .es-badge-passed { background: var(--es-green-lt); color: #065f46; border: 1px solid #a7f3d0 }
        .es-badge-failed { background: var(--es-red-lt); color: #991b1b; border: 1px solid #fecaca }
        .es-badge-absent { background: var(--es-amber-lt); color: #92400e; border: 1px solid #fde68a }
        .es-badge-unscheduled { background: #f3f4f6; color: #6b7280; border: 1px solid #e5e7eb }
        .es-exam-done {
            display: inline-flex;
            align-items: center;
            padding: .38rem .75rem;
            border-radius: 999px;
            background: #ecfdf5;
            color: #047857;
            border: 1px solid #a7f3d0;
            font-size: .68rem;
            font-weight: 800;
            letter-spacing: .04em;
            white-space: nowrap;
        }

        /* Action buttons */
        .es-btn {
            display: inline-flex;
            align-items: center;
            gap: .35rem;
            padding: .4rem .8rem;
            border: 1.5px solid #e5e7eb;
            border-radius: 9px;
            font-size: .73rem;
            font-weight: 600;
            cursor: pointer;
            background: #fff;
            color: #4b5563;
            transition: all .2s cubic-bezier(.4,0,.2,1);
            font-family: 'Sora', inherit;
            white-space: nowrap
        }

        .es-btn:hover {
            border-color: var(--es-brand);
            color: var(--es-brand);
            box-shadow: 0 2px 6px rgba(79,70,229,.1)
        }

        .es-btn svg { width: 13px; height: 13px }

        .es-btn[style*="dcfce7"]:hover {
            background: #25D366 !important;
            border-color: #25D366 !important;
            color: #fff !important;
            box-shadow: 0 4px 12px rgba(37,211,102,.35);
            transform: translateY(-1px)
        }

        .es-btn-primary {
            background: linear-gradient(135deg, var(--es-brand), var(--es-brand-dk));
            color: #fff;
            border-color: transparent;
            box-shadow: 0 2px 8px rgba(79,70,229,.25)
        }

        .es-btn-primary:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 20px rgba(79,70,229,.3);
            color: #fff
        }

        .es-btn-danger {
            border-color: #fecaca;
            color: var(--es-red);
            background: var(--es-red-lt)
        }

        .es-btn-danger:hover {
            background: #fee2e2;
            box-shadow: 0 2px 6px rgba(220,38,38,.1)
        }

        /* Bulk action bar */
        .es-bulk-bar {
            display: none;
            align-items: center;
            gap: .75rem;
            padding: .75rem 1.25rem;
            background: linear-gradient(135deg, var(--es-brand-lt), #e0e7ff);
            border: 1px solid #c7d2fe;
            border-radius: 12px;
            margin-bottom: 1rem;
            flex-wrap: wrap;
            animation: slideDown .25s cubic-bezier(.4,0,.2,1)
        }

        .es-bulk-bar.visible { display: flex }

        @keyframes slideDown {
            from { opacity: 0; transform: translateY(-8px) }
            to { opacity: 1; transform: translateY(0) }
        }

        .es-bulk-count {
            font-size: .82rem;
            font-weight: 800;
            color: var(--es-brand)
        }

        .es-bulk-sep {
            width: 1px;
            height: 24px;
            background: #c7d2fe
        }

        .es-bulk-group {
            display: flex;
            align-items: center;
            gap: .4rem
        }

        .es-bulk-group label {
            font-size: .72rem;
            font-weight: 700;
            color: var(--es-brand-dk);
            text-transform: uppercase;
            letter-spacing: .03em;
            white-space: nowrap
        }

        .es-bulk-input {
            padding: .4rem .65rem;
            border: 1.5px solid #c7d2fe;
            border-radius: 8px;
            font-size: .8rem;
            font-family: 'Sora', inherit;
            background: #fff
        }

        .es-bulk-input:focus {
            border-color: var(--es-brand);
            outline: none;
            box-shadow: 0 0 0 3px rgba(79,70,229,.1)
        }

        .es-bulk-btn {
            padding: .45rem .9rem;
            border: none;
            border-radius: 8px;
            font-size: .78rem;
            font-weight: 700;
            cursor: pointer;
            font-family: 'Sora', inherit;
            transition: all .2s
        }

        .es-bulk-btn-primary {
            background: linear-gradient(135deg, var(--es-brand), var(--es-brand-dk));
            color: #fff;
            box-shadow: 0 2px 6px rgba(79,70,229,.2)
        }

        .es-bulk-btn-primary:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(79,70,229,.3)
        }

        .es-bulk-btn-slot {
            background: linear-gradient(135deg, var(--es-violet), #6d28d9);
            color: #fff
        }

        .es-bulk-btn-time {
            background: linear-gradient(135deg, var(--es-green), #059669);
            color: #fff
        }

        /* Empty */
        .es-empty {
            text-align: center;
            padding: 3.5rem 1.5rem;
            color: #9ca3af
        }

        .es-empty svg {
            width: 48px;
            height: 48px;
            stroke: #d1d5db;
            display: block;
            margin: 0 auto .85rem
        }

        .es-empty p {
            font-size: .88rem;
            font-weight: 500
        }

        .es-empty-hint {
            margin: .65rem auto 0;
            font-size: .82rem;
            color: #94a3b8;
            line-height: 1.55;
            max-width: 420px
        }

        .es-empty-hint a {
            color: var(--es-brand);
            font-weight: 700;
            text-decoration: none
        }

        .es-empty-hint a:hover { text-decoration: underline }

        /* Modal */
        .es-overlay {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, .45);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 9999;
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px)
        }

        .es-overlay.open { display: flex }

        .es-modal {
            background: #fff;
            border-radius: 20px;
            width: 100%;
            max-width: 540px;
            max-width: 680px;
            margin: 1rem;
            box-shadow: var(--es-shadow-lg), 0 0 0 1px rgba(0,0,0,.03);
            animation: esSlideUp .3s cubic-bezier(.4,0,.2,1);
            overflow: hidden
        }

        @keyframes esSlideUp {
            from { opacity: 0; transform: translateY(20px) scale(.98) }
            to { opacity: 1; transform: translateY(0) scale(1) }
        }

        .es-modal-head {
            padding: 1.35rem 1.5rem;
            background: linear-gradient(135deg, #f8faff, var(--es-brand-lt));
            border-bottom: 1px solid #e0e7ff;
            display: flex;
            align-items: center;
            gap: .75rem
        }

        .es-modal-head-icon {
            width: 44px;
            height: 44px;
            background: linear-gradient(135deg, var(--es-brand), var(--es-brand-dk));
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            box-shadow: 0 4px 12px rgba(79,70,229,.3)
        }

        .es-modal-head-icon svg { width: 20px; height: 20px; stroke: #fff; fill: none }

        .es-modal-title {
            font-size: 1.05rem;
            font-weight: 800;
            color: #1e1b4b;
            letter-spacing: -.01em
        }

        .es-modal-sub {
            font-size: .78rem;
            color: var(--es-brand);
            margin-top: .1rem;
            font-weight: 500
        }

        .es-modal-close {
            margin-left: auto;
            background: none;
            border: none;
            color: #94a3b8;
            cursor: pointer;
            padding: 6px;
            border-radius: 8px;
            display: flex;
            transition: all .2s
        }

        .es-modal-close:hover {
            color: #1e293b;
            background: rgba(0,0,0,.05)
        }

        .es-modal-close svg { width: 18px; height: 18px }

        .es-modal-body { padding: 1.5rem }

        .es-form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
            margin-bottom: 1rem
        }

        .es-form-row.full { grid-template-columns: 1fr }

        .es-form-label {
            display: block;
            font-size: .72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .05em;
            color: #6b7280;
            margin-bottom: .4rem
        }

        .es-form-input,
        .es-form-select {
            width: 100%;
            padding: .6rem .9rem;
            border: 1.5px solid #e5e7eb;
            border-radius: 10px;
            font-size: .85rem;
            font-family: 'Sora', inherit;
            outline: none;
            box-sizing: border-box;
            color: #374151;
            transition: all .2s
        }

        .es-form-input:focus,
        .es-form-select:focus {
            border-color: var(--es-brand);
            box-shadow: 0 0 0 3px rgba(79,70,229,.08)
        }

        .es-modal-footer {
            padding: 1rem 1.5rem;
            background: #f9fafb;
            border-top: 1px solid #e5e7eb;
            display: flex;
            justify-content: flex-end;
            gap: .65rem
        }

        /* Checkbox */
        .es-cb {
            width: 16px;
            height: 16px;
            accent-color: var(--es-brand);
            cursor: pointer;
            border-radius: 4px
        }

        /* Toast */
        #esToastWrap {
            position: fixed;
            bottom: 1.5rem;
            right: 1.5rem;
            z-index: 99999;
            display: flex;
            flex-direction: column;
            gap: .5rem
        }

        @media(max-width:768px) {
            .es-toolbar { flex-direction: column; align-items: stretch }
            .es-toolbar-left, .es-toolbar-right { flex-direction: column }
            .es-search-input { width: 100% }
            .es-kpi { grid-template-columns: repeat(2, 1fr) }
            .es-bulk-bar { flex-direction: column; align-items: stretch }
            .es-tabs { width: 100% }
            .es-form-row { grid-template-columns: 1fr }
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
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="2">
                            <line x1="3" y1="12" x2="21" y2="12" />
                            <line x1="3" y1="6" x2="21" y2="6" />
                            <line x1="3" y1="18" x2="21" y2="18" />
                        </svg>
                    </button>
                    <div class="header-greeting">
                        <h2>Exam Schedules</h2>
                        <p>Assign exam dates, slots & timings for your students</p>
                    </div>
                </div>
                <div class="header-right">
                    <?php if (file_exists(__DIR__ . '/../includes/notification_bell.php'))
                        include __DIR__ . '/../includes/notification_bell.php'; ?>
                    <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
                </div>
            </header>

            <div class="page-content">

                <!-- KPI -->
                <div class="es-kpi">
                    <div class="es-kpi-card brand">
                        <div class="es-kpi-icon"><svg viewBox="0 0 24 24">
                                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
                                <circle cx="9" cy="7" r="4" />
                                <path d="M23 21v-2a4 4 0 0 0-3-3.87" />
                                <path d="M16 3.13a4 4 0 0 1 0 7.75" />
                            </svg></div>
                        <div>
                            <div class="es-kpi-val"><?= $kpiTotal ?></div>
                            <div class="es-kpi-lbl">Total Students</div>
                        </div>
                    </div>
                    <div class="es-kpi-card amber">
                        <div class="es-kpi-icon"><svg viewBox="0 0 24 24">
                                <rect x="3" y="4" width="18" height="18" rx="2" />
                                <line x1="16" y1="2" x2="16" y2="6" />
                                <line x1="8" y1="2" x2="8" y2="6" />
                                <line x1="3" y1="10" x2="21" y2="10" />
                            </svg></div>
                        <div>
                            <div class="es-kpi-val"><?= $kpiScheduled ?></div>
                            <div class="es-kpi-lbl">Scheduled</div>
                        </div>
                    </div>
                    <div class="es-kpi-card violet">
                        <div class="es-kpi-icon"><svg viewBox="0 0 24 24">
                                <circle cx="12" cy="12" r="10" />
                                <path d="M12 8v4l3 3" />
                            </svg></div>
                        <div>
                            <div class="es-kpi-val"><?= $kpiUnscheduled ?></div>
                            <div class="es-kpi-lbl">Unscheduled</div>
                        </div>
                    </div>
                    <div class="es-kpi-card green">
                        <div class="es-kpi-icon"><svg viewBox="0 0 24 24">
                                <polyline points="20 6 9 17 4 12" />
                            </svg></div>
                        <div>
                            <div class="es-kpi-val"><?= $kpiPassed ?></div>
                            <div class="es-kpi-lbl">Passed</div>
                        </div>
                    </div>
                    <div class="es-kpi-card red">
                        <div class="es-kpi-icon"><svg viewBox="0 0 24 24">
                                <line x1="18" y1="6" x2="6" y2="18" />
                                <line x1="6" y1="6" x2="18" y2="18" />
                            </svg></div>
                        <div>
                            <div class="es-kpi-val"><?= $kpiFailed ?></div>
                            <div class="es-kpi-lbl">Failed</div>
                        </div>
                    </div>
                </div>

                <!-- Status Tabs -->
                <div class="es-tabs">
                    <a href="<?= htmlspecialchars($esTabUrl('all')) ?>"
                        class="es-tab <?= $statusFilter === 'all' ? 'active' : '' ?>">All<span
                            class="tab-count"><?= $kpiTotal ?></span></a>
                    <a href="<?= htmlspecialchars($esTabUrl('scheduled')) ?>"
                        class="es-tab <?= $statusFilter === 'scheduled' ? 'active' : '' ?>"
                        title="Scheduled and awaiting exam">
                        <svg class="es-tab-icon" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                        Scheduled<span class="tab-count"><?= $kpiScheduled ?></span></a>
                    <a href="<?= htmlspecialchars($esTabUrl('unscheduled')) ?>"
                        class="es-tab <?= $statusFilter === 'unscheduled' ? 'active' : '' ?>">
                        <svg class="es-tab-icon" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/></svg>
                        Unscheduled<span class="tab-count"><?= $kpiUnscheduled ?></span></a>
                    <a href="<?= htmlspecialchars($esTabUrl('done')) ?>"
                        class="es-tab <?= $statusFilter === 'done' ? 'active' : '' ?>"
                        title="All students whose exam is completed">
                        <svg class="es-tab-icon" viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                        Exam Done<span class="tab-count"><?= $kpiDone ?></span></a>
                    <a href="<?= htmlspecialchars($esTabUrl('passed')) ?>"
                        class="es-tab <?= $statusFilter === 'passed' ? 'active' : '' ?>">
                        <svg class="es-tab-icon" viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>
                        Passed<span class="tab-count"><?= $kpiPassed ?></span></a>
                    <a href="<?= htmlspecialchars($esTabUrl('failed')) ?>"
                        class="es-tab <?= $statusFilter === 'failed' ? 'active' : '' ?>">
                        <svg class="es-tab-icon" viewBox="0 0 24 24"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        Failed<span class="tab-count"><?= $kpiFailed ?></span></a>
                    <a href="<?= htmlspecialchars($esTabUrl('absent')) ?>"
                        class="es-tab <?= $statusFilter === 'absent' ? 'active' : '' ?>">
                        <svg class="es-tab-icon" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        Absent<span class="tab-count"><?= $kpiAbsent ?></span></a>
                </div>

                <!-- Toolbar -->
                <div class="es-toolbar">
                    <div class="es-toolbar-left">
                        <select class="es-filter-select" id="esCourseFilter"
                            onchange="location='?course='+encodeURIComponent(this.value)+'&status=<?= urlencode($statusFilter) ?>&slot=<?= urlencode($slotFilter) ?>'">
                            <option value="all" <?= $courseFilter === 'all' ? 'selected' : '' ?>>All Courses</option>
                            <?php foreach ($courses as $c): ?>
                                <option value="<?= htmlspecialchars($c) ?>" <?= $courseFilter === $c ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <select class="es-filter-select" id="esSlotFilter" style="min-width:130px"
                            onchange="location='?course=<?= urlencode($courseFilter) ?>&status=<?= urlencode($statusFilter) ?>&slot='+encodeURIComponent(this.value)">
                            <option value="all" <?= $slotFilter === 'all' ? 'selected' : '' ?>>All Slots</option>
                            <option value="Morning" <?= $slotFilter === 'Morning' ? 'selected' : '' ?>>Morning</option>
                            <option value="Afternoon" <?= $slotFilter === 'Afternoon' ? 'selected' : '' ?>>Afternoon</option>
                            <option value="Evening" <?= $slotFilter === 'Evening' ? 'selected' : '' ?>>Evening</option>
                        </select>
                        <input type="text" class="es-search-input" id="esSearch" placeholder="Search by name, roll no…"
                            autocomplete="off">
                        <button class="es-btn" id="selectAllCourseBtn" onclick="selectAllVisible()" title="Select all visible students">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:14px;height:14px"><polyline points="20 6 9 17 4 12"/></svg>
                            Select All
                        </button>
                    </div>
                    <div class="es-toolbar-right">
                        <button class="es-btn es-btn-primary" onclick="openBulkModal()">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="4" width="18" height="18" rx="2" />
                                <line x1="16" y1="2" x2="16" y2="6" />
                                <line x1="8" y1="2" x2="8" y2="6" />
                                <line x1="3" y1="10" x2="21" y2="10" />
                            </svg>
                            Bulk Schedule
                        </button>
                    </div>
                </div>

                <!-- Bulk Action Bar -->
                <div class="es-bulk-bar" id="esBulkBar">
                    <span class="es-bulk-count" id="esBulkCount">0 selected</span>
                    <span class="es-bulk-sep"></span>

                    <div class="es-bulk-group">
                        <label>Slot:</label>
                        <select class="es-bulk-input" id="bulkSlotSelect" style="width:130px">
                            <option value="Morning">Morning</option>
                            <option value="Afternoon">Afternoon</option>
                            <option value="Evening">Evening</option>
                        </select>
                        <button class="es-bulk-btn es-bulk-btn-slot" onclick="bulkAssignSlot()">Assign Slot</button>
                    </div>
                    <span class="es-bulk-sep"></span>

                    <div class="es-bulk-group">
                        <label>Time:</label>
                        <?= renderTime12Picker('bulkBar', '10:00', 'es-bulk-input', 'width:auto;min-width:200px') ?>
                        <button class="es-bulk-btn es-bulk-btn-time" onclick="bulkAssignTiming()">Set Time</button>
                    </div>
                </div>

                <!-- Table -->
                <div class="es-card">
                    <div style="overflow-x:auto" id="esScroll">
                        <table class="es-table" id="esTable">
                            <thead>
                                <tr>
                                    <th style="width:36px"><input type="checkbox" class="es-cb" id="selectAll"
                                            onclick="toggleSelectAll(this)"></th>
                                    <th>#</th>
                                    <th>Student</th>
                                    <th>Reg ID</th>
                                    <th>Course</th>
                                    <th>Exam</th>
                                    <th>Exam Date</th>
                                    <th>Time</th>
                                    <th>Slot</th>
                                    <th>Attempts</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($allStudents)): ?>
                                    <tr>
                                        <td colspan="12">
                                            <div class="es-empty">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                                    stroke-width="1.5">
                                                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
                                                    <circle cx="9" cy="7" r="4" />
                                                </svg>
                                                <p>No students
                                                    found<?= $courseFilter !== 'all' ? ' for this course' : '' ?>.</p>
                                                <?php if ($activeStudentCount > 0 && $sharePaidEligibleCount === 0): ?>
                                                    <p class="es-empty-hint">
                                                        You have <?= $activeStudentCount ?> active student<?= $activeStudentCount === 1 ? '' : 's' ?>,
                                                        but none have HO share marked as paid yet.
                                                        Complete share payment in <a href="pay_share.php">Pay Share</a>
                                                        to schedule exams.
                                                    </p>
                                                <?php elseif ($statusFilter === 'scheduled' && $kpiUnscheduled > 0): ?>
                                                    <p class="es-empty-hint">
                                                        No scheduled students yet.
                                                        <a href="<?= htmlspecialchars($esTabUrl('unscheduled')) ?>" class="es-btn es-btn-primary" style="margin-left:.45rem;vertical-align:middle">
                                                            View <?= $kpiUnscheduled ?> unscheduled student<?= $kpiUnscheduled === 1 ? '' : 's' ?>
                                                        </a>
                                                    </p>
                                                <?php elseif ($statusFilter === 'scheduled' && $kpiUnscheduled === 0 && $kpiDone > 0): ?>
                                                    <p class="es-empty-hint">
                                                        All <?= $kpiDone ?> eligible student<?= $kpiDone === 1 ? '' : 's' ?> have completed their exam.
                                                        <a href="<?= htmlspecialchars($esTabUrl('done')) ?>" class="es-btn" style="margin-left:.45rem;vertical-align:middle">View Exam Done</a>
                                                    </p>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($allStudents as $i => $stu):
                                        $fullName = studentDisplayNameFrom($stu);
                                        $hasPhoto = !empty($stu['photo']);
                                        $initial = strtoupper(substr($stu['first_name'], 0, 1));
                                        $isScheduled = !empty($stu['exam_date']);
                                        $status = $stu['exam_status'] ?? '';
                                        $examDone = !empty($examDoneIds[(int)$stu['id']]);

                                        if (!$status && !$isScheduled)
                                            $statusClass = 'unscheduled';
                                        elseif ($status === 'Passed')
                                            $statusClass = 'passed';
                                        elseif ($status === 'Failed')
                                            $statusClass = 'failed';
                                        elseif ($status === 'Absent')
                                            $statusClass = 'absent';
                                        else
                                            $statusClass = 'scheduled';

                                        $statusText = $isScheduled ? ($status ?: 'Scheduled') : 'Unscheduled';
                                        ?>
                                        <tr data-id="<?= $stu['id'] ?>"
                                            data-course="<?= htmlspecialchars(strtolower($stu['course'] ?? '')) ?>"
                                            data-course-raw="<?= htmlspecialchars($stu['course'] ?? '') ?>"
                                            data-exam-id="<?= intval($stu['exam_portal_id'] ?? 0) ?>"
                                            data-exam-date="<?= htmlspecialchars($stu['exam_date'] ?? '') ?>"
                                            data-exam-time="<?= htmlspecialchars($stu['exam_time'] ?? '') ?>"
                                            data-exam-hall="<?= htmlspecialchars($stu['exam_hall'] ?? '') ?>"
                                            data-attempts="<?= intval($stu['allowed_attempts'] ?? 1) ?>"
                                            data-search="<?= htmlspecialchars(strtolower($fullName . ' ' . $stu['roll_no'] . ' ' . $stu['registration_id'])) ?>">
                                            <td><?php if (!$examDone): ?><input type="checkbox" class="es-cb stu-cb" value="<?= $stu['id'] ?>"
                                                    onchange="updateBulkBar()"><?php endif; ?></td>
                                            <td style="color:var(--text-secondary);font-size:.78rem"><?= $i + 1 ?></td>
                                            <td>
                                                <div class="es-stu-cell">
                                                    <?php if ($hasPhoto): ?>
                                                        <img src="../<?= htmlspecialchars($stu['photo']) ?>" class="es-stu-photo">
                                                    <?php else: ?>
                                                        <div class="es-stu-initials"><?= $initial ?></div>
                                                    <?php endif; ?>
                                                    <div>
                                                        <div class="es-stu-name"><?= htmlspecialchars($fullName) ?></div>
                                                        <div class="es-stu-roll"><?= htmlspecialchars($stu['roll_no'] ?? '—') ?>
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td><code
                                                    style="font-size:.75rem;background:#f1f5f9;padding:.15rem .4rem;border-radius:4px"><?= htmlspecialchars($stu['registration_id'] ?? '—') ?></code>
                                            </td>
                                            <td style="font-size:.8rem;max-width:150px">
                                                <?= htmlspecialchars($stu['course'] ?? '—') ?>
                                            </td>
                                            <td style="font-size:.78rem;max-width:160px">
                                                <?php if (!empty($stu['exam_name'])): ?>
                                                    <span class="es-exam-tag">
                                                        <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                                                        <?= htmlspecialchars($stu['exam_name']) ?>
                                                    </span>
                                                    <?php
                                                    if ($isScheduled && !$examDone && !empty($portalUnlockMap['available'])) {
                                                        $regKey = strtolower(trim((string)($stu['registration_id'] ?? '')));
                                                        $epKey = intval($stu['exam_portal_id'] ?? 0);
                                                        $syncBadge = null;
                                                        if ($regKey !== '' && $epKey > 0) {
                                                            if (!array_key_exists($regKey, $portalUnlockMap['students'])) {
                                                                $syncBadge = ['label' => 'Not synced', 'bg' => '#fef3c7', 'color' => '#92400e', 'border' => '#fde68a', 'title' => 'Student not found on Exam Portal. Click Edit → Save Schedule to sync.'];
                                                            } else {
                                                                $stExams = $portalUnlockMap['students'][$regKey];
                                                                if (array_key_exists($epKey, $stExams) && $stExams[$epKey] === true) {
                                                                    $syncBadge = ['label' => 'Synced', 'bg' => '#ecfdf5', 'color' => '#065f46', 'border' => '#a7f3d0', 'title' => 'Unlocked on Exam Portal'];
                                                                } elseif (array_key_exists($epKey, $stExams) && $stExams[$epKey] === false) {
                                                                    $syncBadge = ['label' => 'Not unlocked', 'bg' => '#fef3c7', 'color' => '#92400e', 'border' => '#fde68a', 'title' => 'Locked on Exam Portal. Click Edit → Save Schedule to unlock.'];
                                                                } elseif ($portalUnlockMap['has_unlocked_flag'] || empty($stExams)) {
                                                                    $syncBadge = ['label' => 'Not unlocked', 'bg' => '#fef3c7', 'color' => '#92400e', 'border' => '#fde68a', 'title' => 'Exam not unlocked on Exam Portal. Click Edit → Save Schedule.'];
                                                                }
                                                            }
                                                        }
                                                        if ($syncBadge !== null): ?>
                                                            <div style="margin-top:.3rem">
                                                                <span title="<?= htmlspecialchars($syncBadge['title']) ?>"
                                                                    style="display:inline-flex;align-items:center;gap:.25rem;padding:.12rem .48rem;border-radius:999px;font-size:.66rem;font-weight:700;background:<?= $syncBadge['bg'] ?>;color:<?= $syncBadge['color'] ?>;border:1px solid <?= $syncBadge['border'] ?>">
                                                                    <span style="width:5px;height:5px;border-radius:50%;background:<?= $syncBadge['color'] ?>"></span><?= htmlspecialchars($syncBadge['label']) ?>
                                                                </span>
                                                            </div>
                                                        <?php endif;
                                                    }
                                                    ?>
                                                <?php else: ?>
                                                    <span style="color:#94a3b8">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="font-size:.82rem;font-weight:600">
                                                <?= $isScheduled ? date('d M Y', strtotime($stu['exam_date'])) : '<span style="color:#94a3b8">—</span>' ?>
                                            </td>
                                            <td style="font-size:.82rem">
                                                <?= $isScheduled ? date('h:i A', strtotime($stu['exam_time'])) : '<span style="color:#94a3b8">—</span>' ?>
                                            </td>
                                            <td><?php
                                            $slotVal = !empty($stu['exam_time'])
                                                ? examScheduleSlotFromTime((string)$stu['exam_time'])
                                                : (!empty($stu['exam_slot']) ? $stu['exam_slot'] : 'Morning');
                                            if ($isScheduled):
                                                $slotColors = ['Morning' => '#0ea5e9', 'Afternoon' => '#f59e0b', 'Evening' => '#7c3aed'];
                                                $slotBg = ['Morning' => '#f0f9ff', 'Afternoon' => '#fffbeb', 'Evening' => '#f5f3ff'];
                                                $slotBorder = ['Morning' => '#bae6fd', 'Afternoon' => '#fde68a', 'Evening' => '#c4b5fd'];
                                                $sc = $slotColors[$slotVal] ?? '#4361ee';
                                                $sb = $slotBg[$slotVal] ?? '#eef1fd';
                                                $sbr = $slotBorder[$slotVal] ?? '#c7d2fe';
                                                ?><span
                                                        style="display:inline-flex;align-items:center;gap:.25rem;padding:.25rem .7rem;border-radius:999px;font-size:.72rem;font-weight:800;background:<?= $sb ?>;color:<?= $sc ?>;border:1px solid <?= $sbr ?>"><?= htmlspecialchars($slotVal) ?></span><?php else: ?><span
                                                        style="color:#94a3b8">—</span><?php endif; ?></td>
                                            <td style="text-align:center">
                                                <?php if ($isScheduled && !$examDone): ?>
                                                <div style="display:inline-flex;align-items:center;gap:.3rem">
                                                    <input type="number" min="1" max="10" value="<?= intval($stu['allowed_attempts']) ?>" style="width:52px;padding:.25rem .4rem;border:1.5px solid #e2e8f0;border-radius:8px;font-size:.8rem;font-weight:700;text-align:center;font-family:inherit;outline:none;transition:border-color .2s" onfocus="this.style.borderColor='#4f46e5'" onblur="this.style.borderColor='#e2e8f0'" onchange="updateAttempts(<?= $stu['id'] ?>, this.value, this)" title="Allowed Attempts">
                                                    <span style="font-size:.68rem;color:#94a3b8">att.</span>
                                                </div>
                                                <?php elseif ($isScheduled): ?>
                                                    <span style="font-weight:700"><?= intval($stu['allowed_attempts']) ?></span>
                                                <?php else: ?><span style="color:#94a3b8">—</span><?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="es-badge es-badge-<?= $statusClass ?>">
                                                    <span class="es-badge-dot"></span><?= $statusText ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php if ($examDone): ?>
                                                    <span class="es-exam-done">EXAM DONE</span>
                                                <?php else: ?>
                                                <div style="display:flex;gap:.3rem">
                                                    <button class="es-btn"
                                                        onclick="openScheduleModal(<?= $stu['id'] ?>, '<?= htmlspecialchars(addslashes($fullName)) ?>', '<?= htmlspecialchars(addslashes($stu['exam_date'] ?? '')) ?>', '<?= htmlspecialchars(addslashes($stu['exam_time'] ?? '10:00')) ?>', '<?= htmlspecialchars(addslashes($slotVal)) ?>', '<?= htmlspecialchars(addslashes($stu['exam_hall'] ?? '')) ?>', <?= intval($stu['exam_portal_id'] ?? 0) ?>, <?= intval($stu['allowed_attempts'] ?? 1) ?>)"
                                                        title="<?= $isScheduled ? 'Edit' : 'Schedule' ?>">
                                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                                            stroke-width="2">
                                                            <rect x="3" y="4" width="18" height="18" rx="2" />
                                                            <line x1="16" y1="2" x2="16" y2="6" />
                                                            <line x1="8" y1="2" x2="8" y2="6" />
                                                            <line x1="3" y1="10" x2="21" y2="10" />
                                                        </svg>
                                                        <?= $isScheduled ? 'Edit' : 'Schedule' ?>
                                                    </button>
                                                    <?php if ($isScheduled): ?>
                                                        <button class="es-btn es-btn-danger"
                                                            onclick="removeSchedule(<?= $stu['id'] ?>)" title="Remove">
                                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                                                stroke-width="2">
                                                                <line x1="18" y1="6" x2="6" y2="18" />
                                                                <line x1="6" y1="6" x2="18" y2="18" />
                                                            </svg>
                                                        </button>
                                                        <?php if (!empty($stu['mobile'])): ?>
                                                        <button class="es-btn" style="background:#dcfce7;border-color:#86efac;color:#16a34a"
                                                            onclick="sendExamNotify('<?= htmlspecialchars(addslashes($fullName)) ?>', '<?= htmlspecialchars($stu['mobile']) ?>', '<?= htmlspecialchars(addslashes($stu['exam_date'])) ?>', '<?= htmlspecialchars(addslashes($stu['exam_time'] ?? '10:00')) ?>', '<?= htmlspecialchars(addslashes($slotVal)) ?>', '<?= htmlspecialchars(addslashes($stu['exam_hall'] ?? '')) ?>', '<?= htmlspecialchars(addslashes($stu['exam_name'] ?? '')) ?>', '<?= htmlspecialchars(addslashes($stu['registration_id'] ?? '')) ?>')"
                                                            title="Send WhatsApp Exam Notification">
                                                            <svg viewBox="0 0 24 24" fill="currentColor" style="width:13px;height:13px">
                                                                <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/>
                                                            </svg>
                                                        </button>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                </div>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </main>
    </div>

    <!-- Schedule Single Modal -->
    <div class="es-overlay" id="scheduleOverlay">
        <div class="es-modal">
            <div class="es-modal-head">
                <div class="es-modal-head-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="4" width="18" height="18" rx="2" />
                        <line x1="16" y1="2" x2="16" y2="6" />
                        <line x1="8" y1="2" x2="8" y2="6" />
                        <line x1="3" y1="10" x2="21" y2="10" />
                    </svg>
                </div>
                <div>
                    <div class="es-modal-title">Schedule Exam</div>
                    <div class="es-modal-sub" id="schedModalSub">—</div>
                </div>
                <button class="es-modal-close" onclick="closeScheduleModal()">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <line x1="18" y1="6" x2="6" y2="18" />
                        <line x1="6" y1="6" x2="18" y2="18" />
                    </svg>
                </button>
            </div>
            <div class="es-modal-body">
                <input type="hidden" id="schedAdmId">
                <?php if (!empty($portalExams)): ?>
                <div class="es-form-row full">
                    <div>
                        <label class="es-form-label">Select Exam <span style="color:#ef4444">*</span></label>
                        <div style="display:flex;gap:.5rem;align-items:center;margin-bottom:.45rem;flex-wrap:wrap">
                            <input type="text" class="es-form-input" id="schedExamSearch" placeholder="Search exam or course (e.g. CCPP, Python)..." autocomplete="off" style="flex:1;min-width:180px;padding:.45rem .65rem;font-size:.82rem">
                            <label style="display:inline-flex;align-items:center;gap:.35rem;font-size:.76rem;font-weight:600;color:#475569;cursor:pointer;white-space:nowrap;user-select:none">
                                <input type="checkbox" id="schedExamOnlyCourse" checked style="accent-color:#4f46e5">
                                Matching course only
                            </label>
                            <span id="schedExamCount" style="font-size:.72rem;color:#64748b;white-space:nowrap"></span>
                        </div>
                        <select class="es-form-select" id="schedExam">
                            <option value="" data-id="0">— Select an exam —</option>
                            <?php foreach ($portalExams as $pe):
                                $isProctored = !empty($pe['proctored']);
                                $modeLabel = $isProctored ? 'Proctored' : 'Normal';
                                $peTitle = (string)($pe['title'] ?? $pe['exam_id'] ?? '');
                                $peSubject = (string)($pe['subject'] ?? '');
                                $peIsDemo = (!empty($pe['is_demo']) || stripos((string)($pe['exam_type'] ?? ''), 'demo') !== false || preg_match('/\bDEMO\b/i', $peTitle));
                            ?>
                                <option value="<?= htmlspecialchars($peTitle) ?>"
                                        data-id="<?= intval($pe['id'] ?? 0) ?>"
                                        data-proctored="<?= $isProctored ? '1' : '0' ?>"
                                        data-subject="<?= htmlspecialchars($peSubject) ?>"
                                        data-is-demo="<?= $peIsDemo ? '1' : '0' ?>">
                                    <?= htmlspecialchars(($peTitle ?: 'Untitled') . ' — ' . $peSubject . ' (' . ($pe['duration'] ?? '?') . ' min) · ' . $modeLabel) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div id="schedExamModeHint" style="margin-top:.45rem;font-size:.78rem;color:#64748b;display:none"></div>
                        <div style="margin-top:.35rem;font-size:.74rem;color:#64748b">Only MAIN exams are listed — the matching DEMO exam opens automatically on the student portal with unlimited attempts.</div>
                    </div>
                </div>
                <?php elseif ($portalExamsConfigured): ?>
                <div class="es-form-row full">
                    <div style="padding:.7rem .9rem;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:.8rem;font-weight:600">
                        Could not load exams from Exam Portal<?= $portalExamsError !== '' ? ' (' . htmlspecialchars($portalExamsError) . ')' : '' ?>. Please refresh the page before saving so the student's exam gets unlocked.
                    </div>
                </div>
                <?php endif; ?>
                <div class="es-form-row">
                    <div>
                        <label class="es-form-label">Exam Date <span style="color:#ef4444">*</span></label>
                        <input type="date" class="es-form-input" id="schedDate">
                    </div>
                    <div>
                        <label class="es-form-label">Exam Time</label>
                        <?= renderTime12Picker('sched', '10:00', 'es-form-input') ?>
                    </div>
                </div>
                <div class="es-form-row">
                    <div>
                        <label class="es-form-label">Slot</label>
                        <select class="es-form-select" id="schedSlot">
                            <option value="Morning">Morning</option>
                            <option value="Afternoon">Afternoon</option>
                            <option value="Evening">Evening</option>
                        </select>
                    </div>
                    <div>
                        <label class="es-form-label">Exam Hall</label>
                        <input type="text" class="es-form-input" id="schedHall" placeholder="e.g. Hall A">
                    </div>
                </div>
                <div class="es-form-row">
                    <div>
                        <label class="es-form-label">Allowed Attempts <span style="font-size:.72rem;color:#64748b;font-weight:500">(max tries student can take this exam)</span></label>
                        <input type="number" class="es-form-input" id="schedAttempts" min="1" max="10" value="1" style="width:100px">
                    </div>
                    <div style="display:flex;align-items:flex-end;padding-bottom:.15rem">
                        <p style="font-size:.78rem;color:#64748b;line-height:1.5">Set to <strong>1</strong> for standard single-attempt exams. Increase for re-attempt scenarios.</p>
                    </div>
                </div>
            </div>
            <div class="es-modal-footer">
                <button class="es-btn" onclick="closeScheduleModal()">Cancel</button>
                <button class="es-btn es-btn-primary" id="schedSaveBtn" onclick="saveSingleSchedule()">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                        style="width:13px;height:13px">
                        <polyline points="20 6 9 17 4 12" />
                    </svg>
                    Save Schedule
                </button>
            </div>
        </div>
    </div>

    <!-- Bulk Schedule Modal -->
    <div class="es-overlay" id="bulkOverlay">
        <div class="es-modal">
            <div class="es-modal-head">
                <div class="es-modal-head-icon" style="background:linear-gradient(135deg,var(--es-violet),#6d28d9)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
                        <circle cx="9" cy="7" r="4" />
                        <path d="M23 21v-2a4 4 0 0 0-3-3.87" />
                        <path d="M16 3.13a4 4 0 0 1 0 7.75" />
                    </svg>
                </div>
                <div>
                    <div class="es-modal-title">Bulk Schedule Exam</div>
                    <div class="es-modal-sub" id="bulkModalCount">Select students from the table first</div>
                </div>
                <button class="es-modal-close" onclick="closeBulkModal()">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <line x1="18" y1="6" x2="6" y2="18" />
                        <line x1="6" y1="6" x2="18" y2="18" />
                    </svg>
                </button>
            </div>
            <div class="es-modal-body">
                <div class="es-notice">
                    <svg class="es-inline-icon" viewBox="0 0 24 24"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
                    <span>This will set the same exam, date, time, slot, hall &amp; allowed attempts for all selected students.</span>
                </div>
                <?php if (!empty($portalExams)): ?>
                <div class="es-form-row full">
                    <div>
                        <label class="es-form-label">Select Exam <span style="color:#ef4444">*</span></label>
                        <div style="display:flex;gap:.5rem;align-items:center;margin-bottom:.45rem;flex-wrap:wrap">
                            <input type="text" class="es-form-input" id="bulkExamSearch" placeholder="Search exam or course (e.g. CCPP, Python)..." autocomplete="off" style="flex:1;min-width:180px;padding:.45rem .65rem;font-size:.82rem">
                            <label style="display:inline-flex;align-items:center;gap:.35rem;font-size:.76rem;font-weight:600;color:#475569;cursor:pointer;white-space:nowrap;user-select:none">
                                <input type="checkbox" id="bulkExamOnlyCourse" checked style="accent-color:#4f46e5">
                                Matching course only
                            </label>
                            <span id="bulkExamCount" style="font-size:.72rem;color:#64748b;white-space:nowrap"></span>
                        </div>
                        <select class="es-form-select" id="bulkExam">
                            <option value="" data-id="0">— Select an exam —</option>
                            <?php foreach ($portalExams as $pe):
                                $isProctored = !empty($pe['proctored']);
                                $modeLabel = $isProctored ? 'Proctored' : 'Normal';
                                $peTitle = (string)($pe['title'] ?? $pe['exam_id'] ?? '');
                                $peSubject = (string)($pe['subject'] ?? '');
                                $peIsDemo = (!empty($pe['is_demo']) || stripos((string)($pe['exam_type'] ?? ''), 'demo') !== false || preg_match('/\bDEMO\b/i', $peTitle));
                            ?>
                                <option value="<?= htmlspecialchars($peTitle) ?>"
                                        data-id="<?= intval($pe['id'] ?? 0) ?>"
                                        data-proctored="<?= $isProctored ? '1' : '0' ?>"
                                        data-subject="<?= htmlspecialchars($peSubject) ?>"
                                        data-is-demo="<?= $peIsDemo ? '1' : '0' ?>">
                                    <?= htmlspecialchars(($peTitle ?: 'Untitled') . ' — ' . $peSubject . ' (' . ($pe['duration'] ?? '?') . ' min) · ' . $modeLabel) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div id="bulkExamModeHint" style="margin-top:.45rem;font-size:.78rem;color:#64748b;display:none"></div>
                        <div style="margin-top:.35rem;font-size:.74rem;color:#64748b">Only MAIN exams are listed — the matching DEMO exam opens automatically on the student portal with unlimited attempts.</div>
                    </div>
                </div>
                <?php elseif ($portalExamsConfigured): ?>
                <div class="es-form-row full">
                    <div style="padding:.7rem .9rem;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:.8rem;font-weight:600">
                        Could not load exams from Exam Portal<?= $portalExamsError !== '' ? ' (' . htmlspecialchars($portalExamsError) . ')' : '' ?>. Please refresh the page before saving so students' exams get unlocked.
                    </div>
                </div>
                <?php endif; ?>
                <div class="es-form-row">
                    <div>
                        <label class="es-form-label">Exam Date <span style="color:#ef4444">*</span></label>
                        <input type="date" class="es-form-input" id="bulkDate">
                    </div>
                    <div>
                        <label class="es-form-label">Exam Time</label>
                        <?= renderTime12Picker('bulk', '10:00', 'es-form-input') ?>
                    </div>
                </div>
                <div class="es-form-row">
                    <div>
                        <label class="es-form-label">Slot</label>
                        <select class="es-form-select" id="bulkSlot">
                            <option value="Morning">Morning</option>
                            <option value="Afternoon">Afternoon</option>
                            <option value="Evening">Evening</option>
                        </select>
                    </div>
                    <div>
                        <label class="es-form-label">Exam Hall</label>
                        <input type="text" class="es-form-input" id="bulkHall" placeholder="e.g. Hall A">
                    </div>
                </div>
                <div class="es-form-row">
                    <div>
                        <label class="es-form-label">Allowed Attempts <span style="font-size:.72rem;color:#64748b;font-weight:500">(max tries student can take this exam)</span></label>
                        <input type="number" class="es-form-input" id="bulkAttempts" min="1" max="10" value="1" style="width:100px">
                    </div>
                    <div style="display:flex;align-items:flex-end;padding-bottom:.15rem">
                        <p style="font-size:.78rem;color:#64748b;line-height:1.5">Set to <strong>1</strong> for standard single-attempt exams. Increase for re-attempt scenarios.</p>
                    </div>
                </div>
            </div>
            <div class="es-modal-footer">
                <button class="es-btn" onclick="closeBulkModal()">Cancel</button>
                <button class="es-btn es-btn-primary" onclick="executeBulkSchedule()">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                        style="width:13px;height:13px">
                        <polyline points="20 6 9 17 4 12" />
                    </svg>
                    Schedule Selected
                </button>
            </div>
        </div>
    </div>

    <!-- Toast -->
    <div id="esToastWrap"></div>

    <script src="../assets/js/dashboard.js"></script>
    <script src="../assets/js/time12-picker.js?v=<?= @filemtime(__DIR__ . '/../assets/js/time12-picker.js') ?: time() ?>"></script>
    <script src="../assets/js/list-pager.js"></script>
    <script>
        const esPager = initListPager({
            rows: '#esTable tbody tr[data-id]',
            mount: '#esScroll',
            label: 'students',
            match: function (row) {
                const q = (document.getElementById('esSearch')?.value || '').toLowerCase();
                return (row.dataset.search || '').includes(q);
            },
            onApply: function () {
                const master = document.getElementById('selectAll');
                if (master) master.checked = false;
            }
        });
        // ── Search ──────────────────────────────────────────────────────────────────
        document.getElementById('esSearch')?.addEventListener('input', function () {
            esPager.refresh(true);
        });

        // ── Select All / Bulk Bar ───────────────────────────────────────────────────
        function toggleSelectAll(el) {
            const cbs = document.querySelectorAll('.stu-cb');
            cbs.forEach(cb => {
                if (cb.closest('tr').style.display !== 'none') cb.checked = el.checked;
            });
            updateBulkBar();
        }

        function getSelectedIds() {
            return [...document.querySelectorAll('.stu-cb:checked')].map(cb => cb.value);
        }

        function updateBulkBar() {
            const ids = getSelectedIds();
            const bar = document.getElementById('esBulkBar');
            const count = document.getElementById('esBulkCount');
            if (ids.length > 0) {
                bar.classList.add('visible');
                count.textContent = ids.length + ' selected';
            } else {
                bar.classList.remove('visible');
            }
        }

        // Select all visible students (useful after course filter)
        function selectAllVisible() {
            const cbs = document.querySelectorAll('.stu-cb');
            let anyUnchecked = false;
            cbs.forEach(cb => {
                if (cb.closest('tr').style.display !== 'none' && !cb.checked) anyUnchecked = true;
            });
            cbs.forEach(cb => {
                if (cb.closest('tr').style.display !== 'none') cb.checked = anyUnchecked;
            });
            document.getElementById('selectAll').checked = anyUnchecked;
            updateBulkBar();
        }

        // ── Auto Slot from Time (Morning < 12:00, Afternoon 12:00–16:59, Evening >= 17:00) ──
        function slotFromTime24(hhmm) {
            const parts = String(hhmm || '10:00').split(/[:.]/);
            let h = parseInt(parts[0], 10);
            if (isNaN(h) || h < 0 || h > 23) h = 10;
            if (h < 12) return 'Morning';
            if (h < 17) return 'Afternoon';
            return 'Evening';
        }

        function syncSlotFromTime(prefix, selectId) {
            const sel = document.getElementById(selectId);
            if (!sel || typeof Time12 === 'undefined') return;
            sel.value = slotFromTime24(Time12.get(prefix, '10:00'));
        }

        function bindTimeSlotSync(prefix, selectId) {
            ['Hour', 'Min', 'AmPm'].forEach(suffix => {
                const el = document.getElementById(prefix + suffix);
                if (el) {
                    el.addEventListener('change', () => syncSlotFromTime(prefix, selectId));
                }
            });
        }

        bindTimeSlotSync('sched', 'schedSlot');
        bindTimeSlotSync('bulk', 'bulkSlot');
        bindTimeSlotSync('bulkBar', 'bulkSlotSelect');

        // ── Searchable & Course-Filtered Exam Dropdowns ─────────────────────────────
        const PORTAL_EXAMS_CONFIGURED = <?= $portalExamsConfigured ? 'true' : 'false' ?>;
        const examPickerState = {};
        const EXAM_GENERIC_WORDS = new Set([
            'certificate', 'course', 'diploma', 'in', 'of', 'and', 'the', 'for', 'to', 'by',
            'programming', 'basic', 'beginner', 'advanced', 'foundation', 'professional',
            'data', 'entry', 'typing', 'speed', 'key', 'depressed', 'per', 'hour', 'wpm', 'kph',
            'main', 'demo', 'exam', 'test', 'online', 'with', 'without', 'material', 'level'
        ]);

        function normalizeExamText(str) {
            return String(str || '')
                .toLowerCase()
                .replace(/([a-z0-9])\+\+/g, '$1pp')
                .replace(/\+\+/g, 'pp')
                .replace(/([a-z0-9])#/g, '$1sharp')
                .replace(/[^a-z0-9]+/g, ' ')
                .trim();
        }

        function compactExamText(str) {
            return normalizeExamText(str).replace(/\s+/g, '');
        }

        function extractExamNumbers(str) {
            return Array.from(new Set(normalizeExamText(str).match(/\b\d+\b/g) || []));
        }

        function hasConflictingExamNumbers(course, opt) {
            const cNums = extractExamNumbers(course);
            const eNums = extractExamNumbers(opt.subject || opt.title);
            if (cNums.length === 0 || eNums.length === 0) return false;
            return cNums.some(n => !eNums.includes(n)) || eNums.some(n => !cNums.includes(n));
        }

        function extractCourseCodes(course) {
            const matches = String(course || '').match(/\(([^)]+)\)/g) || [];
            return matches
                .map(m => normalizeExamText(m.slice(1, -1)))
                .filter(c => c.length >= 2);
        }

        function extractCoreExamTokens(str, excludeCodes) {
            const stripped = String(str || '').replace(/\([^)]*\)/g, ' ');
            const excl = new Set((excludeCodes || []).map(x => compactExamText(x)));
            return Array.from(new Set(
                normalizeExamText(stripped)
                    .split(/\s+/)
                    .filter(t => t && !/^\d+$/.test(t) && !EXAM_GENERIC_WORDS.has(t) && !excl.has(t))
            ));
        }

        function examMatchesCourse(opt, course) {
            const c = normalizeExamText(course);
            const cCompact = compactExamText(course);
            if (!c || !cCompact) return false;
            const subj = normalizeExamText(opt.subject);
            const subjCompact = compactExamText(opt.subject);
            const title = normalizeExamText(opt.title);
            const titleCompact = compactExamText(opt.title);

            if (hasConflictingExamNumbers(course, opt)) return false;

            const codes = extractCourseCodes(course);
            const courseCore = extractCoreExamTokens(course, codes);
            const examCore = extractCoreExamTokens(opt.subject || opt.title, codes);
            const coreConflict = courseCore.length > 0 && examCore.length > 0 && !courseCore.some(t => examCore.includes(t));

            // Space-insensitive exact/substring match handles typos like EntryTyping ↔ Entry Typing
            if (!coreConflict && subjCompact && (subjCompact === cCompact || subjCompact.includes(cCompact) || cCompact.includes(subjCompact))) {
                return true;
            }
            if (!coreConflict && titleCompact && (titleCompact.includes(cCompact) || cCompact.includes(titleCompact))) {
                return true;
            }

            // Code fallback (e.g. "(CCCP)") only when core subject words do not conflict (prevents Python (CCCP) ↔ C (CCCP))
            if (!coreConflict) {
                for (const code of codes) {
                    const codeRe = new RegExp('(?:^|\\s)' + code.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '(?:\\s|$)');
                    if (subj && codeRe.test(subj)) return true;
                    if (title && codeRe.test(title)) return true;
                }
            }
            return false;
        }

        function examMatchesAnyCourse(opt, courses) {
            return (courses || []).some(c => examMatchesCourse(opt, c));
        }

        function pickDefaultExamId(options, courses) {
            const matched = options.filter(o => o.id > 0 && examMatchesAnyCourse(o, courses));
            if (matched.length === 0) return 0;
            // Prefer exact subject match (space-insensitive) + MAIN (non-DEMO) exam
            const compactCourses = (courses || []).map(compactExamText).filter(Boolean);
            const exactMain = matched.find(o => !o.isDemo && compactCourses.includes(compactExamText(o.subject)));
            if (exactMain) return exactMain.id;
            const anyMain = matched.find(o => !o.isDemo);
            if (anyMain) return anyMain.id;
            return matched[0].id;
        }

        function initExamPicker(prefix) {
            const sel = document.getElementById(prefix + 'Exam');
            if (!sel || examPickerState[prefix]) return;
            const searchEl = document.getElementById(prefix + 'ExamSearch');
            const onlyCourseEl = document.getElementById(prefix + 'ExamOnlyCourse');
            const countEl = document.getElementById(prefix + 'ExamCount');
            const allOptions = Array.from(sel.options).map(o => ({
                id: parseInt(o.dataset.id || '0', 10) || 0,
                value: o.value,
                text: o.textContent,
                proctored: o.dataset.proctored || '0',
                subject: o.dataset.subject || '',
                title: o.value || '',
                isDemo: o.dataset.isDemo === '1'
            }));
            const state = {
                sel,
                searchEl,
                onlyCourseEl,
                countEl,
                hintId: prefix + 'ExamModeHint',
                allOptions,
                realOptions: allOptions.filter(o => o.id > 0),
                courses: []
            };
            examPickerState[prefix] = state;

            if (searchEl) {
                searchEl.addEventListener('input', () => renderExamPickerOptions(prefix, null));
            }
            if (onlyCourseEl) {
                onlyCourseEl.addEventListener('change', () => renderExamPickerOptions(prefix, null));
            }
        }

        function renderExamPickerOptions(prefix, preferredExamId) {
            const st = examPickerState[prefix];
            if (!st) return;
            const { sel, searchEl, onlyCourseEl, countEl, realOptions, courses } = st;
            const prevOpt = sel.options[sel.selectedIndex];
            const currentId = preferredExamId !== null
                ? (parseInt(preferredExamId, 10) || 0)
                : (parseInt(prevOpt?.dataset?.id || '0', 10) || 0);
            const q = normalizeExamText(searchEl ? searchEl.value : '');
            const onlyCourse = Boolean(onlyCourseEl && onlyCourseEl.checked && courses.length > 0);

            let filtered = realOptions.filter(o => {
                if (onlyCourse && !examMatchesAnyCourse(o, courses) && o.id !== currentId) {
                    return false;
                }
                if (q) {
                    const hay = normalizeExamText(o.text + ' ' + o.subject + ' ' + o.title);
                    if (!hay.includes(q)) return false;
                }
                return true;
            });

            // Rebuild <select> cleanly so filtering works reliably on all browsers
            sel.innerHTML = '';
            const placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.dataset.id = '0';
            placeholder.textContent = filtered.length === 0
                ? '— No matching exams found —'
                : '— Select an exam —';
            sel.appendChild(placeholder);

            filtered.forEach(o => {
                const opt = document.createElement('option');
                opt.value = o.value;
                opt.textContent = o.text;
                opt.dataset.id = String(o.id);
                opt.dataset.proctored = o.proctored;
                opt.dataset.subject = o.subject;
                opt.dataset.isDemo = o.isDemo ? '1' : '0';
                sel.appendChild(opt);
            });

            let selectedIdx = 0;
            if (currentId > 0) {
                for (let i = 0; i < sel.options.length; i++) {
                    if (parseInt(sel.options[i].dataset.id || '0', 10) === currentId) {
                        selectedIdx = i;
                        break;
                    }
                }
            }
            sel.selectedIndex = selectedIdx;

            if (countEl) {
                countEl.textContent = `${filtered.length} of ${realOptions.length}`;
            }
            updateExamModeHint(sel, st.hintId);
        }

        function configureExamPicker(prefix, courses, savedExamId) {
            initExamPicker(prefix);
            const st = examPickerState[prefix];
            if (!st) return;
            const uniqueCourses = Array.from(new Set((courses || []).map(c => String(c || '').trim()).filter(Boolean)));
            st.courses = uniqueCourses;
            if (st.searchEl) st.searchEl.value = '';

            const hasMatches = uniqueCourses.length > 0 && st.realOptions.some(o => examMatchesAnyCourse(o, uniqueCourses));
            if (st.onlyCourseEl) {
                st.onlyCourseEl.checked = hasMatches;
                st.onlyCourseEl.disabled = uniqueCourses.length === 0;
            }

            let targetExamId = parseInt(savedExamId || '0', 10) || 0;
            const hasSavedOption = targetExamId > 0 && st.realOptions.some(o => o.id === targetExamId);
            if (!hasSavedOption) {
                targetExamId = hasMatches ? pickDefaultExamId(st.realOptions, uniqueCourses) : 0;
            }
            renderExamPickerOptions(prefix, targetExamId);
        }

        initExamPicker('sched');
        initExamPicker('bulk');

        // ── Single Schedule Modal ───────────────────────────────────────────────────
        function openScheduleModal(admId, name, date, time, slot, hall, examPortalId, attempts) {
            document.getElementById('schedAdmId').value = admId;
            document.getElementById('schedModalSub').textContent = name;
            document.getElementById('schedDate').value = date || '';
            Time12.set('sched', time || '10:00');
            document.getElementById('schedSlot').value = time ? slotFromTime24(Time12.get('sched', '10:00')) : (slot || 'Morning');
            const hallEl = document.getElementById('schedHall');
            if (hallEl) hallEl.value = hall || '';
            const attEl = document.getElementById('schedAttempts');
            if (attEl) attEl.value = attempts || 1;
            // Filter & auto-select student's saved exam (or course MAIN exam by default)
            const row = document.querySelector(`tr[data-id="${admId}"]`);
            const rowCourse = row ? (row.dataset.courseRaw || row.dataset.course || '') : '';
            configureExamPicker('sched', rowCourse ? [rowCourse] : [], examPortalId || 0);
            document.getElementById('scheduleOverlay').classList.add('open');
        }

        function updateExamModeHint(selectEl, hintId) {
            const hint = document.getElementById(hintId);
            if (!hint || !selectEl) return;
            const opt = selectEl.options[selectEl.selectedIndex];
            if (!opt || !opt.dataset.id || opt.dataset.id === '0') {
                hint.style.display = 'none';
                hint.textContent = '';
                return;
            }
            const proctored = opt.dataset.proctored === '1';
            hint.style.display = 'block';
            hint.style.color = proctored ? '#991b1b' : '#166534';
            hint.textContent = proctored
                ? 'Mode: Proctored — anti-cheat monitoring applies for this exam (set by Admin on Exam Configuration).'
                : 'Mode: Normal — standard exam without proctoring (set by Admin on Exam Configuration).';
        }

        document.getElementById('schedExam')?.addEventListener('change', function () {
            updateExamModeHint(this, 'schedExamModeHint');
        });
        document.getElementById('bulkExam')?.addEventListener('change', function () {
            updateExamModeHint(this, 'bulkExamModeHint');
        });

        function closeScheduleModal() {
            document.getElementById('scheduleOverlay').classList.remove('open');
        }

        document.getElementById('scheduleOverlay').addEventListener('click', function (e) {
            if (e.target === this) closeScheduleModal();
        });

        async function saveSingleSchedule() {
            const admId = document.getElementById('schedAdmId').value;
            const date = document.getElementById('schedDate').value;
            const time = Time12.get('sched', '10:00');
            const slot = document.getElementById('schedSlot').value;
            const hall = document.getElementById('schedHall')?.value || '';
            if (!date) { esToast('Please select an exam date.', 'error'); return; }

            // Get exam portal data from dropdown (required when Exam Portal is configured)
            const examSel = document.getElementById('schedExam');
            let examName = '';
            let examPortalId = 0;
            if (examSel) {
                const opt = examSel.options[examSel.selectedIndex];
                examName = (examSel.value || '').trim();
                examPortalId = parseInt(opt?.dataset?.id || '0', 10) || 0;
                if (!examPortalId || !examName) {
                    esToast('Please select an exam before saving.', 'error');
                    examSel.focus();
                    return;
                }
            } else if (PORTAL_EXAMS_CONFIGURED) {
                esToast('Exam list could not be loaded from Exam Portal. Please refresh the page and try again.', 'error');
                return;
            }

            const btn = document.getElementById('schedSaveBtn');
            btn.disabled = true; btn.textContent = 'Saving…';

            const fd = new FormData();
            fd.append('action', 'schedule_single');
            fd.append('admission_id', admId);
            fd.append('exam_date', date);
            fd.append('exam_time', time);
            fd.append('exam_slot', slot);
            fd.append('exam_hall', hall);
            fd.append('exam_name', examName);
            fd.append('exam_portal_id', examPortalId);
            fd.append('allowed_attempts', document.getElementById('schedAttempts')?.value || 1);

            try {
                const res = await fetch('', { method: 'POST', body: fd });
                const data = await res.json();
                if (data.success) {
                    esToast(data.message);
                    closeScheduleModal();
                    setTimeout(() => location.reload(), 1000);
                } else {
                    esToast(data.message, 'error');
                }
            } catch (e) { esToast('Network error.', 'error'); }
            finally {
                btn.disabled = false;
                btn.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:13px;height:13px"><polyline points="20 6 9 17 4 12"/></svg>Save Schedule';
            }
        }

        // ── Bulk Schedule Modal ─────────────────────────────────────────────────────
        function openBulkModal() {
            const ids = getSelectedIds();
            if (ids.length === 0) {
                esToast('Select students first using checkboxes.', 'error');
                return;
            }
            const rows = ids.map(id => document.querySelector(`tr[data-id="${id}"]`)).filter(Boolean);
            const courses = Array.from(new Set(rows.map(r => (r.dataset.courseRaw || r.dataset.course || '').trim()).filter(Boolean)));
            const examIds = Array.from(new Set(rows.map(r => parseInt(r.dataset.examId || '0', 10) || 0)));
            const sharedExamId = (examIds.length === 1 && examIds[0] > 0) ? examIds[0] : 0;

            const dates = Array.from(new Set(rows.map(r => (r.dataset.examDate || '').trim()).filter(Boolean)));
            const times = Array.from(new Set(rows.map(r => (r.dataset.examTime || '').trim()).filter(Boolean)));
            const halls = Array.from(new Set(rows.map(r => (r.dataset.examHall || '').trim()).filter(Boolean)));
            const atts = Array.from(new Set(rows.map(r => parseInt(r.dataset.attempts || '1', 10) || 1)));

            document.getElementById('bulkDate').value = dates.length === 1 ? dates[0] : '';
            const bulkTime = times.length === 1 ? times[0] : '10:00';
            Time12.set('bulk', bulkTime);
            document.getElementById('bulkSlot').value = slotFromTime24(Time12.get('bulk', '10:00'));
            document.getElementById('bulkHall').value = halls.length === 1 ? halls[0] : '';
            const bulkAttEl = document.getElementById('bulkAttempts');
            if (bulkAttEl) bulkAttEl.value = atts.length === 1 ? atts[0] : 1;

            document.getElementById('bulkModalCount').textContent = ids.length + ' student(s) selected' + (courses.length === 1 ? ' · ' + courses[0] : '');
            configureExamPicker('bulk', courses, sharedExamId);
            document.getElementById('bulkOverlay').classList.add('open');
        }

        function closeBulkModal() {
            document.getElementById('bulkOverlay').classList.remove('open');
        }

        document.getElementById('bulkOverlay').addEventListener('click', function (e) {
            if (e.target === this) closeBulkModal();
        });

        async function executeBulkSchedule() {
            const ids = getSelectedIds();
            const date = document.getElementById('bulkDate').value;
            const time = Time12.get('bulk', '10:00');
            const slot = document.getElementById('bulkSlot').value;
            const hall = document.getElementById('bulkHall').value;
            if (!date) { esToast('Please select a date.', 'error'); return; }

            // Get exam portal data from dropdown (required when Exam Portal is configured)
            const examSel = document.getElementById('bulkExam');
            let examName = '';
            let examPortalId = 0;
            if (examSel) {
                const opt = examSel.options[examSel.selectedIndex];
                examName = (examSel.value || '').trim();
                examPortalId = parseInt(opt?.dataset?.id || '0', 10) || 0;
                if (!examPortalId || !examName) {
                    esToast('Please select an exam before saving.', 'error');
                    examSel.focus();
                    return;
                }
            } else if (PORTAL_EXAMS_CONFIGURED) {
                esToast('Exam list could not be loaded from Exam Portal. Please refresh the page and try again.', 'error');
                return;
            }

            const fd = new FormData();
            fd.append('action', 'bulk_schedule');
            fd.append('student_ids', JSON.stringify(ids));
            fd.append('exam_date', date);
            fd.append('exam_time', time);
            fd.append('exam_slot', slot);
            fd.append('exam_hall', hall);
            fd.append('exam_name', examName);
            fd.append('exam_portal_id', examPortalId);
            fd.append('allowed_attempts', document.getElementById('bulkAttempts')?.value || 1);

            try {
                const res = await fetch('', { method: 'POST', body: fd });
                const data = await res.json();
                if (data.success) {
                    esToast(data.message);
                    closeBulkModal();
                    setTimeout(() => location.reload(), 1000);
                } else {
                    esToast(data.message, 'error');
                }
            } catch (e) { esToast('Network error.', 'error'); }
        }

        // ── Bulk Slot Assign ────────────────────────────────────────────────────────
        async function bulkAssignSlot() {
            const ids = getSelectedIds();
            const slot = document.getElementById('bulkSlotSelect').value;
            if (ids.length === 0) { esToast('Select students first.', 'error'); return; }

            const fd = new FormData();
            fd.append('action', 'bulk_slot');
            fd.append('student_ids', JSON.stringify(ids));
            fd.append('exam_slot', slot);

            try {
                const res = await fetch('', { method: 'POST', body: fd });
                const data = await res.json();
                esToast(data.success ? data.message : data.message, data.success ? 'success' : 'error');
                if (data.success) setTimeout(() => location.reload(), 1000);
            } catch (e) { esToast('Network error.', 'error'); }
        }

        // ── Bulk Timing Assign ──────────────────────────────────────────────────────
        async function bulkAssignTiming() {
            const ids = getSelectedIds();
            const time = Time12.get('bulkBar', '10:00');
            if (ids.length === 0) { esToast('Select students first.', 'error'); return; }
            if (!time) { esToast('Set a time first.', 'error'); return; }

            const fd = new FormData();
            fd.append('action', 'bulk_timing');
            fd.append('student_ids', JSON.stringify(ids));
            fd.append('exam_time', time);

            try {
                const res = await fetch('', { method: 'POST', body: fd });
                const data = await res.json();
                esToast(data.success ? data.message : data.message, data.success ? 'success' : 'error');
                if (data.success) setTimeout(() => location.reload(), 1000);
            } catch (e) { esToast('Network error.', 'error'); }
        }

        // ── Remove Schedule ─────────────────────────────────────────────────────────
        async function removeSchedule(admId) {
            if (!confirm('Remove exam schedule for this student?')) return;
            const fd = new FormData();
            fd.append('action', 'remove_schedule');
            fd.append('admission_id', admId);
            try {
                const res = await fetch('', { method: 'POST', body: fd });
                const data = await res.json();
                esToast(data.success ? 'Removed.' : data.message, data.success ? 'success' : 'error');
                if (data.success) setTimeout(() => location.reload(), 800);
            } catch (e) { esToast('Network error.', 'error'); }
        }

        // ── Toast ───────────────────────────────────────────────────────────────────
        function esToast(msg, type = 'success') {
            const t = document.createElement('div');
            const bg = type === 'success' ? 'linear-gradient(135deg,#059669,#047857)' : 'linear-gradient(135deg,#dc2626,#b91c1c)';
            const icon = type === 'success'
                ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="width:16px;height:16px;flex-shrink:0"><polyline points="20 6 9 17 4 12"/></svg>'
                : '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="width:16px;height:16px;flex-shrink:0"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>';
            t.style.cssText = `display:flex;align-items:center;gap:.55rem;background:${bg};color:#fff;padding:.85rem 1.35rem;border-radius:12px;font-size:.84rem;font-weight:600;box-shadow:0 8px 24px rgba(0,0,0,.18);animation:esSlideUp .3s cubic-bezier(.4,0,.2,1);max-width:400px;font-family:'Sora',sans-serif;letter-spacing:-.01em`;
            t.innerHTML = icon + '<span>' + msg + '</span>';
            document.getElementById('esToastWrap').appendChild(t);
            setTimeout(() => { t.style.opacity = '0'; t.style.transition = 'opacity .3s'; }, 3000);
            setTimeout(() => t.remove(), 3400);
        }

        // Escape key
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') { closeScheduleModal(); closeBulkModal(); }
        });

        // -- WhatsApp Exam Notification --
        function sendExamNotify(name, mobile, date, time, slot, hall, examName, regId) {
            const atcName = <?= json_encode($atcName) ?>;
            const dateStr = date ? new Date(date + 'T00:00:00').toLocaleDateString('en-IN', { day: '2-digit', month: 'long', year: 'numeric' }) : 'To be confirmed';
            const timeStr = time ? new Date('2000-01-01T' + time).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit', hour12: true }) : 'To be confirmed';

            let msg = 'Dear ' + name + ',\n\n';
            msg += '*EXAM SCHEDULE NOTIFICATION*\n';
            msg += '--------------------------------\n\n';
            msg += 'Your exam has been scheduled. Please find the details below:\n\n';
            if (examName) msg += '*Exam:* ' + examName + '\n';
            msg += '*Date:* ' + dateStr + '\n';
            msg += '*Time:* ' + timeStr + '\n';
            msg += '*Slot:* ' + slot + '\n';
            if (hall) msg += '*Hall:* ' + hall + '\n';
            msg += '*Centre:* ' + atcName + '\n\n';
            msg += '--------------------------------\n';
            msg += '*Exam Portal Login Details*\n';
            if (regId) msg += '   User ID: *' + regId + '*\n';
            msg += '   Password: *password*\n\n';
            msg += '*Important:*\n';
            msg += '- Please arrive 15 minutes before the scheduled time.\n';
            msg += '- Carry a valid ID proof.\n';
            msg += '- Contact us if you have any queries.\n\n';
            msg += 'Best of luck!\n';
            msg += '_Team ' + atcName + '_';

            const num = mobile.replace(/\D/g, '');
            const prefix = num.length === 10 ? '91' : '';
            window.open('https://wa.me/' + prefix + num + '?text=' + encodeURIComponent(msg), '_blank');
        }

        // ── Inline attempts editor ──────────────────────────────────────────────────
        let _attDebounce = null;
        function updateAttempts(admId, value, inputEl) {
            const attempts = Math.max(1, Math.min(10, parseInt(value) || 1));
            inputEl.value = attempts; // clamp displayed value
            clearTimeout(_attDebounce);
            _attDebounce = setTimeout(async () => {
                inputEl.style.borderColor = '#a5b4fc';
                const fd = new FormData();
                fd.append('action', 'update_attempts');
                fd.append('admission_id', admId);
                fd.append('allowed_attempts', attempts);
                try {
                    const res = await fetch('', { method: 'POST', body: fd });
                    const data = await res.json();
                    if (data.success) {
                        inputEl.style.borderColor = data.sync_warning ? '#f59e0b' : '#4ade80';
                        esToast(data.message || ('Attempts updated to ' + attempts + '.'), data.sync_warning ? 'error' : undefined);
                        setTimeout(() => inputEl.style.borderColor = '#e2e8f0', 1800);
                    } else {
                        inputEl.style.borderColor = '#f87171';
                        esToast(data.message, 'error');
                        setTimeout(() => inputEl.style.borderColor = '#e2e8f0', 1500);
                    }
                } catch (e) {
                    esToast('Network error.', 'error');
                    inputEl.style.borderColor = '#e2e8f0';
                }
            }, 600);
        }
        
    </script>
    <script src="../assets/js/table-sort.js"></script>
    <script>
        GyanamTableSort({
            table: '#esTable',
            cols: [
                { index: 2,  type: 'text',   dir: 'asc' },
                { index: 3,  type: 'text',   dir: 'asc' },
                { index: 4,  type: 'text',   dir: 'asc' },
                { index: 5,  type: 'text',   dir: 'asc' },
                { index: 6,  type: 'date',   dir: 'desc' },
                { index: 8,  type: 'text',   dir: 'asc' },
                { index: 9,  type: 'number', dir: 'desc' },
                { index: 10, type: 'text',   dir: 'asc' }
            ]
        });
    </script>
</body>

</html>