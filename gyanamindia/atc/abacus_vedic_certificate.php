<?php
/**
 * ATC — Abacus / Vedic Maths certificates
 * Lists every Abacus / Vedic Maths student at this centre with photo.
 * Level is fixed from the course name; ATC only adds grade, then prints.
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

/** Level on certificate = course name only (e.g. Abacus Level-2 → 2nd). */
function abacusVedicLevelFromCourseName(?string $courseName): string
{
    $level = guessAbacusVedicLevelFromCourse($courseName);
    if ($level !== '') {
        $level = normalizeAbacusCertificateLevel($level);
    }
    if ($level !== '' && preg_match('/^[1-8](st|nd|rd|th)$/i', $level)) {
        return $level;
    }
    return '';
}

function abacusVedicStudentPhotoUrl(?string $photoRel): string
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
                $flashOk = 'Grade saved. You can preview or download the certificate.';
            }
        }
    }
}

$students = [];
try {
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
    $level = abacusVedicLevelFromCourseName($s['course'] ?? '');
    $photoUrl = abacusVedicStudentPhotoUrl($s['photo'] ?? null);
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
        .av-page { max-width: 1180px; }
        .av-hero {
            position: relative; overflow: hidden;
            border-radius: 18px; padding: 1.25rem 1.35rem 1.3rem;
            margin-bottom: 1.1rem;
            background:
                radial-gradient(900px 220px at 0% 0%, rgba(16,185,129,.18), transparent 55%),
                radial-gradient(700px 200px at 100% 0%, rgba(13,148,136,.14), transparent 50%),
                linear-gradient(135deg, #064e3b 0%, #0f766e 55%, #115e59 100%);
            color: #ecfdf5;
            box-shadow: 0 10px 28px rgba(6,78,59,.18);
        }
        .av-hero h3 { margin: 0 0 .35rem; font-size: 1.15rem; font-weight: 800; letter-spacing: -.01em; }
        .av-hero p { margin: 0; font-size: .86rem; line-height: 1.5; opacity: .92; font-weight: 550; max-width: 52rem; }
        .av-hero .av-place {
            display: inline-flex; align-items: center; gap: .35rem; margin-top: .75rem;
            background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.18);
            border-radius: 999px; padding: .28rem .7rem; font-size: .75rem; font-weight: 700;
        }
        .av-kpi {
            display: grid; grid-template-columns: repeat(3, 1fr); gap: .85rem; margin-bottom: 1.1rem;
        }
        .av-kpi article {
            background: #fff; border: 1px solid #e2e8f0; border-radius: 16px;
            padding: 1rem 1.1rem; box-shadow: 0 1px 2px rgba(15,23,42,.04);
        }
        .av-kpi strong {
            display: block; font-size: 1.55rem; font-weight: 800; color: #0f172a; line-height: 1.1;
        }
        .av-kpi span {
            display: block; margin-top: .3rem; font-size: .7rem; font-weight: 750;
            letter-spacing: .06em; text-transform: uppercase; color: #64748b;
        }
        .av-kpi article:nth-child(2) strong { color: #059669; }
        .av-kpi article:nth-child(3) strong { color: #d97706; }
        .av-flash {
            border-radius: 12px; padding: .8rem 1rem; margin-bottom: 1rem; font-weight: 700; font-size: .88rem;
        }
        .av-flash.ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
        .av-flash.err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .av-flash.warn { background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; }
        .av-panel {
            background: #fff; border: 1px solid #e2e8f0; border-radius: 18px; overflow: hidden;
            box-shadow: 0 8px 24px rgba(15,23,42,.04);
        }
        .av-panel-head {
            display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem;
            padding: 1rem 1.15rem; border-bottom: 1px solid #f1f5f9; flex-wrap: wrap;
            background: linear-gradient(180deg, #f8fafc, #fff);
        }
        .av-panel-head h3 { margin: 0; font-size: 1rem; font-weight: 800; color: #0f172a; }
        .av-panel-head p { margin: .25rem 0 0; font-size: .78rem; color: #64748b; font-weight: 600; }
        .av-search-wrap { position: relative; min-width: min(280px, 100%); }
        .av-search-wrap svg {
            position: absolute; left: .75rem; top: 50%; transform: translateY(-50%);
            width: 16px; height: 16px; color: #94a3b8; pointer-events: none;
        }
        .av-search {
            width: 100%; height: 40px; border: 1.5px solid #e2e8f0; border-radius: 11px;
            padding: 0 .85rem 0 2.2rem; font-weight: 600; font-size: .88rem; background: #fff;
        }
        .av-search:focus { outline: none; border-color: #14b8a6; box-shadow: 0 0 0 3px rgba(20,184,166,.15); }
        .av-list { display: flex; flex-direction: column; gap: 0; }
        .av-row {
            display: grid;
            grid-template-columns: minmax(220px, 1.4fr) 88px 120px 88px 110px minmax(220px, 1fr);
            gap: .85rem; align-items: center;
            padding: 1rem 1.15rem; border-top: 1px solid #f1f5f9;
            transition: background .15s ease;
        }
        .av-row:hover { background: #f8fafc; }
        .av-row-head {
            display: grid;
            grid-template-columns: minmax(220px, 1.4fr) 88px 120px 88px 110px minmax(220px, 1fr);
            gap: .85rem; align-items: center;
            padding: .65rem 1.15rem; background: #f8fafc; border-bottom: 1px solid #eef2f7;
            font-size: .68rem; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; color: #64748b;
        }
        .av-stu { display: flex; align-items: center; gap: .8rem; min-width: 0; }
        .av-photo {
            width: 52px; height: 64px; border-radius: 10px; object-fit: cover; flex-shrink: 0;
            border: 1.5px solid #e2e8f0; background: #f1f5f9; display: block;
        }
        .av-photo-ph {
            width: 52px; height: 64px; border-radius: 10px; flex-shrink: 0;
            display: grid; place-items: center;
            background: linear-gradient(145deg, #ccfbf1, #99f6e4);
            color: #0f766e; font-weight: 800; font-size: .85rem;
            border: 1.5px solid #99f6e4;
        }
        .av-name { font-weight: 800; color: #0f172a; font-size: .92rem; line-height: 1.25; }
        .av-sub { margin-top: .2rem; font-size: .74rem; color: #64748b; font-weight: 600; line-height: 1.35; word-break: break-word; }
        .av-level {
            display: inline-flex; align-items: center; justify-content: center;
            min-width: 52px; height: 34px; padding: 0 .65rem;
            border-radius: 999px; background: #ecfdf5; color: #047857;
            border: 1px solid #a7f3d0; font-weight: 800; font-size: .85rem;
        }
        .av-level.missing { background: #fff7ed; color: #c2410c; border-color: #fdba74; font-size: .72rem; }
        .av-field select, .av-field input[type=number] {
            width: 100%; height: 38px; border: 1.5px solid #e2e8f0; border-radius: 10px;
            padding: 0 .65rem; font-weight: 700; background: #fff; font-size: .85rem;
        }
        .av-field select:focus, .av-field input[type=number]:focus {
            outline: none; border-color: #14b8a6; box-shadow: 0 0 0 3px rgba(20,184,166,.14);
        }
        .av-badge {
            display: inline-flex; align-items: center; justify-content: center;
            height: 28px; padding: 0 .65rem; border-radius: 999px; font-size: .72rem; font-weight: 800;
        }
        .av-badge.ok { background: #d1fae5; color: #065f46; }
        .av-badge.wait { background: #fef3c7; color: #92400e; }
        .av-actions { display: flex; flex-wrap: wrap; gap: .4rem; align-items: center; }
        .av-btn {
            height: 34px; padding: 0 .8rem; border: none; border-radius: 9px;
            background: linear-gradient(135deg, #059669, #0d9488); color: #fff;
            font-weight: 800; cursor: pointer; font-size: .75rem;
            display: inline-flex; align-items: center; justify-content: center; text-decoration: none;
            box-shadow: 0 4px 10px rgba(5,150,105,.18);
        }
        .av-btn.ghost {
            background: #fff; color: #0f766e; border: 1.5px solid #99f6e4; box-shadow: none;
        }
        .av-btn:disabled { opacity: .42; cursor: not-allowed; box-shadow: none; }
        .av-empty {
            padding: 2.5rem 1.25rem; text-align: center; color: #64748b; font-weight: 600; line-height: 1.5;
        }
        .av-key {
            margin-top: .65rem; display: flex; flex-wrap: wrap; gap: .4rem;
        }
        .av-key span {
            background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.16);
            border-radius: 999px; padding: .2rem .55rem; font-size: .68rem; font-weight: 700;
        }
        @media (max-width: 980px) {
            .av-kpi { grid-template-columns: 1fr; }
            .av-row-head { display: none; }
            .av-row {
                grid-template-columns: 1fr 1fr;
                gap: .7rem;
            }
            .av-stu { grid-column: 1 / -1; }
            .av-actions { grid-column: 1 / -1; }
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
                    <p>Student photos · course level locked · ATC grade entry</p>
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
                    <h3>Physical centre exam certificates</h3>
                    <p>
                        All Abacus &amp; Vedic Maths students at this centre are listed below.
                        Level is taken from the course name (not editable). Add the grade after the centre exam, then preview or download.
                        Certificate place is always your ATC city.
                    </p>
                    <div class="av-place">Place on certificate · <?= htmlspecialchars($defaultPlace !== '' ? $defaultPlace : 'ATC city') ?></div>
                    <div class="av-key">
                        <span>A++ : 90+</span>
                        <span>A+ : 80–89</span>
                        <span>A : 66–79</span>
                        <span>B : 55–65</span>
                        <span>C : 40–54</span>
                    </div>
                </div>

                <div class="av-kpi">
                    <article><strong><?= count($rows) ?></strong><span>Abacus / Vedic students</span></article>
                    <article><strong><?= $savedCount ?></strong><span>Grade saved</span></article>
                    <article><strong><?= count($rows) - $savedCount ?></strong><span>Grade pending</span></article>
                </div>

                <?php if (!$templateOk): ?>
                    <div class="av-flash warn">Certificate template file is missing. Contact Head Office.</div>
                <?php endif; ?>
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
                        <div class="av-empty">
                            No active Abacus or Vedic Maths students found for this centre.
                        </div>
                    <?php else: ?>
                        <div class="av-row-head">
                            <div>Student</div>
                            <div>Level</div>
                            <div>Grade</div>
                            <div>Score</div>
                            <div>Status</div>
                            <div>Actions</div>
                        </div>
                        <div class="av-list" id="avScroll">
                        <?php foreach ($rows as $r): ?>
                            <div class="av-row" data-search="<?= htmlspecialchars(mb_strtolower($r['name'] . ' ' . $r['reg_id'] . ' ' . $r['course'] . ' ' . $r['stream'])) ?>">
                                <div class="av-stu">
                                    <?php if ($r['photo'] !== ''): ?>
                                        <img class="av-photo" src="<?= htmlspecialchars($r['photo']) ?>" alt="<?= htmlspecialchars($r['name']) ?>">
                                    <?php else: ?>
                                        <div class="av-photo-ph" aria-hidden="true"><?= htmlspecialchars($r['initials']) ?></div>
                                    <?php endif; ?>
                                    <div>
                                        <div class="av-name"><?= htmlspecialchars($r['name']) ?></div>
                                        <div class="av-sub"><?= htmlspecialchars($r['reg_id'] ?: ('#' . $r['id'])) ?> · <?= htmlspecialchars($r['stream']) ?><br><?= htmlspecialchars($r['course']) ?></div>
                                    </div>
                                </div>

                                <div>
                                    <?php if ($r['level'] !== ''): ?>
                                        <span class="av-level" title="From course name"><?= htmlspecialchars($r['level']) ?></span>
                                    <?php else: ?>
                                        <span class="av-level missing" title="Course name must include Level-1…8">No level</span>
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
                                        <span class="av-badge ok">Grade saved</span>
                                    <?php else: ?>
                                        <span class="av-badge wait">Add grade</span>
                                    <?php endif; ?>
                                </div>

                                <div class="av-actions">
                                    <form id="av-<?= (int)$r['id'] ?>" method="post">
                                        <input type="hidden" name="save_abacus_grade" value="1">
                                        <input type="hidden" name="admission_id" value="<?= (int)$r['id'] ?>">
                                        <button type="submit" class="av-btn" <?= $r['level_ok'] ? '' : 'disabled' ?>>Save grade</button>
                                    </form>
                                    <?php if ($r['complete'] && $templateOk): ?>
                                        <a class="av-btn ghost" target="_blank" rel="noopener"
                                           href="generate_abacus_vedic_certificate.php?admission_id=<?= (int)$r['id'] ?>&preview=1">Preview</a>
                                        <a class="av-btn" target="_blank" rel="noopener"
                                           href="generate_abacus_vedic_certificate.php?admission_id=<?= (int)$r['id'] ?>">Download</a>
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
