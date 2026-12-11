<?php
/**
 * ATC: Enter Abacus / Vedic Maths results from the physical centre exam.
 * There is no online exam for these courses in the portal — ATC records grade here.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['ATC CENTER']);

$pdo = getDBConnection();
$atcId = (int)($_SESSION['atc_id'] ?? 0);
$userId = (int)($_SESSION['user_id'] ?? 0);
$flashOk = '';
$flashErr = '';

ensureAdmissionAbacusMarksSchema($pdo);
$grades = abacusVedicCertificateGrades();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_abacus_marks'])) {
    $admissionId = (int)($_POST['admission_id'] ?? 0);
    $level = trim((string)($_POST['level'] ?? ''));
    $grade = trim((string)($_POST['grade'] ?? ''));
    $scoreRaw = trim((string)($_POST['score'] ?? ''));
    $examDate = trim((string)($_POST['exam_date'] ?? ''));
    $score = $scoreRaw !== '' ? $scoreRaw : null;

    if ($admissionId <= 0) {
        $flashErr = 'Invalid student.';
    } else {
        $chk = $pdo->prepare("
            SELECT a.id, a.course, c.course_type
            FROM admissions a
            LEFT JOIN courses c ON c.course_name = a.course
            WHERE a.id = ? AND a.atc_id = ? AND a.status = 'Active'
            LIMIT 1
        ");
        $chk->execute([$admissionId, $atcId]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $flashErr = 'Student not found for this ATC.';
        } elseif (!isAbacusOrVedicCourse($row['course_type'] ?? null, $row['course'] ?? null)) {
            $flashErr = 'These results apply only to Abacus / Vedic Maths students.';
        } elseif (!upsertAdmissionAbacusMarks(
            $pdo,
            $admissionId,
            $level,
            $grade,
            $score,
            $atcId,
            $userId,
            'ATC CENTER',
            $examDate !== '' ? $examDate : null
        )) {
            $flashErr = 'Could not save. Choose level (1st–8th) and a valid grade (A++–C). Score is optional (0–100).';
        } else {
            $flashOk = 'Abacus / Vedic result saved. Print from Certificates → Abacus / Vedic Certificate (or use the Certificate link).';
        }
    }
}

$students = [];
try {
    $st = $pdo->prepare("
        SELECT a.id, a.registration_id, a.roll_no, a.first_name, a.middle_name, a.last_name,
               a.course, a.gender, c.course_type
        FROM admissions a
        LEFT JOIN courses c ON c.course_name = a.course
        WHERE a.atc_id = ?
          AND a.status = 'Active'
          AND (
                LOWER(COALESCE(a.course, '')) LIKE '%abacus%'
             OR LOWER(COALESCE(a.course, '')) LIKE '%vedic%'
             OR LOWER(COALESCE(c.course_type, '')) LIKE '%abacus%'
             OR LOWER(COALESCE(c.course_type, '')) LIKE '%vedic%'
          )
        ORDER BY a.first_name ASC, a.last_name ASC
    ");
    $st->execute([$atcId]);
    $seen = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $s) {
        $id = (int)($s['id'] ?? 0);
        if ($id <= 0 || isset($seen[$id])) {
            continue;
        }
        if (isAbacusOrVedicCourse($s['course_type'] ?? null, $s['course'] ?? null)) {
            $seen[$id] = true;
            $students[] = $s;
        }
    }
} catch (Exception $e) {
    $students = [];
}

$marksMap = getAdmissionAbacusMarksMap($pdo, array_column($students, 'id'));
$rows = [];
foreach ($students as $s) {
    $regId = trim((string)($s['registration_id'] ?? ''));
    if ($regId === '') {
        $regId = trim((string)($s['roll_no'] ?? ''));
    }
    $saved = $marksMap[(int)$s['id']] ?? null;
    $levelGuess = guessAbacusVedicLevelFromCourse($s['course'] ?? '');
    if ($levelGuess !== '') {
        $levelGuess = normalizeAbacusCertificateLevel($levelGuess);
    }
    $rows[] = [
        'id' => (int)$s['id'],
        'name' => studentDisplayNameFrom($s),
        'reg_id' => $regId,
        'course' => (string)($s['course'] ?? ''),
        'stream' => abacusVedicStreamLabel($s['course_type'] ?? null, $s['course'] ?? null),
        'level' => $saved['level'] ?? $levelGuess,
        'grade' => $saved['grade'] ?? '',
        'score' => $saved['score'] ?? null,
        'exam_date' => $saved['exam_date'] ?? '',
        'complete' => $saved !== null,
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Abacus / Vedic Marks — ATC | Gyanam India</title>
    <?php include __DIR__ . '/../includes/head_fonts.php'; ?>
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    <style>
        .avm-note { background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;border-radius:12px;padding:.85rem 1rem;font-size:.84rem;font-weight:600;margin-bottom:1rem;line-height:1.45 }
        .avm-ok { background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;border-radius:10px;padding:.7rem 1rem;margin-bottom:1rem;font-weight:700 }
        .avm-err { background:#fef2f2;border:1px solid #fecaca;color:#991b1b;border-radius:10px;padding:.7rem 1rem;margin-bottom:1rem;font-weight:700 }
        .avm-kpi { display:grid;grid-template-columns:repeat(3,1fr);gap:.75rem;margin-bottom:1rem }
        .avm-kpi div { background:#fff;border:1px solid #e6eaf3;border-radius:14px;padding:.9rem 1rem }
        .avm-kpi strong { display:block;font-size:1.45rem;font-weight:800;color:#111827 }
        .avm-kpi span { font-size:.72rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#64748b }
        .avm-card { background:#fff;border:1px solid #e6eaf3;border-radius:14px;overflow:hidden }
        .avm-head { display:flex;align-items:center;justify-content:space-between;gap:.75rem;padding:.85rem 1rem;border-bottom:1px solid #eef1fd;flex-wrap:wrap }
        .avm-head h3 { margin:0;font-size:.95rem;font-weight:800 }
        .avm-search { height:36px;border:1.5px solid #e2e8f0;border-radius:8px;padding:0 .7rem;font-weight:600;min-width:220px }
        .avm-table { width:100%;border-collapse:collapse;font-size:.8rem }
        .avm-table th { text-align:left;font-size:.68rem;letter-spacing:.03em;text-transform:uppercase;color:#64748b;padding:.65rem .5rem;background:#f8fafc;white-space:nowrap }
        .avm-table td { padding:.55rem .5rem;border-top:1px solid #f1f5f9;vertical-align:middle }
        .avm-name { font-weight:800;color:#111827 }
        .avm-sub { font-size:.72rem;color:#64748b;font-weight:600 }
        .avm-table select, .avm-table input[type=number], .avm-table input[type=date] {
            height:32px;border:1.5px solid #e2e8f0;border-radius:8px;padding:0 .45rem;font-weight:700;background:#fff
        }
        .avm-table select { min-width:78px }
        .avm-table input[type=number] { width:72px;text-align:center }
        .avm-table input[type=date] { min-width:132px }
        .avm-btn { height:32px;padding:0 .75rem;border:none;border-radius:8px;background:#059669;color:#fff;font-weight:800;cursor:pointer }
        .avm-btn.ghost { background:#fff;color:#0f766e;border:1.5px solid #99f6e4;text-decoration:none;display:inline-flex;align-items:center }
        .badge { display:inline-block;padding:.15rem .45rem;border-radius:999px;font-size:.68rem;font-weight:800 }
        .badge-ok { background:#d1fae5;color:#065f46 }
        .badge-wait { background:#fef3c7;color:#92400e }
        .avm-key { font-size:.72rem;color:#64748b;font-weight:600;margin-top:.35rem }
        @media (max-width:900px) { .avm-kpi { grid-template-columns:1fr } }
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
                    <h2>Abacus / Vedic Marks</h2>
                    <p>Physical centre exam results — entered by ATC</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>
        <div class="page-content">
            <?php
            $savedCount = 0;
            foreach ($rows as $r) {
                if (!empty($r['complete'])) {
                    $savedCount++;
                }
            }
            $pendingCount = count($rows) - $savedCount;
            ?>
            <div class="avm-kpi">
                <div><strong><?= count($rows) ?></strong><span>Abacus / Vedic students</span></div>
                <div><strong><?= $savedCount ?></strong><span>Results saved</span></div>
                <div><strong><?= $pendingCount ?></strong><span>Results pending</span></div>
            </div>
            <div class="avm-note">
                Abacus and Vedic Maths exams are taken <strong>physically at your ATC</strong> — there is no online exam in this portal.
                Enter the <strong>level</strong> and <strong>grade</strong> here after the centre exam.
                Optional score (0–100) is for your record; grade is what prints on the certificate.
                Then open <a href="abacus_vedic_certificate.php" style="color:#047857;font-weight:800">Certificates → Abacus / Vedic Certificate</a> to print.
                <div class="avm-key">Grade key: A++ : 90+ · A+ : 80–89 · A : 66–79 · B : 55–65 · C : 40–54</div>
            </div>
            <?php if ($flashOk !== ''): ?><div class="avm-ok"><?= htmlspecialchars($flashOk) ?></div><?php endif; ?>
            <?php if ($flashErr !== ''): ?><div class="avm-err"><?= htmlspecialchars($flashErr) ?></div><?php endif; ?>

            <div class="avm-card">
                <div class="avm-head">
                    <h3>Centre exam results</h3>
                    <input type="search" class="avm-search" id="avmSearch" placeholder="Search name or reg ID" autocomplete="off">
                </div>
                <?php if (empty($rows)): ?>
                    <div style="padding:2rem 1rem;color:#64748b;font-weight:600">No Abacus or Vedic Maths students found for this centre.</div>
                <?php else: ?>
                <div style="overflow-x:auto" id="avmScroll">
                <table class="avm-table" id="avmTable">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Student</th>
                            <th>Level</th>
                            <th>Grade</th>
                            <th>Score</th>
                            <th>Exam date</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $i => $r): ?>
                        <tr data-search="<?= htmlspecialchars(mb_strtolower($r['name'] . ' ' . $r['reg_id'] . ' ' . $r['course'] . ' ' . $r['stream'])) ?>">
                            <td><?= $i + 1 ?></td>
                            <td>
                                <div class="avm-name"><?= htmlspecialchars($r['name']) ?></div>
                                <div class="avm-sub"><?= htmlspecialchars($r['reg_id'] ?: ('#' . $r['id'])) ?> · <?= htmlspecialchars($r['stream']) ?> · <?= htmlspecialchars($r['course']) ?></div>
                            </td>
                            <td>
                                <select form="avm-<?= (int)$r['id'] ?>" name="level" required>
                                    <option value="">—</option>
                                    <?php for ($lv = 1; $lv <= 8; $lv++):
                                        $ord = abacusCertificateLevelOrdinal($lv);
                                    ?>
                                        <option value="<?= htmlspecialchars($ord) ?>" <?= ($r['level'] === $ord) ? 'selected' : '' ?>><?= htmlspecialchars($ord) ?></option>
                                    <?php endfor; ?>
                                </select>
                            </td>
                            <td>
                                <select form="avm-<?= (int)$r['id'] ?>" name="grade" required>
                                    <option value="">—</option>
                                    <?php foreach ($grades as $g): ?>
                                        <option value="<?= htmlspecialchars($g) ?>" <?= ($r['grade'] === $g) ? 'selected' : '' ?>><?= htmlspecialchars($g) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <input form="avm-<?= (int)$r['id'] ?>" type="number" name="score" min="0" max="100"
                                       placeholder="opt." value="<?= $r['score'] !== null ? (int)$r['score'] : '' ?>">
                            </td>
                            <td>
                                <input form="avm-<?= (int)$r['id'] ?>" type="date" name="exam_date"
                                       value="<?= htmlspecialchars((string)($r['exam_date'] ?? '')) ?>">
                            </td>
                            <td>
                                <?php if ($r['complete']): ?>
                                    <span class="badge badge-ok">Saved</span>
                                <?php else: ?>
                                    <span class="badge badge-wait">Pending</span>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap">
                                <form id="avm-<?= (int)$r['id'] ?>" method="post" style="display:inline">
                                    <input type="hidden" name="save_abacus_marks" value="1">
                                    <input type="hidden" name="admission_id" value="<?= (int)$r['id'] ?>">
                                    <button type="submit" class="avm-btn">Save</button>
                                </form>
                                <?php if ($r['complete']): ?>
                                    <a class="avm-btn ghost" href="abacus_vedic_certificate.php?admission_id=<?= (int)$r['id'] ?>">Certificate</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </main>
</div>
<script src="../assets/js/dashboard.js"></script>
<script src="../assets/js/list-pager.js"></script>
<script>
const avmPager = initListPager({
    rows: '#avmTable tbody tr',
    mount: '#avmScroll',
    label: 'students',
    match: function (row) {
        const q = (document.getElementById('avmSearch')?.value || '').trim().toLowerCase();
        return !q || (row.dataset.search || '').indexOf(q) !== -1;
    }
});
document.getElementById('avmSearch')?.addEventListener('input', function () {
    avmPager.refresh(true);
});
</script>
</body>
</html>
