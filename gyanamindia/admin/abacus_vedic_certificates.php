<?php
/**
 * Admin — Abacus / Vedic Maths grades + certificate download
 * HO prints/dispatches certificates. ATC enters grade only after share paid.
 * Admin can set/override grade and download/preview PDFs.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['Admin']);

$pdo = getDBConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);

ensureSharePaymentSchema($pdo);
ensureAdmissionAbacusMarksSchema($pdo);

$grades = abacusVedicCertificateGrades();
$templateOk = abacusVedicStudentCertificateTemplatePath() !== null;
$flashOk = '';
$flashErr = '';

$atcs = [];
try {
    $atcs = $pdo->query("
        SELECT id, name, atc_code, city
        FROM atc_centers
        WHERE status = 'Active' OR status IS NULL OR status = ''
        ORDER BY name ASC
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {
    try {
        $atcs = $pdo->query("SELECT id, name, atc_code, city FROM atc_centers ORDER BY name ASC")
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e2) {
        $atcs = [];
    }
}

$filterAtcId = (int)($_GET['atc_id'] ?? 0);

function adminAbacusPhotoUrl(?string $photoRel): string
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
    $keepAtc = (int)($_POST['atc_id'] ?? $filterAtcId);

    if ($admissionId <= 0) {
        $flashErr = 'Invalid student.';
    } else {
        $chk = $pdo->prepare("
            SELECT a.id, a.course, a.atc_id, c.course_type
            FROM admissions a
            LEFT JOIN courses c ON c.course_name = a.course
            WHERE a.id = ? AND a.status = 'Active'
            LIMIT 1
        ");
        $chk->execute([$admissionId]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $flashErr = 'Student not found.';
        } elseif (!isAbacusOrVedicCourse($row['course_type'] ?? null, $row['course'] ?? null)) {
            $flashErr = 'Not an Abacus / Vedic Maths student.';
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
                (int)($row['atc_id'] ?? 0) ?: null,
                $userId,
                'Admin',
                null
            )) {
                $flashErr = 'Could not save. Choose a valid grade (A++–C).';
            } else {
                $flashOk = 'Grade saved. You can preview or download the certificate.';
            }
        }
    }
    if ($keepAtc > 0) {
        $filterAtcId = $keepAtc;
    }
}

$paidMap = getHoSharePaidAdmissionIds($pdo, $filterAtcId > 0 ? $filterAtcId : null);

$students = [];
try {
    $sql = "
        SELECT
            a.id, a.atc_id, a.roll_no, a.registration_id,
            a.first_name, a.middle_name, a.last_name, a.gender,
            a.course, a.photo, COALESCE(a.ho_share_paid, 0) AS ho_share_paid,
            c.course_type,
            atc.name AS atc_name, atc.city AS atc_city, atc.atc_code
        FROM admissions a
        LEFT JOIN courses c ON c.course_name = a.course
        LEFT JOIN atc_centers atc ON atc.id = a.atc_id
        WHERE a.status = 'Active'
          AND (
                LOWER(COALESCE(a.course, '')) LIKE '%abacus%'
             OR LOWER(COALESCE(a.course, '')) LIKE '%vedic%'
             OR LOWER(COALESCE(c.course_type, '')) LIKE '%abacus%'
             OR LOWER(COALESCE(c.course_type, '')) LIKE '%vedic%'
          )
    ";
    $params = [];
    if ($filterAtcId > 0) {
        $sql .= ' AND a.atc_id = ?';
        $params[] = $filterAtcId;
    }
    $sql .= ' ORDER BY atc.name ASC, a.first_name ASC, a.last_name ASC, a.id DESC';
    $st = $pdo->prepare($sql);
    $st->execute($params);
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
    $photoUrl = adminAbacusPhotoUrl($s['photo'] ?? null);
    $sharePaid = !empty($s['ho_share_paid']) || isset($paidMap[$sid]);
    $name = studentDisplayNameFrom($s);
    $initials = '';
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
    $complete = $saved !== null && ($saved['grade'] ?? '') !== '';
    $rows[] = [
        'id' => $sid,
        'atc_id' => (int)($s['atc_id'] ?? 0),
        'atc_name' => (string)($s['atc_name'] ?? ''),
        'atc_city' => (string)($s['atc_city'] ?? ''),
        'name' => $name,
        'initials' => $initials,
        'photo' => $photoUrl,
        'reg_id' => $reg,
        'course' => (string)($s['course'] ?? ''),
        'stream' => abacusVedicStreamLabel($s['course_type'] ?? null, $s['course'] ?? null),
        'level' => $level,
        'grade' => $saved['grade'] ?? '',
        'score' => $saved['score'] ?? null,
        'complete' => $complete,
        'level_ok' => $level !== '',
        'share_paid' => $sharePaid,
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
    <title>Abacus / Vedic Certificates — Admin | Gyanam India</title>
    <?php include __DIR__ . '/../includes/head_fonts.php'; ?>
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    <style>
        .av-page { max-width: 1240px; }
        .av-hero {
            border-radius: 18px; padding: 1.25rem 1.35rem; margin-bottom: 1.1rem;
            background: linear-gradient(135deg, #0f172a 0%, #134e4a 55%, #0f766e 100%);
            color: #ecfdf5; box-shadow: 0 10px 28px rgba(15,23,42,.18);
        }
        .av-hero h3 { margin: 0 0 .35rem; font-size: 1.15rem; font-weight: 800; }
        .av-hero p { margin: 0; font-size: .86rem; line-height: 1.5; opacity: .92; max-width: 56rem; }
        .av-kpi { display: grid; grid-template-columns: repeat(3, 1fr); gap: .85rem; margin-bottom: 1.1rem; }
        .av-kpi article { background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 1rem 1.1rem; }
        .av-kpi strong { display: block; font-size: 1.45rem; font-weight: 800; color: #0f172a; }
        .av-kpi span { display: block; margin-top: .3rem; font-size: .68rem; font-weight: 750; letter-spacing: .05em; text-transform: uppercase; color: #64748b; }
        .av-flash { border-radius: 12px; padding: .8rem 1rem; margin-bottom: 1rem; font-weight: 700; font-size: .88rem; }
        .av-flash.ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
        .av-flash.err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .av-flash.warn { background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; }
        .av-filters {
            display: flex; flex-wrap: wrap; gap: .75rem; align-items: end;
            background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 1rem 1.1rem; margin-bottom: 1rem;
        }
        .av-filters label { display: block; font-size: .72rem; font-weight: 750; color: #64748b; margin-bottom: .3rem; text-transform: uppercase; letter-spacing: .04em; }
        .av-filters select, .av-filters input {
            height: 40px; border: 1.5px solid #e2e8f0; border-radius: 10px; padding: 0 .75rem; font-weight: 600; min-width: 220px;
        }
        .av-filters .av-go {
            height: 40px; padding: 0 1rem; border: none; border-radius: 10px; background: #0f766e; color: #fff; font-weight: 800; cursor: pointer;
        }
        .av-panel { background: #fff; border: 1px solid #e2e8f0; border-radius: 18px; overflow: hidden; }
        .av-panel-head {
            display: flex; justify-content: space-between; gap: 1rem; flex-wrap: wrap;
            padding: 1rem 1.15rem; border-bottom: 1px solid #f1f5f9; background: #f8fafc;
        }
        .av-panel-head h3 { margin: 0; font-size: 1rem; font-weight: 800; }
        .av-search { height: 38px; border: 1.5px solid #e2e8f0; border-radius: 10px; padding: 0 .8rem; min-width: 240px; font-weight: 600; }
        .av-row-head, .av-row {
            display: grid;
            grid-template-columns: minmax(240px, 1.5fr) 120px 72px 100px 110px 72px 100px minmax(200px, 1fr);
            gap: .65rem; align-items: center; padding: .9rem 1.1rem;
        }
        .av-row-head {
            background: #f8fafc; font-size: .66rem; font-weight: 800; letter-spacing: .05em;
            text-transform: uppercase; color: #64748b; border-bottom: 1px solid #eef2f7;
        }
        .av-row { border-top: 1px solid #f1f5f9; }
        .av-row:hover { background: #f8fafc; }
        .av-stu { display: flex; gap: .75rem; align-items: center; min-width: 0; }
        .av-photo { width: 48px; height: 60px; border-radius: 9px; object-fit: cover; border: 1.5px solid #e2e8f0; }
        .av-photo-ph {
            width: 48px; height: 60px; border-radius: 9px; display: grid; place-items: center;
            background: #ccfbf1; color: #0f766e; font-weight: 800; border: 1.5px solid #99f6e4;
        }
        .av-name { font-weight: 800; color: #0f172a; font-size: .88rem; }
        .av-sub { margin-top: .15rem; font-size: .72rem; color: #64748b; font-weight: 600; line-height: 1.35; }
        .av-level {
            display: inline-flex; min-width: 44px; height: 30px; align-items: center; justify-content: center;
            padding: 0 .5rem; border-radius: 999px; background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; font-weight: 800;
        }
        .av-level.missing { background: #fff7ed; color: #c2410c; border-color: #fdba74; font-size: .68rem; }
        .av-field select, .av-field input {
            width: 100%; height: 36px; border: 1.5px solid #e2e8f0; border-radius: 9px; padding: 0 .5rem; font-weight: 700;
        }
        .av-badge { display: inline-flex; height: 26px; align-items: center; padding: 0 .55rem; border-radius: 999px; font-size: .68rem; font-weight: 800; }
        .av-badge.ok { background: #d1fae5; color: #065f46; }
        .av-badge.wait { background: #fef3c7; color: #92400e; }
        .av-badge.lock { background: #fee2e2; color: #991b1b; }
        .av-actions { display: flex; flex-wrap: wrap; gap: .35rem; }
        .av-btn {
            height: 32px; padding: 0 .7rem; border: none; border-radius: 8px;
            background: linear-gradient(135deg, #0f766e, #0d9488); color: #fff; font-weight: 800; font-size: .72rem;
            cursor: pointer; text-decoration: none; display: inline-flex; align-items: center;
        }
        .av-btn.ghost { background: #fff; color: #0f766e; border: 1.5px solid #99f6e4; }
        .av-btn:disabled { opacity: .4; cursor: not-allowed; }
        .av-empty { padding: 2.2rem 1rem; text-align: center; color: #64748b; font-weight: 600; }
        @media (max-width: 1100px) {
            .av-kpi { grid-template-columns: 1fr; }
            .av-row-head { display: none; }
            .av-row { grid-template-columns: 1fr 1fr; }
            .av-stu, .av-actions { grid-column: 1 / -1; }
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
                    <h2>Abacus / Vedic Certificates</h2>
                    <p>Set grades and download certificates for dispatch</p>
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
                    <h3>Print &amp; dispatch Abacus / Vedic certificates</h3>
                    <p>
                        ATC can save grades only after HO share is paid. You can set or correct grades here and download the landscape certificate for printing and dispatch.
                        Level is always taken from the course name. Place on the certificate is the ATC city.
                    </p>
                </div>

                <div class="av-kpi">
                    <article><strong><?= count($rows) ?></strong><span>Students listed</span></article>
                    <article><strong><?= $savedCount ?></strong><span>Grade saved</span></article>
                    <article><strong><?= count($rows) - $savedCount ?></strong><span>Grade pending</span></article>
                </div>

                <form class="av-filters" method="get">
                    <div>
                        <label for="atc_id">Filter by ATC</label>
                        <select name="atc_id" id="atc_id">
                            <option value="0">All ATCs</option>
                            <?php foreach ($atcs as $a): ?>
                                <option value="<?= (int)$a['id'] ?>" <?= $filterAtcId === (int)$a['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(($a['name'] ?? '') . (!empty($a['city']) ? ' · ' . $a['city'] : '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="av-go">Apply</button>
                </form>

                <?php if (!$templateOk): ?>
                    <div class="av-flash warn">Certificate template missing under assets/templates/.</div>
                <?php endif; ?>
                <?php if ($flashOk !== ''): ?><div class="av-flash ok"><?= htmlspecialchars($flashOk) ?></div><?php endif; ?>
                <?php if ($flashErr !== ''): ?><div class="av-flash err"><?= htmlspecialchars($flashErr) ?></div><?php endif; ?>

                <div class="av-panel">
                    <div class="av-panel-head">
                        <h3>Students</h3>
                        <input type="search" class="av-search" id="avSearch" placeholder="Search name, ATC, course, reg ID" autocomplete="off">
                    </div>
                    <?php if (empty($rows)): ?>
                        <div class="av-empty">No Abacus / Vedic Maths students found<?= $filterAtcId > 0 ? ' for this ATC' : '' ?>.</div>
                    <?php else: ?>
                        <div class="av-row-head">
                            <div>Student</div><div>ATC</div><div>Level</div><div>Share</div><div>Grade</div><div>Score</div><div>Status</div><div>Actions</div>
                        </div>
                        <div id="avScroll">
                        <?php foreach ($rows as $r): ?>
                            <div class="av-row" data-search="<?= htmlspecialchars(mb_strtolower($r['name'] . ' ' . $r['reg_id'] . ' ' . $r['course'] . ' ' . $r['atc_name'] . ' ' . $r['stream'])) ?>">
                                <div class="av-stu">
                                    <?php if ($r['photo'] !== ''): ?>
                                        <img class="av-photo" src="<?= htmlspecialchars($r['photo']) ?>" alt="">
                                    <?php else: ?>
                                        <div class="av-photo-ph"><?= htmlspecialchars($r['initials']) ?></div>
                                    <?php endif; ?>
                                    <div>
                                        <div class="av-name"><?= htmlspecialchars($r['name']) ?></div>
                                        <div class="av-sub"><?= htmlspecialchars($r['reg_id'] ?: ('#' . $r['id'])) ?> · <?= htmlspecialchars($r['stream']) ?><br><?= htmlspecialchars($r['course']) ?></div>
                                    </div>
                                </div>
                                <div class="av-sub" style="margin:0;color:#334155;font-weight:700">
                                    <?= htmlspecialchars($r['atc_name'] ?: '—') ?>
                                    <?php if ($r['atc_city'] !== ''): ?><br><span style="color:#64748b;font-weight:600"><?= htmlspecialchars($r['atc_city']) ?></span><?php endif; ?>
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
                                        <span class="av-badge ok">Paid</span>
                                    <?php else: ?>
                                        <span class="av-badge lock">Unpaid</span>
                                    <?php endif; ?>
                                </div>
                                <div class="av-field">
                                    <select form="av-<?= (int)$r['id'] ?>" name="grade" required <?= $r['level_ok'] ? '' : 'disabled' ?>>
                                        <option value="">Add grade</option>
                                        <?php foreach ($grades as $g): ?>
                                            <option value="<?= htmlspecialchars($g) ?>" <?= ($r['grade'] === $g) ? 'selected' : '' ?>><?= htmlspecialchars($g) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="av-field">
                                    <input form="av-<?= (int)$r['id'] ?>" type="number" name="score" min="0" max="100"
                                           placeholder="Opt." value="<?= $r['score'] !== null ? (int)$r['score'] : '' ?>"
                                           <?= $r['level_ok'] ? '' : 'disabled' ?>>
                                </div>
                                <div>
                                    <?php if ($r['complete']): ?>
                                        <span class="av-badge ok">Ready</span>
                                    <?php else: ?>
                                        <span class="av-badge wait">Pending</span>
                                    <?php endif; ?>
                                </div>
                                <div class="av-actions">
                                    <form id="av-<?= (int)$r['id'] ?>" method="post">
                                        <input type="hidden" name="save_abacus_grade" value="1">
                                        <input type="hidden" name="admission_id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="atc_id" value="<?= (int)$filterAtcId ?>">
                                        <button type="submit" class="av-btn" <?= $r['level_ok'] ? '' : 'disabled' ?>>Save grade</button>
                                    </form>
                                    <?php if ($r['complete'] && $templateOk): ?>
                                        <a class="av-btn ghost" target="_blank" rel="noopener"
                                           href="../atc/generate_abacus_vedic_certificate.php?admission_id=<?= (int)$r['id'] ?>&preview=1">Preview</a>
                                        <a class="av-btn" target="_blank" rel="noopener"
                                           href="../atc/generate_abacus_vedic_certificate.php?admission_id=<?= (int)$r['id'] ?>">Download</a>
                                    <?php else: ?>
                                        <button type="button" class="av-btn ghost" disabled>Preview</button>
                                        <button type="button" class="av-btn" disabled>Download</button>
                                    <?php endif; ?>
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
