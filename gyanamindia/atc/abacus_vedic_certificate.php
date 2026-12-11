<?php
/**
 * ATC — Generate Abacus / Vedic Maths student certificates
 * Prefills level/grade from Abacus / Vedic Marks (physical centre exam).
 * ATC can still adjust before printing the landscape certificate.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['ATC CENTER']);

$pdo = getDBConnection();
$userName = sanitize(getUserName());
$atcId = (int)($_SESSION['atc_id'] ?? 0);
if ($atcId <= 0) {
    die('Session error: ATC ID not found.');
}

$atcStmt = $pdo->prepare("
    SELECT id, name, atc_code, city, district, taluka, state, center_type
    FROM atc_centers WHERE id = ? LIMIT 1
");
$atcStmt->execute([$atcId]);
$atc = $atcStmt->fetch(PDO::FETCH_ASSOC) ?: [];

// Certificate place is always the ATC city name (not district/state, not editable).
$defaultPlace = trim((string)($atc['city'] ?? ''));

$students = [];
try {
    $st = $pdo->prepare("
        SELECT
            a.id, a.roll_no, a.registration_id,
            a.first_name, a.middle_name, a.last_name, a.gender,
            a.course, a.photo, a.admission_date,
            c.course_type
        FROM admissions a
        LEFT JOIN courses c ON c.course_name = a.course AND c.status = 'Active'
        WHERE a.atc_id = ?
          AND a.status = 'Active'
        ORDER BY a.roll_no ASC, a.id DESC
    ");
    $st->execute([$atcId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as $row) {
        if (!isAbacusOrVedicCourse($row['course_type'] ?? null, $row['course'] ?? null)) {
            continue;
        }
        $students[] = $row;
    }
} catch (Exception $e) {
    $students = [];
}

$grades = abacusVedicCertificateGrades();
$templateOk = abacusVedicStudentCertificateTemplatePath() !== null;
$preselectId = (int)($_GET['admission_id'] ?? 0);

ensureAdmissionAbacusMarksSchema($pdo);
$savedMarksMap = getAdmissionAbacusMarksMap($pdo, array_column($students, 'id'));

$studentOptions = [];
foreach ($students as $s) {
    $name = studentDisplayNameFrom($s);
    $reg = trim((string)($s['registration_id'] ?? ''));
    if ($reg === '') {
        $reg = trim((string)($s['roll_no'] ?? ''));
    }
    $sid = (int)$s['id'];
    $saved = $savedMarksMap[$sid] ?? null;
    $levelGuess = guessAbacusVedicLevelFromCourse($s['course'] ?? '');
    if ($levelGuess !== '') {
        $levelGuess = normalizeAbacusCertificateLevel($levelGuess);
    }
    $studentOptions[] = [
        'id' => $sid,
        'name' => $name,
        'course' => (string)($s['course'] ?? ''),
        'course_type' => (string)($s['course_type'] ?? ''),
        'stream' => abacusVedicStreamLabel($s['course_type'] ?? null, $s['course'] ?? null),
        'level_guess' => $saved['level'] ?? $levelGuess,
        'saved_grade' => $saved['grade'] ?? '',
        'saved_score' => $saved['score'] ?? null,
        'has_saved_marks' => $saved !== null,
        'reg_id' => $reg,
        'roll_no' => (string)($s['roll_no'] ?? ''),
        'gender' => (string)($s['gender'] ?? ''),
        'honorific' => studentCertificateHonorific($s['gender'] ?? null),
        'photo' => !empty($s['photo']) ? '../' . ltrim((string)$s['photo'], '/') : '',
        'admission_date' => !empty($s['admission_date']) ? date('d M Y', strtotime($s['admission_date'])) : '',
    ];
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
        .av-wrap { max-width: 820px; }
        .av-note {
            background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46;
            border-radius: 12px; padding: .9rem 1rem; font-size: .88rem; font-weight: 600;
            margin-bottom: 1.1rem; line-height: 1.45;
        }
        .av-card {
            background: #fff; border: 1.5px solid var(--border-color); border-radius: 16px;
            padding: 1.3rem 1.35rem; box-shadow: 0 2px 10px rgba(15,23,42,.04);
            margin-bottom: 1rem;
        }
        .av-card h3 { margin: 0 0 1rem; font-size: 1.05rem; font-weight: 800; }
        .av-grid {
            display: grid; grid-template-columns: 1fr 1fr; gap: .85rem 1rem;
        }
        .av-grid .full { grid-column: 1 / -1; }
        .av-field label {
            display: block; font-size: .78rem; font-weight: 700; color: #475569; margin-bottom: .3rem;
        }
        .av-field label .req { color: #dc2626; }
        .av-field input, .av-field select {
            width: 100%; height: 42px; border: 1.5px solid #e2e8f0; border-radius: 10px;
            padding: 0 .75rem; font-size: .9rem; background: #fff;
        }
        .av-field input:focus, .av-field select:focus {
            outline: none; border-color: #059669; box-shadow: 0 0 0 3px rgba(5,150,105,.15);
        }
        .av-field input[readonly] { background: #f8fafc; color: #334155; }
        .av-hint { font-size: .75rem; color: #64748b; margin-top: .28rem; font-weight: 500; }
        .av-actions { display: flex; flex-wrap: wrap; gap: .65rem; margin-top: 1.15rem; }
        .av-btn {
            height: 44px; padding: 0 1.15rem; border: none; border-radius: 10px;
            font-weight: 800; font-size: .85rem; cursor: pointer; color: #fff;
            background: linear-gradient(135deg, #059669, #0d9488); text-decoration: none;
            display: inline-flex; align-items: center; justify-content: center;
        }
        .av-btn.ghost {
            background: #fff; color: #334155; border: 1.5px solid #e2e8f0;
        }
        .av-btn:disabled { opacity: .45; cursor: not-allowed; }
        .av-preview {
            display: none; margin-top: 1rem; border: 1px solid #e2e8f0; border-radius: 12px;
            padding: .9rem 1rem; background: #f8fafc;
        }
        .av-preview.on { display: block; }
        .av-preview h4 { margin: 0 0 .55rem; font-size: .9rem; font-weight: 800; color: #0f172a; }
        .av-preview p { margin: .2rem 0; font-size: .86rem; color: #334155; line-height: 1.45; }
        .av-preview .stream { color: #1d4ed8; font-weight: 800; }
        .av-empty { color: #64748b; font-weight: 600; padding: .4rem 0; }
        .av-warn {
            background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c;
            border-radius: 10px; padding: .7rem .9rem; font-size: .84rem; font-weight: 600; margin-bottom: 1rem;
        }
        .grade-key {
            margin-top: .85rem; font-size: .75rem; color: #64748b; font-weight: 600; line-height: 1.4;
        }
        @media (max-width: 640px) {
            .av-grid { grid-template-columns: 1fr; }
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
                    <h2>Abacus / Vedic Certificate</h2>
                    <p>Generate student certificates for Abacus &amp; Vedic Maths</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div class="page-content">
            <div class="av-wrap">
                <div class="av-note">
                    <strong>Grade is entered by ATC only</strong> under
                    <a href="abacus_vedic_marks.php" style="color:#047857;font-weight:800">Exams → Abacus / Vedic Marks</a>
                    (physical centre exam — not the online portal).
                    This page only prints the certificate using the saved level and grade.
                    Print date is always today; place is always your ATC city.
                </div>

                <?php if (!$templateOk): ?>
                    <div class="av-warn">Certificate template file is missing. Contact Head Office.</div>
                <?php endif; ?>

                <div class="av-card">
                    <h3>Student &amp; certificate details</h3>
                    <?php if (empty($studentOptions)): ?>
                        <p class="av-empty">No active Abacus or Vedic Maths students found for this centre.</p>
                    <?php else: ?>
                        <form id="avCertForm" class="av-grid" method="get" action="generate_abacus_vedic_certificate.php" target="_blank">
                            <div class="av-field full">
                                <label for="admission_id">Student <span class="req">*</span></label>
                                <select name="admission_id" id="admission_id" required>
                                    <option value="">— Select student —</option>
                                    <?php foreach ($studentOptions as $opt): ?>
                                        <option
                                            value="<?= (int)$opt['id'] ?>"
                                            data-name="<?= htmlspecialchars($opt['name']) ?>"
                                            data-course="<?= htmlspecialchars($opt['course']) ?>"
                                            data-stream="<?= htmlspecialchars($opt['stream']) ?>"
                                            data-level="<?= htmlspecialchars($opt['has_saved_marks'] ? ($opt['level_guess'] ?? '') : '') ?>"
                                            data-grade="<?= htmlspecialchars($opt['saved_grade']) ?>"
                                            data-has-marks="<?= !empty($opt['has_saved_marks']) ? '1' : '0' ?>"
                                            data-reg="<?= htmlspecialchars($opt['reg_id']) ?>"
                                            data-honorific="<?= htmlspecialchars($opt['honorific']) ?>"
                                            <?= ($preselectId > 0 && $preselectId === (int)$opt['id']) ? 'selected' : '' ?>
                                        >
                                            <?= htmlspecialchars($opt['name'] . ' · ' . $opt['course'] . ($opt['reg_id'] !== '' ? ' · ' . $opt['reg_id'] : '') . (!empty($opt['has_saved_marks']) ? ' · grade saved' : ' · grade pending')) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="av-field">
                                <label for="course_display">Course</label>
                                <input type="text" id="course_display" readonly placeholder="Auto from student">
                            </div>
                            <div class="av-field">
                                <label for="stream_display">Stream on certificate</label>
                                <input type="text" id="stream_display" readonly placeholder="Abacus / Vedic Maths">
                            </div>

                            <div class="av-field">
                                <label for="level_display">Level</label>
                                <input type="text" id="level_display" readonly placeholder="From Abacus / Vedic Marks">
                                <input type="hidden" name="level" id="level" value="">
                                <div class="av-hint">From ATC marks only — change it under Exams → Abacus / Vedic Marks</div>
                            </div>
                            <div class="av-field">
                                <label for="grade_display">Grade</label>
                                <input type="text" id="grade_display" readonly placeholder="From Abacus / Vedic Marks">
                                <input type="hidden" name="grade" id="grade" value="">
                                <div class="grade-key">ATC-only. A++ : 90+ · A+ : 80–89 · A : 66–79 · B : 55–65 · C : 40–54</div>
                            </div>
                            <div class="av-field full" id="marksMissing" style="display:none">
                                <div class="av-warn" style="margin:0">
                                    No grade saved for this student.
                                    Enter level and grade under <a href="abacus_vedic_marks.php" style="color:#991b1b;font-weight:800">Exams → Abacus / Vedic Marks</a> first.
                                </div>
                            </div>

                            <div class="av-field">
                                <label for="atc_display">ATC name</label>
                                <input type="text" id="atc_display" readonly value="<?= htmlspecialchars($atc['name'] ?? '') ?>">
                            </div>
                            <div class="av-field">
                                <label for="place">Place</label>
                                <input type="text" id="place" readonly value="<?= htmlspecialchars($defaultPlace !== '' ? $defaultPlace : '—') ?>">
                                <input type="hidden" name="place" value="<?= htmlspecialchars($defaultPlace) ?>">
                                <div class="av-hint">Always your ATC city. Date of print is always today’s date.</div>
                            </div>

                            <div class="av-actions full">
                                <button type="submit" class="av-btn" id="btnDownload" <?= $templateOk ? '' : 'disabled' ?>>Download PDF</button>
                                <button type="button" class="av-btn ghost" id="btnPreview" <?= $templateOk ? '' : 'disabled' ?>>Preview</button>
                            </div>
                        </form>

                        <div class="av-preview" id="avPreview">
                            <h4>Certificate preview text</h4>
                            <p>This is to certify that</p>
                            <p><strong id="pvName">—</strong></p>
                            <p>
                                has successfully completed <strong id="pvLevel">—</strong> level of
                                <span class="stream" id="pvStream">—</span>
                            </p>
                            <p>training and secured <strong id="pvGrade">—</strong> Grade.</p>
                            <p>Gyanam ATC : <strong id="pvAtc"><?= htmlspecialchars($atc['name'] ?? '') ?></strong></p>
                            <p>Date : <strong><?= htmlspecialchars(date('d/m/Y')) ?></strong>
                                &nbsp;·&nbsp; Place : <strong id="pvPlace"><?= htmlspecialchars($defaultPlace !== '' ? $defaultPlace : '—') ?></strong></p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </main>
</div>
<script src="../assets/js/dashboard.js"></script>
<script>
(function () {
    const form = document.getElementById('avCertForm');
    if (!form) return;

    const studentSel = document.getElementById('admission_id');
    const levelInp = document.getElementById('level');
    const gradeInp = document.getElementById('grade');
    const levelDisp = document.getElementById('level_display');
    const gradeDisp = document.getElementById('grade_display');
    const placeInp = document.getElementById('place');
    const courseDisp = document.getElementById('course_display');
    const streamDisp = document.getElementById('stream_display');
    const preview = document.getElementById('avPreview');
    const marksMissing = document.getElementById('marksMissing');
    const btnDownload = document.getElementById('btnDownload');
    const btnPreview = document.getElementById('btnPreview');
    const templateOk = <?= $templateOk ? 'true' : 'false' ?>;

    function selectedOption() {
        return studentSel.options[studentSel.selectedIndex] || null;
    }

    function setActionsEnabled(ok) {
        if (btnDownload) btnDownload.disabled = !(templateOk && ok);
        if (btnPreview) btnPreview.disabled = !(templateOk && ok);
    }

    function refreshPreview() {
        const opt = selectedOption();
        const hasStudent = opt && opt.value;
        const hasMarks = hasStudent && opt.dataset.hasMarks === '1' && levelInp.value && gradeInp.value;
        let honorific = hasStudent ? (opt.dataset.honorific || 'Miss/Master') : 'Miss/Master';
        if (honorific !== 'Miss' && honorific !== 'Master') honorific = 'Miss/Master';
        const name = hasStudent ? (opt.dataset.name || '') : '';
        document.getElementById('pvName').textContent = hasStudent ? (honorific + ' ' + name) : '—';
        document.getElementById('pvLevel').textContent = levelInp.value.trim() || '—';
        document.getElementById('pvStream').textContent = (hasStudent ? (opt.dataset.stream || 'Abacus') : '—');
        document.getElementById('pvGrade').textContent = gradeInp.value || '—';
        document.getElementById('pvPlace').textContent = (placeInp.value || '').trim() || '—';
        preview.classList.toggle('on', !!hasStudent && !!hasMarks);
        if (marksMissing) {
            marksMissing.style.display = (hasStudent && !hasMarks) ? 'block' : 'none';
        }
        setActionsEnabled(!!hasMarks);
    }

    studentSel.addEventListener('change', function () {
        const opt = selectedOption();
        if (!opt || !opt.value) {
            courseDisp.value = '';
            streamDisp.value = '';
            levelInp.value = '';
            gradeInp.value = '';
            levelDisp.value = '';
            gradeDisp.value = '';
            refreshPreview();
            return;
        }
        courseDisp.value = opt.dataset.course || '';
        streamDisp.value = opt.dataset.stream || '';
        const hasMarks = opt.dataset.hasMarks === '1';
        const level = hasMarks ? (opt.dataset.level || '') : '';
        const grade = hasMarks ? (opt.dataset.grade || '') : '';
        levelInp.value = level;
        gradeInp.value = grade;
        levelDisp.value = level || '';
        gradeDisp.value = grade || '';
        refreshPreview();
    });

    form.addEventListener('submit', function (e) {
        if (!levelInp.value || !gradeInp.value) {
            e.preventDefault();
            alert('Save the student grade under Exams → Abacus / Vedic Marks first.');
        }
    });

    document.getElementById('btnPreview').addEventListener('click', function () {
        if (!levelInp.value || !gradeInp.value) {
            alert('Save the student grade under Exams → Abacus / Vedic Marks first.');
            return;
        }
        if (!form.reportValidity()) return;
        const url = new URL(form.action, window.location.href);
        const data = new FormData(form);
        data.set('preview', '1');
        data.forEach(function (v, k) { url.searchParams.set(k, v); });
        window.open(url.toString(), '_blank', 'noopener');
    });

    if (studentSel.value) {
        studentSel.dispatchEvent(new Event('change'));
    } else {
        setActionsEnabled(false);
        refreshPreview();
    }
})();
</script>
</body>
</html>
