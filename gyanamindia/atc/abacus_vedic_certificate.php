<?php
/**
 * ATC — Abacus / Vedic Maths certificates
 * Lists every Abacus / Vedic Maths student at this centre.
 * ATC adds level + grade here (physical centre exam), then downloads the PDF.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['ATC CENTER']);

$pdo = getDBConnection();
$atcId = (int)($_SESSION['atc_id'] ?? 0);
$userId = (int)($_SESSION['user_id'] ?? 0);
if ($atcId <= 0) {
    die('Session error: ATC ID not found.');
}

$atcStmt = $pdo->prepare("
    SELECT id, name, atc_code, city, district, taluka, state, center_type
    FROM atc_centers WHERE id = ? LIMIT 1
");
$atcStmt->execute([$atcId]);
$atc = $atcStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$defaultPlace = trim((string)($atc['city'] ?? ''));

ensureAdmissionAbacusMarksSchema($pdo);
$grades = abacusVedicCertificateGrades();
$templateOk = abacusVedicStudentCertificateTemplatePath() !== null;
$flashOk = '';
$flashErr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_abacus_grade'])) {
    $admissionId = (int)($_POST['admission_id'] ?? 0);
    $level = trim((string)($_POST['level'] ?? ''));
    $grade = trim((string)($_POST['grade'] ?? ''));
    $scoreRaw = trim((string)($_POST['score'] ?? ''));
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
            $flashErr = 'Grade can only be saved for Abacus / Vedic Maths students.';
        } elseif (!upsertAdmissionAbacusMarks(
            $pdo,
            $admissionId,
            $level,
            $grade,
            $score,
            $atcId,
            $userId,
            'ATC CENTER',
            null
        )) {
            $flashErr = 'Could not save. Choose level (1st–8th) and grade (A++–C). Score is optional (0–100).';
        } else {
            $flashOk = 'Grade saved for this student. You can preview or download the certificate.';
        }
    }
}

$students = [];
try {
    // Looser course join (name match even if course row is inactive) so every
    // Abacus / Vedic admission at this ATC is listed.
    $st = $pdo->prepare("
        SELECT
            a.id, a.roll_no, a.registration_id,
            a.first_name, a.middle_name, a.last_name, a.gender,
            a.course, a.photo, a.admission_date,
            c.course_type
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
        ORDER BY a.first_name ASC, a.last_name ASC, a.id DESC
    ");
    $st->execute([$atcId]);
    $seen = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $id = (int)($row['id'] ?? 0);
        if ($id <= 0 || isset($seen[$id])) {
            continue;
        }
        if (!isAbacusOrVedicCourse($row['course_type'] ?? null, $row['course'] ?? null)) {
            continue;
        }
        $seen[$id] = true;
        $students[] = $row;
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
    $levelGuess = guessAbacusVedicLevelFromCourse($s['course'] ?? '');
    if ($levelGuess !== '') {
        $levelGuess = normalizeAbacusCertificateLevel($levelGuess);
    }
    if ($levelGuess !== '' && !preg_match('/^[1-8](st|nd|rd|th)$/i', $levelGuess)) {
        $levelGuess = '';
    }
    $rows[] = [
        'id' => $sid,
        'name' => studentDisplayNameFrom($s),
        'reg_id' => $reg,
        'course' => (string)($s['course'] ?? ''),
        'stream' => abacusVedicStreamLabel($s['course_type'] ?? null, $s['course'] ?? null),
        'level' => $saved['level'] ?? $levelGuess,
        'grade' => $saved['grade'] ?? '',
        'score' => $saved['score'] ?? null,
        'complete' => $saved !== null,
    ];
}
$savedCount = 0;
foreach ($rows as $r) {
    if (!empty($r['complete'])) {
        $savedCount++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Abacus / Vedic Certificate — ATC | Gyanam India</title>
    <?php include __DIR__ . '/../includes/head_fonts.php'; ?>
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    <style>
        .av-note { background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;border-radius:12px;padding:.85rem 1rem;font-size:.84rem;font-weight:600;margin-bottom:1rem;line-height:1.45 }
        .av-ok { background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;border-radius:10px;padding:.7rem 1rem;margin-bottom:1rem;font-weight:700 }
        .av-err { background:#fef2f2;border:1px solid #fecaca;color:#991b1b;border-radius:10px;padding:.7rem 1rem;margin-bottom:1rem;font-weight:700 }
        .av-warn { background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;border-radius:10px;padding:.7rem .9rem;font-size:.84rem;font-weight:600;margin-bottom:1rem }
        .av-kpi { display:grid;grid-template-columns:repeat(3,1fr);gap:.75rem;margin-bottom:1rem }
        .av-kpi div { background:#fff;border:1px solid #e6eaf3;border-radius:14px;padding:.9rem 1rem }
        .av-kpi strong { display:block;font-size:1.45rem;font-weight:800;color:#111827 }
        .av-kpi span { font-size:.72rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#64748b }
        .av-card { background:#fff;border:1px solid #e6eaf3;border-radius:14px;overflow:hidden }
        .av-head { display:flex;align-items:center;justify-content:space-between;gap:.75rem;padding:.85rem 1rem;border-bottom:1px solid #eef1fd;flex-wrap:wrap }
        .av-head h3 { margin:0;font-size:.95rem;font-weight:800 }
        .av-search { height:36px;border:1.5px solid #e2e8f0;border-radius:8px;padding:0 .7rem;font-weight:600;min-width:220px }
        .av-meta { font-size:.78rem;color:#64748b;font-weight:600;margin:.15rem 0 0 }
        .av-table { width:100%;border-collapse:collapse;font-size:.8rem }
        .av-table th { text-align:left;font-size:.68rem;letter-spacing:.03em;text-transform:uppercase;color:#64748b;padding:.65rem .5rem;background:#f8fafc;white-space:nowrap }
        .av-table td { padding:.55rem .5rem;border-top:1px solid #f1f5f9;vertical-align:middle }
        .av-name { font-weight:800;color:#111827 }
        .av-sub { font-size:.72rem;color:#64748b;font-weight:600 }
        .av-table select, .av-table input[type=number] {
            height:32px;border:1.5px solid #e2e8f0;border-radius:8px;padding:0 .45rem;font-weight:700;background:#fff
        }
        .av-table select { min-width:78px }
        .av-table input[type=number] { width:72px;text-align:center }
        .av-btn {
            height:32px;padding:0 .7rem;border:none;border-radius:8px;background:#059669;color:#fff;
            font-weight:800;cursor:pointer;font-size:.75rem;display:inline-flex;align-items:center;text-decoration:none
        }
        .av-btn.ghost { background:#fff;color:#0f766e;border:1.5px solid #99f6e4 }
        .av-btn:disabled { opacity:.45;cursor:not-allowed }
        .badge { display:inline-block;padding:.15rem .45rem;border-radius:999px;font-size:.68rem;font-weight:800 }
        .badge-ok { background:#d1fae5;color:#065f46 }
        .badge-wait { background:#fef3c7;color:#92400e }
        .av-actions { display:flex;flex-wrap:wrap;gap:.35rem;align-items:center }
        .av-key { font-size:.72rem;color:#64748b;font-weight:600;margin-top:.35rem }
        @media (max-width:900px) { .av-kpi { grid-template-columns:1fr } }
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
                    <h2>Abacus / Vedic Certificate</h2>
                    <p>All Abacus &amp; Vedic Maths students — add grade, then print</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div class="page-content">
            <div class="av-kpi">
                <div><strong><?= count($rows) ?></strong><span>Abacus / Vedic students</span></div>
                <div><strong><?= $savedCount ?></strong><span>Grade saved</span></div>
                <div><strong><?= count($rows) - $savedCount ?></strong><span>Grade pending</span></div>
            </div>

            <div class="av-note">
                Showing <strong>all Abacus and Vedic Maths</strong> students at this centre.
                Exam is taken <strong>physically at ATC</strong> — add <strong>level</strong> and <strong>grade</strong> here, then Preview / Download.
                Place on the certificate is always <strong><?= htmlspecialchars($defaultPlace !== '' ? $defaultPlace : 'your ATC city') ?></strong>.
                <div class="av-key">Grade key: A++ : 90+ · A+ : 80–89 · A : 66–79 · B : 55–65 · C : 40–54</div>
            </div>

            <?php if (!$templateOk): ?>
                <div class="av-warn">Certificate template file is missing. Contact Head Office.</div>
            <?php endif; ?>
            <?php if ($flashOk !== ''): ?><div class="av-ok"><?= htmlspecialchars($flashOk) ?></div><?php endif; ?>
            <?php if ($flashErr !== ''): ?><div class="av-err"><?= htmlspecialchars($flashErr) ?></div><?php endif; ?>

            <div class="av-card">
                <div class="av-head">
                    <div>
                        <h3>Students &amp; grades</h3>
                        <p class="av-meta">ATC: <?= htmlspecialchars($atc['name'] ?? '') ?> · Place: <?= htmlspecialchars($defaultPlace !== '' ? $defaultPlace : '—') ?></p>
                    </div>
                    <input type="search" class="av-search" id="avSearch" placeholder="Search name, course or reg ID" autocomplete="off">
                </div>

                <?php if (empty($rows)): ?>
                    <div style="padding:2rem 1rem;color:#64748b;font-weight:600">
                        No active Abacus or Vedic Maths students found for this centre.
                        Check that the student’s course name or course type contains Abacus / Vedic.
                    </div>
                <?php else: ?>
                <div style="overflow-x:auto" id="avScroll">
                <table class="av-table" id="avTable">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Student</th>
                            <th>Level</th>
                            <th>Grade</th>
                            <th>Score</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $i => $r): ?>
                        <tr data-search="<?= htmlspecialchars(mb_strtolower($r['name'] . ' ' . $r['reg_id'] . ' ' . $r['course'] . ' ' . $r['stream'])) ?>">
                            <td><?= $i + 1 ?></td>
                            <td>
                                <div class="av-name"><?= htmlspecialchars($r['name']) ?></div>
                                <div class="av-sub"><?= htmlspecialchars($r['reg_id'] ?: ('#' . $r['id'])) ?> · <?= htmlspecialchars($r['stream']) ?> · <?= htmlspecialchars($r['course']) ?></div>
                            </td>
                            <td>
                                <select form="av-<?= (int)$r['id'] ?>" name="level" required>
                                    <option value="">—</option>
                                    <?php for ($lv = 1; $lv <= 8; $lv++):
                                        $ord = abacusCertificateLevelOrdinal($lv);
                                    ?>
                                        <option value="<?= htmlspecialchars($ord) ?>" <?= ($r['level'] === $ord) ? 'selected' : '' ?>><?= htmlspecialchars($ord) ?></option>
                                    <?php endfor; ?>
                                </select>
                            </td>
                            <td>
                                <select form="av-<?= (int)$r['id'] ?>" name="grade" required>
                                    <option value="">— Add grade —</option>
                                    <?php foreach ($grades as $g): ?>
                                        <option value="<?= htmlspecialchars($g) ?>" <?= ($r['grade'] === $g) ? 'selected' : '' ?>><?= htmlspecialchars($g) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <input form="av-<?= (int)$r['id'] ?>" type="number" name="score" min="0" max="100"
                                       placeholder="opt." value="<?= $r['score'] !== null ? (int)$r['score'] : '' ?>">
                            </td>
                            <td>
                                <?php if ($r['complete']): ?>
                                    <span class="badge badge-ok">Grade saved</span>
                                <?php else: ?>
                                    <span class="badge badge-wait">Add grade</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="av-actions">
                                    <form id="av-<?= (int)$r['id'] ?>" method="post">
                                        <input type="hidden" name="save_abacus_grade" value="1">
                                        <input type="hidden" name="admission_id" value="<?= (int)$r['id'] ?>">
                                        <button type="submit" class="av-btn">Save grade</button>
                                    </form>
                                    <?php if ($r['complete'] && $templateOk): ?>
                                        <a class="av-btn ghost" target="_blank" rel="noopener"
                                           href="generate_abacus_vedic_certificate.php?admission_id=<?= (int)$r['id'] ?>&preview=1">Preview</a>
                                        <a class="av-btn" target="_blank" rel="noopener"
                                           href="generate_abacus_vedic_certificate.php?admission_id=<?= (int)$r['id'] ?>">Download</a>
                                    <?php else: ?>
                                        <button type="button" class="av-btn ghost" disabled title="Save grade first">Preview</button>
                                        <button type="button" class="av-btn" disabled title="Save grade first">Download</button>
                                    <?php endif; ?>
                                </div>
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
const avPager = initListPager({
    rows: '#avTable tbody tr',
    mount: '#avScroll',
    label: 'students',
    match: function (row) {
        const q = (document.getElementById('avSearch')?.value || '').trim().toLowerCase();
        return !q || (row.dataset.search || '').indexOf(q) !== -1;
    }
});
document.getElementById('avSearch')?.addEventListener('input', function () {
    avPager.refresh(true);
});
</script>
</body>
</html>
