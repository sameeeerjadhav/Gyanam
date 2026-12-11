<?php
/**
 * ATC — Abacus / Vedic Maths grades
 * Lists Abacus / Vedic students with photo. Level from course name.
 * Grade can be saved only after HO share is paid.
 * Soft-copy preview/download is Admin-only (certificates are dispatched).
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

ensureSharePaymentSchema($pdo);
ensureAdmissionAbacusMarksSchema($pdo);

$atcStmt = $pdo->prepare("
    SELECT id, name, atc_code, city, district, taluka, state, center_type
    FROM atc_centers WHERE id = ? LIMIT 1
");
$atcStmt->execute([$atcId]);
$atc = $atcStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$defaultPlace = trim((string)($atc['city'] ?? ''));

$grades = abacusVedicCertificateGrades();
$flashOk = '';
$flashErr = '';

function abacusVedicStudentPhotoUrlAtc(?string $photoRel): string
{
    $photoRel = trim((string)$photoRel);
    if ($photoRel === '') {
        return '';
    }
    $fs = __DIR__ . '/../' . ltrim(str_replace('\\', '/', $photoRel), '/');
    if (!is_file($fs)) {
        return '';
    }
    return '../' . ltrim(str_replace('\\', '/', $photoRel), '/');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_abacus_grade'])) {
    $admissionId = (int)($_POST['admission_id'] ?? 0);
    $grade = trim((string)($_POST['grade'] ?? ''));
    $scoreRaw = trim((string)($_POST['score'] ?? ''));
    $score = $scoreRaw !== '' ? $scoreRaw : null;

    if ($admissionId <= 0) {
        $flashErr = 'Invalid student.';
    } else {
        $chk = $pdo->prepare("
            SELECT a.id, a.course, a.atc_id, COALESCE(a.ho_share_paid, 0) AS ho_share_paid, c.course_type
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
        } elseif (!admissionHasHoSharePaid($pdo, $admissionId, $atcId, $row)) {
            $flashErr = 'HO share is not paid for this student. Pay share first, then add grade.';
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
                $atcId,
                $userId,
                'ATC CENTER',
                null
            )) {
                $flashErr = 'Could not save. Choose a valid grade (A++–C). Score is optional (0–100).';
            } else {
                $flashOk = 'Grade saved. Head Office will print and dispatch the certificate.';
            }
        }
    }
}

$paidMap = getHoSharePaidAdmissionIds($pdo, $atcId);
$students = [];
try {
    $st = $pdo->prepare("
        SELECT
            a.id, a.roll_no, a.registration_id,
            a.first_name, a.middle_name, a.last_name, a.gender,
            a.course, a.photo, a.admission_date,
            COALESCE(a.ho_share_paid, 0) AS ho_share_paid,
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
    $level = abacusVedicLevelFromCourseName($s['course'] ?? '');
    $photoUrl = abacusVedicStudentPhotoUrlAtc($s['photo'] ?? null);
    $sharePaid = !empty($s['ho_share_paid']) || isset($paidMap[$sid]);
    $initials = '';
    $name = studentDisplayNameFrom($s);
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
    $canGrade = $sharePaid && $level !== '';
    $rows[] = [
        'id' => $sid,
        'name' => $name,
        'initials' => $initials,
        'photo' => $photoUrl,
        'reg_id' => $reg,
        'course' => (string)($s['course'] ?? ''),
        'stream' => abacusVedicStreamLabel($s['course_type'] ?? null, $s['course'] ?? null),
        'level' => $level,
        'grade' => $saved['grade'] ?? '',
        'score' => $saved['score'] ?? null,
        'complete' => $saved !== null && ($saved['grade'] ?? '') !== '',
        'level_ok' => $level !== '',
        'share_paid' => $sharePaid,
        'can_grade' => $canGrade,
    ];
}
$savedCount = 0;
$sharePaidCount = 0;
foreach ($rows as $r) {
    if (!empty($r['complete'])) {
        $savedCount++;
    }
    if (!empty($r['share_paid'])) {
        $sharePaidCount++;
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
        .av-page { width: 100%; max-width: none; }
        .av-hero {
            border-radius: 18px; padding: 1.25rem 1.35rem 1.3rem; margin-bottom: 1.1rem;
            background:
                radial-gradient(900px 220px at 0% 0%, rgba(16,185,129,.18), transparent 55%),
                linear-gradient(135deg, #064e3b 0%, #0f766e 55%, #115e59 100%);
            color: #ffffff !important; box-shadow: 0 10px 28px rgba(6,78,59,.18);
        }
        .av-hero h3,
        .av-hero p,
        .av-hero strong,
        .av-hero .av-place,
        .av-hero .av-key,
        .av-hero .av-key span {
            color: #ffffff !important;
        }
        .av-hero h3 { margin: 0 0 .35rem; font-size: 1.15rem; font-weight: 800; }
        .av-hero p { margin: 0; font-size: .86rem; line-height: 1.55; opacity: 1; font-weight: 600; max-width: none; }
        .av-hero .av-place {
            display: inline-flex; margin-top: .75rem; background: rgba(255,255,255,.14);
            border: 1px solid rgba(255,255,255,.22); border-radius: 999px; padding: .28rem .7rem;
            font-size: .75rem; font-weight: 700;
        }
        .av-key { margin-top: .65rem; display: flex; flex-wrap: wrap; gap: .4rem; }
        .av-key span {
            background: rgba(255,255,255,.14); border: 1px solid rgba(255,255,255,.2);
            border-radius: 999px; padding: .2rem .55rem; font-size: .68rem; font-weight: 700;
        }
        .av-kpi { display: grid; grid-template-columns: repeat(4, 1fr); gap: .85rem; margin-bottom: 1.1rem; }
        .av-kpi article {
            background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 1rem 1.1rem;
            box-shadow: 0 1px 2px rgba(15,23,42,.04);
        }
        .av-kpi strong { display: block; font-size: 1.45rem; font-weight: 800; color: #0f172a; }
        .av-kpi span { display: block; margin-top: .3rem; font-size: .68rem; font-weight: 750; letter-spacing: .05em; text-transform: uppercase; color: #64748b; }
        .av-flash { border-radius: 12px; padding: .8rem 1rem; margin-bottom: 1rem; font-weight: 700; font-size: .88rem; }
        .av-flash.ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
        .av-flash.err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .av-panel { background: #fff; border: 1px solid #e2e8f0; border-radius: 18px; overflow: hidden; box-shadow: 0 8px 24px rgba(15,23,42,.04); }
        .av-panel-head {
            display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem;
            padding: 1rem 1.15rem; border-bottom: 1px solid #f1f5f9; flex-wrap: wrap;
            background: linear-gradient(180deg, #f8fafc, #fff);
        }
        .av-panel-head h3 { margin: 0; font-size: 1rem; font-weight: 800; }
        .av-panel-head p { margin: .25rem 0 0; font-size: .78rem; color: #64748b; font-weight: 600; }
        .av-search-wrap { position: relative; min-width: min(280px, 100%); }
        .av-search-wrap svg { position: absolute; left: .75rem; top: 50%; transform: translateY(-50%); width: 16px; height: 16px; color: #94a3b8; }
        .av-search {
            width: 100%; height: 40px; border: 1.5px solid #e2e8f0; border-radius: 11px;
            padding: 0 .85rem 0 2.2rem; font-weight: 600; font-size: .88rem;
        }
        .av-search:focus { outline: none; border-color: #14b8a6; box-shadow: 0 0 0 3px rgba(20,184,166,.15); }
        .av-row-head, .av-row {
            display: grid;
            grid-template-columns: minmax(260px, 2fr) 90px 120px minmax(130px, 1fr) 100px 130px 140px;
            gap: .85rem; align-items: center; padding: .95rem 1.25rem;
            width: 100%;
        }
        .av-row-head {
            background: #f8fafc; border-bottom: 1px solid #eef2f7;
            font-size: .68rem; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; color: #64748b;
        }
        .av-row { border-top: 1px solid #f1f5f9; }
        .av-row:hover { background: #f8fafc; }
        .av-stu { display: flex; align-items: center; gap: .8rem; min-width: 0; }
        .av-photo { width: 52px; height: 64px; border-radius: 10px; object-fit: cover; border: 1.5px solid #e2e8f0; }
        .av-photo-ph {
            width: 52px; height: 64px; border-radius: 10px; display: grid; place-items: center;
            background: linear-gradient(145deg, #ccfbf1, #99f6e4); color: #0f766e; font-weight: 800; border: 1.5px solid #99f6e4;
        }
        .av-name { font-weight: 800; color: #0f172a; font-size: .9rem; }
        .av-sub { margin-top: .2rem; font-size: .74rem; color: #64748b; font-weight: 600; line-height: 1.35; }
        .av-level {
            display: inline-flex; align-items: center; justify-content: center; min-width: 48px; height: 32px;
            padding: 0 .55rem; border-radius: 999px; background: #ecfdf5; color: #047857;
            border: 1px solid #a7f3d0; font-weight: 800; font-size: .82rem;
        }
        .av-level.missing { background: #fff7ed; color: #c2410c; border-color: #fdba74; font-size: .7rem; }
        .av-field select, .av-field input[type=number] {
            width: 100%; height: 38px; border: 1.5px solid #e2e8f0; border-radius: 10px;
            padding: 0 .55rem; font-weight: 700; background: #fff; font-size: .85rem;
        }
        .av-field select:disabled, .av-field input:disabled { background: #f8fafc; color: #94a3b8; }
        .av-badge {
            display: inline-flex; align-items: center; justify-content: center; height: 28px;
            padding: 0 .6rem; border-radius: 999px; font-size: .7rem; font-weight: 800;
        }
        .av-badge.ok { background: #d1fae5; color: #065f46; }
        .av-badge.wait { background: #fef3c7; color: #92400e; }
        .av-badge.lock { background: #fee2e2; color: #991b1b; }
        .av-btn {
            height: 34px; padding: 0 .8rem; border: none; border-radius: 9px;
            background: linear-gradient(135deg, #059669, #0d9488); color: #fff;
            font-weight: 800; cursor: pointer; font-size: .75rem;
        }
        .av-btn:disabled { opacity: .42; cursor: not-allowed; }
        .av-empty { padding: 2.5rem 1.25rem; text-align: center; color: #64748b; font-weight: 600; }
        @media (max-width: 1100px) {
            .av-kpi { grid-template-columns: 1fr 1fr; }
            .av-row-head { display: none; }
            .av-row { grid-template-columns: 1fr 1fr; }
            .av-stu { grid-column: 1 / -1; }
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
                    <h2>Abacus / Vedic Certificate</h2>
                    <p>Add grade after share is paid · certificates are dispatched by HO</p>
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
                    <h3>Centre exam grades</h3>
                    <p>
                        Add grade only after <strong>HO share is paid</strong> for the student.
                        Level comes from the course name and cannot be edited.
                        Soft-copy certificates are printed by Head Office and dispatched to your ATC — preview/download is not available here.
                    </p>
                    <div class="av-place">Place on certificate · <?= htmlspecialchars($defaultPlace !== '' ? $defaultPlace : 'ATC city') ?></div>
                    <div class="av-key">
                        <span>A++ : 90+</span><span>A+ : 80–89</span><span>A : 66–79</span><span>B : 55–65</span><span>C : 40–54</span>
                    </div>
                </div>

                <div class="av-kpi">
                    <article><strong><?= count($rows) ?></strong><span>Students</span></article>
                    <article><strong><?= $sharePaidCount ?></strong><span>Share paid</span></article>
                    <article><strong><?= $savedCount ?></strong><span>Grade saved</span></article>
                    <article><strong><?= count($rows) - $savedCount ?></strong><span>Grade pending</span></article>
                </div>

                <?php if ($flashOk !== ''): ?><div class="av-flash ok"><?= htmlspecialchars($flashOk) ?></div><?php endif; ?>
                <?php if ($flashErr !== ''): ?><div class="av-flash err"><?= htmlspecialchars($flashErr) ?></div><?php endif; ?>

                <div class="av-panel">
                    <div class="av-panel-head">
                        <div>
                            <h3>Students &amp; grades</h3>
                            <p><?= htmlspecialchars($atc['name'] ?? '') ?> · <?= htmlspecialchars($defaultPlace !== '' ? $defaultPlace : '—') ?></p>
                        </div>
                        <div class="av-search-wrap">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                            <input type="search" class="av-search" id="avSearch" placeholder="Search name, course or reg ID" autocomplete="off">
                        </div>
                    </div>

                    <?php if (empty($rows)): ?>
                        <div class="av-empty">No active Abacus or Vedic Maths students found for this centre.</div>
                    <?php else: ?>
                        <div class="av-row-head">
                            <div>Student</div><div>Level</div><div>Share</div><div>Grade</div><div>Score</div><div>Status</div><div>Action</div>
                        </div>
                        <div id="avScroll">
                        <?php foreach ($rows as $r): ?>
                            <div class="av-row" data-search="<?= htmlspecialchars(mb_strtolower($r['name'] . ' ' . $r['reg_id'] . ' ' . $r['course'] . ' ' . $r['stream'])) ?>">
                                <div class="av-stu">
                                    <?php if ($r['photo'] !== ''): ?>
                                        <img class="av-photo" src="<?= htmlspecialchars($r['photo']) ?>" alt="<?= htmlspecialchars($r['name']) ?>">
                                    <?php else: ?>
                                        <div class="av-photo-ph"><?= htmlspecialchars($r['initials']) ?></div>
                                    <?php endif; ?>
                                    <div>
                                        <div class="av-name"><?= htmlspecialchars($r['name']) ?></div>
                                        <div class="av-sub"><?= htmlspecialchars($r['reg_id'] ?: ('#' . $r['id'])) ?> · <?= htmlspecialchars($r['stream']) ?><br><?= htmlspecialchars($r['course']) ?></div>
                                    </div>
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
                                        <span class="av-badge ok">Share paid</span>
                                    <?php else: ?>
                                        <span class="av-badge lock">Share unpaid</span>
                                    <?php endif; ?>
                                </div>
                                <div class="av-field">
                                    <select form="av-<?= (int)$r['id'] ?>" name="grade" required <?= $r['can_grade'] ? '' : 'disabled' ?>>
                                        <option value="">Add grade</option>
                                        <?php foreach ($grades as $g): ?>
                                            <option value="<?= htmlspecialchars($g) ?>" <?= ($r['grade'] === $g) ? 'selected' : '' ?>><?= htmlspecialchars($g) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="av-field">
                                    <input form="av-<?= (int)$r['id'] ?>" type="number" name="score" min="0" max="100"
                                           placeholder="Opt." value="<?= $r['score'] !== null ? (int)$r['score'] : '' ?>"
                                           <?= $r['can_grade'] ? '' : 'disabled' ?>>
                                </div>
                                <div>
                                    <?php if ($r['complete']): ?>
                                        <span class="av-badge ok">Grade saved</span>
                                    <?php elseif (!$r['share_paid']): ?>
                                        <span class="av-badge lock">Pay share</span>
                                    <?php else: ?>
                                        <span class="av-badge wait">Add grade</span>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <form id="av-<?= (int)$r['id'] ?>" method="post">
                                        <input type="hidden" name="save_abacus_grade" value="1">
                                        <input type="hidden" name="admission_id" value="<?= (int)$r['id'] ?>">
                                        <button type="submit" class="av-btn" <?= $r['can_grade'] ? '' : 'disabled' ?>
                                            title="<?= $r['share_paid'] ? 'Save grade' : 'Pay HO share first' ?>">Save grade</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </main>
</div>
<script src="../assets/js/dashboard.js"></script>
<script src="../assets/js/list-pager.js"></script>
<script>
const avPager = initListPager({
    rows: '#avScroll .av-row',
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
