<?php
/**
 * Gyanam Portal — Admin: Exam Results Dashboard
 * Comprehensive view of all students' exam performance across all ATCs.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';
if (file_exists(__DIR__ . '/../includes/exam_integration.php')) {
    require_once __DIR__ . '/../includes/exam_integration.php';
}

requireLogin(['Admin']);

$pdo = getDBConnection();
$userName = sanitize(getUserName());

// Check integration
$integrationReady = function_exists('examIntegrationReady') && examIntegrationReady();

// Fetch results from Exam Portal
$submissions = [];
$stats = ['total' => 0, 'passed' => 0, 'failed' => 0, 'avg' => 0];
$fetchError = null;

if ($integrationReady) {
    $res = fetchAllExamResultsComplete();
    if ($res['success'] && isset($res['data'])) {
        $submissions = $res['data']['submissions'] ?? [];
        $stats = $res['data']['stats'] ?? $stats;
    } else {
        $fetchError = $res['error'] ?? 'Could not fetch exam results.';
    }
}

// Load DLC & ATC lookup maps so results can be filtered & sorted DLC/ATC-wise
$dlcList = [];
$atcList = [];
$dlcById = [];
$atcByCode = [];
$atcByName = [];
try {
    $dlcList = $pdo->query("SELECT id, name FROM dlc_offices WHERE status = 'Active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($dlcList as $d) {
        $dlcById[(int)$d['id']] = trim((string)$d['name']);
    }
} catch (Throwable $e) {}
try {
    $atcList = $pdo->query("SELECT id, name, atc_code, dlc_id FROM atc_centers WHERE status = 'Active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($atcList as $a) {
        $aid = (int)$a['id'];
        $did = (int)($a['dlc_id'] ?? 0);
        $entry = [
            'id'       => $aid,
            'name'     => trim((string)$a['name']),
            'atc_code' => trim((string)($a['atc_code'] ?? '')),
            'dlc_id'   => $did,
            'dlc_name' => $dlcById[$did] ?? '',
        ];
        if ($entry['atc_code'] !== '') {
            $atcByCode[strtolower($entry['atc_code'])] = $entry;
        }
        if ($entry['name'] !== '') {
            $atcByName[strtolower($entry['name'])] = $entry;
        }
    }
} catch (Throwable $e) {}

// Enrich each submission with ATC / DLC metadata
$subMeta = [];
foreach ($submissions as $idx => $sub) {
    $rawCentre = trim((string)($sub['centre_name'] ?? ''));
    $key = strtolower($rawCentre);
    $matched = $atcByCode[$key] ?? ($atcByName[$key] ?? null);
    $subMeta[$idx] = [
        'atc_id'   => $matched ? $matched['id'] : 0,
        'atc_name' => $matched ? $matched['name'] : $rawCentre,
        'atc_code' => $matched ? $matched['atc_code'] : $rawCentre,
        'dlc_id'   => $matched ? $matched['dlc_id'] : 0,
        'dlc_name' => $matched ? $matched['dlc_name'] : '',
    ];
    $submissions[$idx]['_atc_name'] = $subMeta[$idx]['atc_name'];
    $submissions[$idx]['_atc_code'] = $subMeta[$idx]['atc_code'];
    $submissions[$idx]['_dlc_name'] = $subMeta[$idx]['dlc_name'];
}

// Get filters (default to Main exams only)
$filterResult = $_GET['result'] ?? 'all';
$filterSearch = trim($_GET['search'] ?? '');
$initialDlcId = isset($_GET['dlc_id']) && $_GET['dlc_id'] !== '' ? (int)$_GET['dlc_id'] : 0;
$initialAtcId = isset($_GET['atc_id']) && $_GET['atc_id'] !== '' ? (int)$_GET['atc_id'] : 0;
$allowedSorts = ['date_desc', 'date_asc', 'score_desc', 'score_asc', 'student_asc', 'atc_asc', 'dlc_asc'];
$initialSort  = strtolower(trim((string)($_GET['sort'] ?? 'date_desc')));
if (!in_array($initialSort, $allowedSorts, true)) {
    $initialSort = 'date_desc';
}
$initialExamType = strtolower(trim((string)($_GET['exam_type'] ?? 'main')));
if (!in_array($initialExamType, ['main', 'demo', 'all'], true)) {
    $initialExamType = 'main';
}

// Classify Main vs Demo and precompute initial counts so first paint has zero flicker
$typeCounts = ['main' => 0, 'demo' => 0, 'all' => count($submissions)];
$mainStats = ['total' => 0, 'passed' => 0, 'failed' => 0, 'sum' => 0];
$demoStats = ['total' => 0, 'passed' => 0, 'failed' => 0, 'sum' => 0];
$allStats  = ['total' => 0, 'passed' => 0, 'failed' => 0, 'sum' => 0];
$subIsDemo = [];

foreach ($submissions as $idx => $sub) {
    $isDemo = (is_array($sub) && function_exists('examSubmissionIsDemo'))
        ? examSubmissionIsDemo($sub)
        : (stripos((string)($sub['exam_title'] ?? ($sub['exam']['title'] ?? '')), 'demo') !== false);
    $subIsDemo[$idx] = $isDemo;
    $resLow = strtolower((string)($sub['result'] ?? 'fail'));
    $sc = (int)($sub['score'] ?? 0);

    $allStats['total']++;
    $allStats['sum'] += $sc;
    if ($resLow === 'pass') $allStats['passed']++; else $allStats['failed']++;

    if ($isDemo) {
        $typeCounts['demo']++;
        $demoStats['total']++;
        $demoStats['sum'] += $sc;
        if ($resLow === 'pass') $demoStats['passed']++; else $demoStats['failed']++;
    } else {
        $typeCounts['main']++;
        $mainStats['total']++;
        $mainStats['sum'] += $sc;
        if ($resLow === 'pass') $mainStats['passed']++; else $mainStats['failed']++;
    }
}

$activeStatsRaw = $initialExamType === 'demo' ? $demoStats : ($initialExamType === 'all' ? $allStats : $mainStats);
$stats = [
    'total'  => $activeStatsRaw['total'],
    'passed' => $activeStatsRaw['passed'],
    'failed' => $activeStatsRaw['failed'],
    'avg'    => $activeStatsRaw['total'] > 0 ? (int)round($activeStatsRaw['sum'] / $activeStatsRaw['total']) : 0,
];

// Client-side filtering will be done via JS
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Results — Head Office | Gyanam India</title>
        <?php include __DIR__ . '/../includes/head_fonts.php'; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    
    <style>
    :root { --font: 'Sora', sans-serif; --mono: 'JetBrains Mono', monospace; }

    .er-page { padding: 1.75rem 2rem; width: 100%; box-sizing: border-box; }

    /* KPI Row */
    .er-kpi-grid {
        display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 1rem; margin-bottom: 2rem;
    }
    .er-kpi {
        background: #fff; border: 1.5px solid #e5e7eb; border-radius: 16px;
        padding: 1.25rem 1.5rem; display: flex; align-items: center; gap: 1rem;
        transition: all .2s; position: relative; overflow: hidden;
    }
    .er-kpi:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(0,0,0,.06); }
    .er-kpi::before {
        content: ''; position: absolute; top: 0; left: 0; width: 4px; height: 100%;
    }
    .er-kpi.kpi-total::before { background: linear-gradient(180deg, #4361ee, #3730a3); }
    .er-kpi.kpi-pass::before { background: linear-gradient(180deg, #10b981, #059669); }
    .er-kpi.kpi-fail::before { background: linear-gradient(180deg, #f43f5e, #dc2626); }
    .er-kpi.kpi-avg::before { background: linear-gradient(180deg, #f59e0b, #d97706); }

    .er-kpi-icon {
        width: 44px; height: 44px; border-radius: 12px;
        display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .er-kpi-icon svg { width: 22px; height: 22px; stroke-width: 2; }
    .kpi-total .er-kpi-icon { background: #eef1fd; color: #4361ee; }
    .kpi-pass .er-kpi-icon { background: #d1fae5; color: #059669; }
    .kpi-fail .er-kpi-icon { background: #ffe4e6; color: #f43f5e; }
    .kpi-avg .er-kpi-icon { background: #fef3c7; color: #d97706; }
    .er-kpi-icon svg { stroke: currentColor; }

    .er-kpi-label { font-size: .72rem; font-weight: 800; color: #6b7280; text-transform: uppercase; letter-spacing: .05em; }
    .er-kpi-value { font-size: 1.75rem; font-weight: 800; line-height: 1; color: #111827; margin-top: .2rem; }

    /* Filter Bar */
    .er-filter-bar {
        display: flex; align-items: flex-end; gap: .65rem; flex-wrap: wrap;
        margin-bottom: 1.5rem; padding: 1rem 1.25rem;
        background: #fff; border: 1.5px solid #e5e7eb; border-radius: 14px;
    }
    .er-filter-bar label { font-size: .75rem; font-weight: 700; color: #374151; white-space: nowrap; }
    .er-filter-bar select, .er-filter-bar input[type="text"] {
        height: 38px; box-sizing: border-box;
        padding: 0 .75rem; border: 1.5px solid #e5e7eb; border-radius: 10px;
        font-size: .82rem; font-family: var(--font); font-weight: 500; color: #1f2937;
        background: #fff; transition: border .2s;
    }
    .er-filter-bar select:focus, .er-filter-bar input:focus {
        outline: none; border-color: #4361ee; box-shadow: 0 0 0 3px rgba(67,97,238,.1);
    }
    .er-filter-bar input[type="text"] { width: 100%; min-width: 0; }
    .er-filter-bar select { min-width: 150px; max-width: 220px; }
    .er-filter-field { display: flex; flex-direction: column; gap: .28rem; }
    .er-filter-field label { font-size: .66rem; font-weight: 800; color: #6b7280; text-transform: uppercase; letter-spacing: .04em; line-height: 1; }
    .er-filter-search-wrap { position: relative; display: flex; align-items: center; width: 100%; height: 38px; }
    .er-filter-search-wrap .er-inline-icon { position: absolute; left: .72rem; color: #6b7280; pointer-events: none; }
    .er-filter-search-wrap input[type="text"] { width: 100%; height: 38px; padding-left: 2.15rem; }
    .er-clear-btn {
        height: 38px; box-sizing: border-box; display: inline-flex; align-items: center;
        padding: 0 .95rem; border-radius: 10px; border: 1.5px solid #e5e7eb;
        background: #f8fafc; color: #475569; font-size: .8rem; font-weight: 700;
        cursor: pointer; font-family: var(--font); transition: all .15s; white-space: nowrap;
    }
    .er-clear-btn:hover { background: #e2e8f0; color: #0f172a; }
    .er-filter-bar-actions { display: flex; align-items: flex-end; gap: .5rem; }
    .er-centre-name { font-size: .78rem; font-weight: 700; color: #1f2937; line-height: 1.3; }
    .er-centre-meta { display: flex; align-items: center; gap: .35rem; flex-wrap: wrap; margin-top: .2rem; }
    .er-centre-dlc { font-size: .68rem; font-weight: 600; color: #64748b; }
    .er-duration { white-space: nowrap; font-variant-numeric: tabular-nums; }
    .er-filter-spacer { flex: 1; }
    .er-export-btn {
        height: 38px; box-sizing: border-box;
        display: inline-flex; align-items: center; gap: .4rem;
        padding: 0 1rem; border-radius: 10px; border: 1.5px solid #e5e7eb;
        background: #fff; color: #374151; font-size: .8rem; font-weight: 700;
        cursor: pointer; font-family: var(--font); transition: all .2s; white-space: nowrap;
    }
    .er-export-btn:hover { background: #f9fafb; border-color: #a5b4fc; }
    .er-export-btn svg { width: 14px; height: 14px; }

    /* Pagination */
    .er-pagination {
        display: flex; align-items: center; justify-content: space-between;
        gap: .75rem; flex-wrap: wrap;
        padding: .85rem 1.1rem; border-top: 1px solid #e5e7eb; background: #fafbfc;
    }
    .er-pg-info { font-size: .78rem; font-weight: 600; color: #64748b; }
    .er-pg-right { display: flex; align-items: center; gap: .6rem; flex-wrap: wrap; }
    .er-pg-size { display: inline-flex; align-items: center; gap: .4rem; font-size: .76rem; font-weight: 600; color: #64748b; }
    .er-pg-size select {
        height: 32px; padding: 0 .5rem; border: 1.5px solid #e5e7eb; border-radius: 8px;
        background: #fff; color: #1f2937; font-family: var(--font); font-size: .76rem; font-weight: 700;
    }
    .er-pg-btns { display: inline-flex; align-items: center; gap: .28rem; }
    .er-pg-btn {
        min-width: 32px; height: 32px; padding: 0 .55rem; border-radius: 8px;
        border: 1.5px solid #e5e7eb; background: #fff; color: #374151;
        font-family: var(--font); font-size: .76rem; font-weight: 700;
        cursor: pointer; transition: all .15s;
    }
    .er-pg-btn:hover:not(:disabled) { border-color: #a5b4fc; background: #eef2ff; color: #3730a3; }
    .er-pg-btn.active { background: linear-gradient(135deg, #4361ee, #3730a3); border-color: #3730a3; color: #fff; }
    .er-pg-btn:disabled { opacity: .45; cursor: not-allowed; }
    .er-pg-ellipsis { padding: 0 .25rem; color: #94a3b8; font-size: .78rem; font-weight: 700; }

    /* Status & exam-type tabs */
    .er-tabs-row { display: flex; align-items: center; justify-content: space-between; gap: .75rem; margin-bottom: 1.5rem; flex-wrap: wrap; }
    .er-tabs { display: flex; gap: .5rem; flex-wrap: wrap; align-items: center; }
    .er-type-tabs { display: inline-flex; gap: .3rem; padding: .28rem; background: #f1f5f9; border: 1.5px solid #e2e8f0; border-radius: 12px; }
    .er-type-tab {
        padding: .42rem .9rem; border-radius: 9px; border: none;
        background: transparent; color: #475569; font-size: .8rem; font-weight: 700;
        cursor: pointer; font-family: var(--font); transition: all .15s;
        display: inline-flex; align-items: center; gap: .38rem; white-space: nowrap;
    }
    .er-type-tab:hover { color: #1e293b; background: rgba(255,255,255,.6); }
    .er-type-tab.active { background: #0f172a; color: #fff; box-shadow: 0 2px 8px rgba(15,23,42,.18); }
    .er-type-tab .er-tab-count { padding: .1rem .45rem; border-radius: 999px; font-size: .68rem; font-weight: 800; }
    .er-type-tab.active .er-tab-count { background: rgba(255,255,255,.22); color: #fff; }
    .er-type-tab:not(.active) .er-tab-count { background: #e2e8f0; color: #475569; }
    .er-exam-pill {
        display: inline-flex; align-items: center; padding: .12rem .42rem; margin-left: .35rem;
        border-radius: 5px; font-size: .62rem; font-weight: 800; letter-spacing: .04em;
        text-transform: uppercase; vertical-align: middle;
    }
    .er-exam-pill.main { background: #eef2ff; color: #3730a3; border: 1px solid #c7d2fe; }
    .er-exam-pill.demo { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
    .er-tab {
        padding: .55rem 1.1rem; border-radius: 10px; border: 1.5px solid #e5e7eb;
        background: #fff; color: #374151; font-size: .82rem; font-weight: 700;
        cursor: pointer; font-family: var(--font); transition: all .15s;
        display: flex; align-items: center; gap: .4rem;
    }
    .er-tab:hover { border-color: #a5b4fc; background: #eef2ff; }
    .er-tab.active { background: linear-gradient(135deg,#4361ee,#3730a3); border-color: #3730a3; color: #fff; box-shadow: 0 2px 8px rgba(67,97,238,.2); }
    .er-tab-count { padding: .15rem .5rem; border-radius: 999px; font-size: .7rem; font-weight: 800; }
    .er-tab.active .er-tab-count { background: rgba(255,255,255,.2); }
    .er-tab:not(.active) .er-tab-count { background: #e5e7eb; color: #6b7280; }

    /* Results Table */
    .er-table-wrap {
        background: #fff; border: 1.5px solid #e5e7eb; border-radius: 14px;
        overflow: hidden;
    }
    .er-table {
        width: 100%; border-collapse: collapse; font-size: .84rem;
    }
    .er-table thead { background: linear-gradient(135deg, #f8fafc, #f1f5f9); }
    .er-table th {
        padding: .85rem 1rem; text-align: left; font-size: .72rem; font-weight: 800;
        color: #6b7280; text-transform: uppercase; letter-spacing: .05em;
        border-bottom: 1.5px solid #e5e7eb;
    }
    .er-table td {
        padding: .75rem 1rem; border-bottom: 1px solid #f3f4f6;
        color: #374151; vertical-align: middle;
    }
    .er-table tbody tr { transition: background .15s; }
    .er-table tbody tr:hover { background: #f9fafb; }
    .er-table tbody tr:last-child td { border-bottom: 0; }

    .er-student-name { font-weight: 700; color: #1f2937; }
    .er-student-id { font-size: .72rem; color: #9ca3af; font-family: var(--mono); }
    .er-centre { font-size: .75rem; font-weight: 700; padding: .2rem .55rem; border-radius: 6px; background: #eef2ff; color: #4361ee; }

    .er-score-bar {
        display: flex; align-items: center; gap: .5rem;
    }
    .er-score-track {
        flex: 1; height: 6px; background: #e5e7eb; border-radius: 999px; overflow: hidden;
        min-width: 60px; max-width: 100px;
    }
    .er-score-fill { height: 100%; border-radius: 999px; transition: width .3s ease; }
    .er-score-fill.high { background: linear-gradient(90deg, #10b981, #059669); }
    .er-score-fill.mid { background: linear-gradient(90deg, #f59e0b, #d97706); }
    .er-score-fill.low { background: linear-gradient(90deg, #f43f5e, #dc2626); }
    .er-score-pct { font-weight: 800; font-size: .85rem; min-width: 36px; }

    .er-badge {
        display: inline-flex; align-items: center; gap: .32rem;
        padding: .25rem .7rem; border-radius: 999px; font-size: .72rem; font-weight: 800;
        text-transform: uppercase; letter-spacing: .04em;
    }
    .er-badge::before { content: ''; width: 6px; height: 6px; border-radius: 50%; flex-shrink: 0; }
    .er-badge.pass { background: #d1fae5; color: #065f46; }
    .er-badge.pass::before { background: #10b981; }
    .er-badge.fail { background: #fee2e2; color: #991b1b; }
    .er-badge.fail::before { background: #ef4444; }
    .er-inline-icon { width: 14px; height: 14px; flex-shrink: 0; }

    .er-date { font-size: .78rem; color: #6b7280; }

    .er-detail-btn {
        padding: .35rem .7rem; border-radius: 8px; border: 1.5px solid #e5e7eb;
        background: #fff; color: #374151; font-size: .75rem; font-weight: 700;
        cursor: pointer; font-family: var(--font); transition: all .15s; white-space: nowrap;
    }
    .er-detail-btn:hover { border-color: #4361ee; color: #4361ee; background: #eef2ff; }

    /* Empty / Not configured */
    .er-empty {
        text-align: center; padding: 4rem 2rem;
        background: #fff; border: 1.5px solid #e5e7eb; border-radius: 14px;
    }
    .er-empty svg { width: 48px; height: 48px; stroke: #d1d5db; display: block; margin: 0 auto 1rem; }
    .er-empty h4 { font-size: 1.1rem; font-weight: 700; color: #374151; margin-bottom: .5rem; }
    .er-empty p { font-size: .875rem; color: #6b7280; max-width: 500px; margin: 0 auto; line-height: 1.6; }

    /* Detail Modal */
    .er-modal-overlay {
        display: none; position: fixed; inset: 0; background: rgba(0,0,0,.5);
        z-index: 9999; align-items: center; justify-content: center; padding: 1rem;
    }
    .er-modal-overlay.active { display: flex; }
    .er-modal {
        background: #fff; border-radius: 18px; max-width: 600px; width: 100%;
        max-height: 90vh; overflow: hidden; display: flex; flex-direction: column;
        box-shadow: 0 24px 80px rgba(0,0,0,.2);
    }
    .er-modal-header {
        background: linear-gradient(135deg, #4361ee, #3730a3); padding: 1.1rem 1.5rem;
        display: flex; align-items: center; justify-content: space-between;
    }
    .er-modal-header h3 { color: #fff; font-size: .95rem; font-weight: 800; margin: 0; display: flex; align-items: center; gap: .5rem; }
    .er-modal-close {
        background: rgba(255,255,255,.15); border: none; border-radius: 8px;
        color: #fff; padding: .3rem .6rem; cursor: pointer; font-size: .9rem; font-weight: 700;
    }
    .er-modal-close:hover { background: rgba(255,255,255,.25); }
    .er-modal-body { padding: 1.5rem; overflow-y: auto; flex: 1; }

    .er-detail-grid {
        display: grid; grid-template-columns: 1fr 1fr; gap: .75rem 1.5rem;
        margin-bottom: 1.5rem; padding-bottom: 1.25rem; border-bottom: 1px solid #e5e7eb;
    }
    .er-detail-label { font-size: .68rem; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: #9ca3af; margin-bottom: .15rem; }
    .er-detail-value { font-size: .88rem; font-weight: 600; color: #1f2937; }

    .er-answers-title { font-size: .8rem; font-weight: 800; color: #374151; margin-bottom: .75rem; }
    .er-answers-list { display: flex; flex-direction: column; gap: .5rem; }
    .er-answer-item {
        display: flex; align-items: flex-start; gap: .6rem;
        padding: .6rem .85rem; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 10px;
        font-size: .82rem;
    }
    .er-answer-q { font-weight: 600; color: #374151; flex: 1; }
    .er-answer-status { font-size: .7rem; font-weight: 800; padding: .15rem .4rem; border-radius: 4px; }
    .er-answer-status.correct { background: #d1fae5; color: #065f46; }
    .er-answer-status.wrong { background: #fee2e2; color: #991b1b; }

    @media (max-width: 768px) {
        .er-page { padding: 1.25rem; }
        .er-kpi-grid { grid-template-columns: 1fr 1fr; }
        .er-filter-bar { flex-direction: column; align-items: stretch; }
        .er-filter-bar input[type="text"] { min-width: 0; }
        .er-table { font-size: .78rem; }
        .er-table th, .er-table td { padding: .6rem .5rem; }
        .er-detail-grid { grid-template-columns: 1fr; }
    }
    @media (max-width: 480px) {
        .er-kpi-grid { grid-template-columns: 1fr; }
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
                    <h2>Exam Results</h2>
                    <p>All students' examination performance across centres</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div class="er-page">

            <?php if (!$integrationReady): ?>
            <div class="er-empty">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke-width="1.5">
                    <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                    <line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
                </svg>
                <h4>Exam Portal Not Configured</h4>
                <p>The Exam Portal API token needs to be set up. Please check config/db.php for EXAM_API_TOKEN.</p>
            </div>

            <?php else: ?>

            <?php if ($fetchError): ?>
            <div style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:1rem;border-radius:10px;margin-bottom:1.5rem;font-weight:600;font-size:.85rem;display:flex;align-items:center;gap:.5rem;">
                <svg class="er-inline-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <span><?= htmlspecialchars($fetchError) ?></span>
            </div>
            <?php endif; ?>

            <!-- KPI Cards -->
            <div class="er-kpi-grid">
                <div class="er-kpi kpi-total">
                    <div class="er-kpi-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    </div>
                    <div>
                        <div class="er-kpi-label">Total Exams Taken</div>
                        <div class="er-kpi-value" id="kpiTotal"><?= $stats['total'] ?></div>
                    </div>
                </div>
                <div class="er-kpi kpi-pass">
                    <div class="er-kpi-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"><polyline points="20 6 9 17 4 12"/></svg>
                    </div>
                    <div>
                        <div class="er-kpi-label">Passed</div>
                        <div class="er-kpi-value" id="kpiPassed"><?= $stats['passed'] ?></div>
                    </div>
                </div>
                <div class="er-kpi kpi-fail">
                    <div class="er-kpi-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    </div>
                    <div>
                        <div class="er-kpi-label">Failed</div>
                        <div class="er-kpi-value" id="kpiFailed"><?= $stats['failed'] ?></div>
                    </div>
                </div>
                <div class="er-kpi kpi-avg">
                    <div class="er-kpi-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
                    </div>
                    <div>
                        <div class="er-kpi-label">Average Score</div>
                        <div class="er-kpi-value" id="kpiAvg"><?= $stats['avg'] ?>%</div>
                    </div>
                </div>
            </div>

            <!-- Exam Type & Status Tabs -->
            <div class="er-tabs-row">
                <div class="er-type-tabs" role="tablist" aria-label="Exam type filter">
                    <button type="button" class="er-type-tab <?= $initialExamType === 'main' ? 'active' : '' ?>" data-exam-type="main" onclick="filterExamType('main', this)">
                        Main Exams <span class="er-tab-count"><?= $typeCounts['main'] ?></span>
                    </button>
                    <button type="button" class="er-type-tab <?= $initialExamType === 'demo' ? 'active' : '' ?>" data-exam-type="demo" onclick="filterExamType('demo', this)">
                        Demo Exams <span class="er-tab-count"><?= $typeCounts['demo'] ?></span>
                    </button>
                    <button type="button" class="er-type-tab <?= $initialExamType === 'all' ? 'active' : '' ?>" data-exam-type="all" onclick="filterExamType('all', this)">
                        All Exams <span class="er-tab-count"><?= $typeCounts['all'] ?></span>
                    </button>
                </div>
                <div class="er-tabs">
                    <button type="button" class="er-tab active" data-filter="all" onclick="filterResults('all', this)">
                        All <span class="er-tab-count" id="countAll"><?= $stats['total'] ?></span>
                    </button>
                    <button type="button" class="er-tab" data-filter="pass" onclick="filterResults('pass', this)">
                        <svg class="er-inline-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                        Passed <span class="er-tab-count" id="countPass"><?= $stats['passed'] ?></span>
                    </button>
                    <button type="button" class="er-tab" data-filter="fail" onclick="filterResults('fail', this)">
                        <svg class="er-inline-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        Failed <span class="er-tab-count" id="countFail"><?= $stats['failed'] ?></span>
                    </button>
                </div>
            </div>

            <!-- Filter Bar -->
            <div class="er-filter-bar" style="align-items:flex-end">
                <div class="er-filter-field" style="flex:1 1 220px;min-width:200px">
                    <label for="erSearch">Search</label>
                    <div class="er-filter-search-wrap">
                        <svg class="er-inline-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                        <input type="text" id="erSearch" value="<?= htmlspecialchars($filterSearch) ?>" placeholder="Student, ID, exam, ATC, DLC..." oninput="applyFilters()">
                    </div>
                </div>
                <div class="er-filter-field">
                    <label for="erDlcFilter">DLC Office</label>
                    <select id="erDlcFilter" onchange="onDlcFilterChange()">
                        <option value="">All DLCs</option>
                        <?php foreach ($dlcList as $d): ?>
                        <option value="<?= (int)$d['id'] ?>" <?= $initialDlcId === (int)$d['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string)$d['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="er-filter-field">
                    <label for="erAtcFilter">ATC Center</label>
                    <select id="erAtcFilter" onchange="applyFilters()">
                        <option value="">All ATCs</option>
                        <?php foreach ($atcList as $a): ?>
                        <option value="<?= (int)$a['id'] ?>" data-dlc="<?= (int)($a['dlc_id'] ?? 0) ?>" <?= $initialAtcId === (int)$a['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string)$a['name']) ?><?= !empty($a['atc_code']) ? ' (' . htmlspecialchars((string)$a['atc_code']) . ')' : '' ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="er-filter-field">
                    <label for="erSort">Sort By</label>
                    <select id="erSort" onchange="applyFilters()">
                        <option value="date_desc" <?= $initialSort === 'date_desc' ? 'selected' : '' ?>>Date: Newest First</option>
                        <option value="date_asc" <?= $initialSort === 'date_asc' ? 'selected' : '' ?>>Date: Oldest First</option>
                        <option value="score_desc" <?= $initialSort === 'score_desc' ? 'selected' : '' ?>>Score: High to Low</option>
                        <option value="score_asc" <?= $initialSort === 'score_asc' ? 'selected' : '' ?>>Score: Low to High</option>
                        <option value="student_asc" <?= $initialSort === 'student_asc' ? 'selected' : '' ?>>Student: A–Z</option>
                        <option value="atc_asc" <?= $initialSort === 'atc_asc' ? 'selected' : '' ?>>ATC: A–Z</option>
                        <option value="dlc_asc" <?= $initialSort === 'dlc_asc' ? 'selected' : '' ?>>DLC: A–Z</option>
                    </select>
                </div>
                <div class="er-filter-bar-actions">
                    <button type="button" class="er-clear-btn" onclick="resetFilters()">Reset</button>
                    <button type="button" class="er-export-btn" onclick="exportResults()">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        Export CSV
                    </button>
                </div>
            </div>

            <!-- Results Table -->
            <?php if (empty($submissions)): ?>
            <div class="er-empty">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke-width="1.5">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14 2 14 8 20 8"/>
                </svg>
                <h4>No Exam Results Yet</h4>
                <p>Once students take exams via the Exam Portal, their results will appear here automatically.</p>
            </div>
            <?php else: ?>
            <div class="er-table-wrap">
                <table class="er-table" id="resultsTable">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Exam</th>
                            <th>Centre</th>
                            <th>Score</th>
                            <th>Correct</th>
                            <th>Result</th>
                            <th>Duration</th>
                            <th>Date</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody id="resultsBody">
                        <?php foreach ($submissions as $i => $sub): ?>
                        <?php
                            $score = intval($sub['score'] ?? 0);
                            $result = strtolower($sub['result'] ?? 'fail');
                            $scoreClass = $score >= 70 ? 'high' : ($score >= 40 ? 'mid' : 'low');
                            $correct = $sub['correct_answers'] ?? 0;
                            $totalQ = $sub['total_questions'] ?? 0;
                            $duration = abs((int)($sub['duration_taken'] ?? 0));
                            $dMin = intdiv($duration, 60);
                            $dSec = $duration % 60;
                            $submittedRaw = (string)($sub['submitted_at'] ?? '');
                            $submittedTs = $submittedRaw !== '' ? (int)strtotime($submittedRaw) : 0;
                            $submittedAt = $submittedTs > 0 ? date('d M Y, h:i A', $submittedTs) : '—';
                            $studentName = $sub['student_name'] ?? ($sub['student']['name'] ?? 'Unknown');
                            $studentId = $sub['student']['identifier'] ?? '';
                            $centre = $sub['centre_name'] ?? '';
                            $meta = $subMeta[$i] ?? ['atc_id' => 0, 'atc_name' => $centre, 'atc_code' => $centre, 'dlc_id' => 0, 'dlc_name' => ''];
                            $examTitle = $sub['exam_title'] ?? ($sub['exam']['title'] ?? 'Exam');
                            $isDemo = !empty($subIsDemo[$i]);
                            $examType = $isDemo ? 'demo' : 'main';
                            $hideInitially = ($initialExamType !== 'all' && $examType !== $initialExamType)
                                || ($initialDlcId > 0 && $meta['dlc_id'] !== $initialDlcId)
                                || ($initialAtcId > 0 && $meta['atc_id'] !== $initialAtcId);
                        ?>
                        <tr data-result="<?= $result ?>"
                            data-exam-type="<?= $examType ?>"
                            data-score="<?= $score ?>"
                            data-date="<?= $submittedTs ?>"
                            data-student="<?= htmlspecialchars(strtolower((string)$studentName), ENT_QUOTES, 'UTF-8') ?>"
                            data-dlc-id="<?= (int)$meta['dlc_id'] ?>"
                            data-atc-id="<?= (int)$meta['atc_id'] ?>"
                            data-atc-name="<?= htmlspecialchars(strtolower((string)$meta['atc_name']), ENT_QUOTES, 'UTF-8') ?>"
                            data-dlc-name="<?= htmlspecialchars(strtolower((string)$meta['dlc_name']), ENT_QUOTES, 'UTF-8') ?>"
                            data-index="<?= $i ?>"
                            class="er-row"<?= $hideInitially ? ' style="display:none"' : '' ?>>
                            <td>
                                <div class="er-student-name"><?= htmlspecialchars($studentName) ?></div>
                                <div class="er-student-id"><?= htmlspecialchars($studentId) ?></div>
                            </td>
                            <td>
                                <?= htmlspecialchars($examTitle) ?>
                                <span class="er-exam-pill <?= $examType ?>"><?= $isDemo ? 'Demo' : 'Main' ?></span>
                            </td>
                            <td>
                                <?php if ($meta['atc_name'] !== '' && strcasecmp($meta['atc_name'], $centre) !== 0): ?>
                                    <div class="er-centre-name"><?= htmlspecialchars($meta['atc_name']) ?></div>
                                <?php endif; ?>
                                <div class="er-centre-meta">
                                    <span class="er-centre"><?= htmlspecialchars($centre !== '' ? $centre : '—') ?></span>
                                    <?php if ($meta['dlc_name'] !== ''): ?>
                                        <span class="er-centre-dlc"><?= htmlspecialchars($meta['dlc_name']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <div class="er-score-bar">
                                    <span class="er-score-pct"><?= $score ?>%</span>
                                    <div class="er-score-track">
                                        <div class="er-score-fill <?= $scoreClass ?>" style="width:<?= $score ?>%"></div>
                                    </div>
                                </div>
                            </td>
                            <td><?= $correct ?>/<?= $totalQ ?></td>
                            <td><span class="er-badge <?= $result ?>"><?= $result === 'pass' ? 'Pass' : 'Fail' ?></span></td>
                            <td class="er-duration"><?= $dMin ?>m <?= $dSec ?>s</td>
                            <td class="er-date"><?= $submittedAt ?></td>
                            <td>
                                <button class="er-detail-btn" onclick="showDetail(<?= $i ?>)">
                                    View Details
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <tr id="erNoMatchRow" style="display:none">
                            <td colspan="9" style="text-align:center;padding:2.5rem 1rem;color:#6b7280;font-weight:600">
                                No matching exam results for the selected filter.
                            </td>
                        </tr>
                    </tbody>
                </table>
                <div class="er-pagination" id="erPagination">
                    <div class="er-pg-info" id="erPgInfo">Showing 0–0 of 0</div>
                    <div class="er-pg-right">
                        <label class="er-pg-size" for="erPerPage">
                            Rows
                            <select id="erPerPage" onchange="onPerPageChange()">
                                <option value="10">10</option>
                                <option value="20" selected>20</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </select>
                        </label>
                        <div class="er-pg-btns" id="erPgBtns"></div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php endif; ?>
        </div>
    </main>
</div>

<!-- Detail Modal -->
<div class="er-modal-overlay" id="detailModal">
    <div class="er-modal">
        <div class="er-modal-header">
            <h3>
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:18px;height:18px;"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                Exam Result Details
            </h3>
            <button class="er-modal-close" onclick="closeDetail()" aria-label="Close" style="display:inline-flex;align-items:center;justify-content:center;padding:.35rem">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>
        <div class="er-modal-body" id="detailContent">
            <!-- Filled by JS -->
        </div>
    </div>
</div>

<script src="../assets/js/dashboard.js"></script>
<script>
const submissions = <?= json_encode($submissions) ?>;
let currentExamType = <?= json_encode($initialExamType) ?>;
let currentFilter = 'all';
let currentPage = 1;
let perPage = 20;
let lastMatchedRows = [];

function filterExamType(type, btn) {
    currentExamType = type;
    currentPage = 1;
    document.querySelectorAll('.er-type-tab').forEach(t => t.classList.remove('active'));
    if (btn) btn.classList.add('active');
    applyFilters(false);
}

function filterResults(filter, btn) {
    currentFilter = filter;
    currentPage = 1;
    document.querySelectorAll('.er-tab').forEach(t => t.classList.remove('active'));
    if (btn) btn.classList.add('active');
    applyFilters(false);
}

function onPerPageChange() {
    const sel = document.getElementById('erPerPage');
    perPage = Math.max(1, parseInt(sel ? sel.value : '20', 10) || 20);
    currentPage = 1;
    renderPagination();
}

function goToPage(page) {
    const totalPages = Math.max(1, Math.ceil(lastMatchedRows.length / perPage));
    currentPage = Math.max(1, Math.min(totalPages, page));
    renderPagination();
    const wrap = document.querySelector('.er-table-wrap');
    if (wrap) wrap.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function renderPagination() {
    const total = lastMatchedRows.length;
    const totalPages = Math.max(1, Math.ceil(total / perPage));
    if (currentPage > totalPages) currentPage = totalPages;

    const startIdx = total === 0 ? 0 : (currentPage - 1) * perPage;
    const endIdx = Math.min(total, startIdx + perPage);

    document.querySelectorAll('.er-row').forEach(r => { r.style.display = 'none'; });
    for (let i = startIdx; i < endIdx; i++) {
        lastMatchedRows[i].style.display = '';
    }

    const noMatch = document.getElementById('erNoMatchRow');
    const allRowsCount = document.querySelectorAll('.er-row').length;
    if (noMatch) noMatch.style.display = (allRowsCount > 0 && total === 0) ? '' : 'none';

    const infoEl = document.getElementById('erPgInfo');
    if (infoEl) {
        infoEl.textContent = total === 0
            ? 'Showing 0 of 0 results'
            : `Showing ${startIdx + 1}–${endIdx} of ${total} result${total === 1 ? '' : 's'}`;
    }

    const btnsEl = document.getElementById('erPgBtns');
    if (!btnsEl) return;
    if (totalPages <= 1) {
        btnsEl.innerHTML = '';
        return;
    }

    let html = `<button type="button" class="er-pg-btn" ${currentPage <= 1 ? 'disabled' : ''} onclick="goToPage(${currentPage - 1})">Prev</button>`;
    const pages = [];
    for (let p = 1; p <= totalPages; p++) {
        if (p === 1 || p === totalPages || (p >= currentPage - 1 && p <= currentPage + 1)) {
            pages.push(p);
        } else if (pages[pages.length - 1] !== '...') {
            pages.push('...');
        }
    }
    pages.forEach(p => {
        if (p === '...') {
            html += `<span class="er-pg-ellipsis">...</span>`;
        } else {
            html += `<button type="button" class="er-pg-btn ${p === currentPage ? 'active' : ''}" onclick="goToPage(${p})">${p}</button>`;
        }
    });
    html += `<button type="button" class="er-pg-btn" ${currentPage >= totalPages ? 'disabled' : ''} onclick="goToPage(${currentPage + 1})">Next</button>`;
    btnsEl.innerHTML = html;
}

function escHtml(v) {
    return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function filterAtcOptionsByDlc(resetIfMismatch) {
    const dlcSel = document.getElementById('erDlcFilter');
    const atcSel = document.getElementById('erAtcFilter');
    if (!dlcSel || !atcSel) return;
    const dlcId = dlcSel.value;
    Array.from(atcSel.options).forEach(opt => {
        if (!opt.value) { opt.hidden = false; opt.style.display = ''; return; }
        const hide = Boolean(dlcId && String(opt.dataset.dlc || '') !== String(dlcId));
        opt.hidden = hide;
        opt.style.display = hide ? 'none' : '';
    });
    if (resetIfMismatch && atcSel.value) {
        const selOpt = atcSel.options[atcSel.selectedIndex];
        if (selOpt && selOpt.hidden) atcSel.value = '';
    }
}

function onDlcFilterChange() {
    filterAtcOptionsByDlc(true);
    applyFilters();
}

function resetFilters() {
    const searchEl = document.getElementById('erSearch');
    const dlcSel = document.getElementById('erDlcFilter');
    const atcSel = document.getElementById('erAtcFilter');
    const sortSel = document.getElementById('erSort');
    if (searchEl) searchEl.value = '';
    if (dlcSel) dlcSel.value = '';
    if (atcSel) atcSel.value = '';
    if (sortSel) sortSel.value = 'date_desc';
    filterAtcOptionsByDlc(false);
    currentFilter = 'all';
    document.querySelectorAll('.er-tab').forEach(t => t.classList.toggle('active', t.dataset.filter === 'all'));
    applyFilters();
}

function applyFilters(resetPage = true) {
    if (resetPage) currentPage = 1;
    const searchEl = document.getElementById('erSearch');
    const dlcSel = document.getElementById('erDlcFilter');
    const atcSel = document.getElementById('erAtcFilter');
    const sortSel = document.getElementById('erSort');
    const tbody = document.getElementById('resultsBody');
    const noMatch = document.getElementById('erNoMatchRow');

    const search = (searchEl ? searchEl.value : '').toLowerCase().trim();
    const dlcId = dlcSel ? dlcSel.value : '';
    const atcId = atcSel ? atcSel.value : '';
    const sortBy = sortSel ? sortSel.value : 'date_desc';

    const rows = Array.from(document.querySelectorAll('.er-row'));
    const cmpStr = (a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' });
    rows.sort((a, b) => {
        if (sortBy === 'date_asc') {
            return (parseInt(a.dataset.date || '0', 10) - parseInt(b.dataset.date || '0', 10));
        }
        if (sortBy === 'score_desc') {
            return (parseInt(b.dataset.score || '0', 10) - parseInt(a.dataset.score || '0', 10))
                || (parseInt(b.dataset.date || '0', 10) - parseInt(a.dataset.date || '0', 10));
        }
        if (sortBy === 'score_asc') {
            return (parseInt(a.dataset.score || '0', 10) - parseInt(b.dataset.score || '0', 10))
                || (parseInt(b.dataset.date || '0', 10) - parseInt(a.dataset.date || '0', 10));
        }
        if (sortBy === 'student_asc') {
            return cmpStr(a.dataset.student || '', b.dataset.student || '');
        }
        if (sortBy === 'atc_asc') {
            return cmpStr(a.dataset.atcName || 'zzzz', b.dataset.atcName || 'zzzz')
                || cmpStr(a.dataset.student || '', b.dataset.student || '');
        }
        if (sortBy === 'dlc_asc') {
            return cmpStr(a.dataset.dlcName || 'zzzz', b.dataset.dlcName || 'zzzz')
                || cmpStr(a.dataset.atcName || 'zzzz', b.dataset.atcName || 'zzzz')
                || cmpStr(a.dataset.student || '', b.dataset.student || '');
        }
        // Default: date_desc
        return (parseInt(b.dataset.date || '0', 10) - parseInt(a.dataset.date || '0', 10));
    });

    if (tbody) {
        rows.forEach(row => tbody.appendChild(row));
        if (noMatch) tbody.appendChild(noMatch);
    }

    let typeTotal = 0, typePass = 0, typeFail = 0, scoreSum = 0;
    const matched = [];
    const typeCounts = { main: 0, demo: 0, all: 0 };

    rows.forEach(row => {
        const result = row.dataset.result;
        const examType = row.dataset.examType || 'main';
        const score = parseInt(row.dataset.score || '0', 10) || 0;
        const text = row.textContent.toLowerCase();

        const matchDlc = (!dlcId || String(row.dataset.dlcId || '') === String(dlcId));
        const matchAtc = (!atcId || String(row.dataset.atcId || '') === String(atcId));
        const matchSearch = (!search || text.includes(search));
        const matchScope = matchDlc && matchAtc && matchSearch;

        if (matchScope) {
            typeCounts.all++;
            if (examType === 'demo') typeCounts.demo++;
            else typeCounts.main++;
        }

        const matchType = (currentExamType === 'all' || examType === currentExamType);
        const matchResult = (currentFilter === 'all' || result === currentFilter);

        if (matchScope && matchType) {
            typeTotal++;
            scoreSum += score;
            if (result === 'pass') typePass++;
            else typeFail++;
        }

        if (matchScope && matchType && matchResult) {
            matched.push(row);
        }
    });

    lastMatchedRows = matched;

    const avg = typeTotal > 0 ? Math.round(scoreSum / typeTotal) : 0;
    const setTxt = (id, v) => { const n = document.getElementById(id); if (n) n.textContent = v; };
    setTxt('kpiTotal', typeTotal);
    setTxt('kpiPassed', typePass);
    setTxt('kpiFailed', typeFail);
    setTxt('kpiAvg', avg + '%');
    setTxt('countAll', typeTotal);
    setTxt('countPass', typePass);
    setTxt('countFail', typeFail);

    document.querySelectorAll('.er-type-tab').forEach(btn => {
        const span = btn.querySelector('.er-tab-count');
        const key = btn.dataset.examType;
        if (span && key && key in typeCounts) span.textContent = typeCounts[key];
    });

    renderPagination();
}

filterAtcOptionsByDlc(false);
applyFilters();

function showDetail(index) {
    const sub = submissions[index];
    if (!sub) return;

    const studentName = sub.student_name || (sub.student ? sub.student.name : 'Unknown');
    const studentId = sub.student ? sub.student.identifier : '';
    const score = parseInt(sub.score || 0);
    const result = (sub.result || 'fail').toLowerCase();
    const duration = Math.abs(parseInt(sub.duration_taken || 0, 10) || 0);
    const dMin = Math.floor(duration / 60);
    const dSec = duration % 60;
    const correct = sub.correct_answers || 0;
    const total = sub.total_questions || 0;
    const examTitle = sub.exam_title || (sub.exam ? sub.exam.title : 'Exam');
    const centre = sub.centre_name || '';
    const atcName = sub._atc_name || centre || '—';
    const dlcName = sub._dlc_name || '—';
    const submittedAt = sub.submitted_at ? new Date(sub.submitted_at).toLocaleDateString('en-IN', {day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'}) : '—';

    let html = `
        <div class="er-detail-grid">
            <div><div class="er-detail-label">Student</div><div class="er-detail-value">${escHtml(studentName)}</div></div>
            <div><div class="er-detail-label">Identifier</div><div class="er-detail-value" style="font-family:var(--mono)">${escHtml(studentId)}</div></div>
            <div><div class="er-detail-label">Exam</div><div class="er-detail-value">${escHtml(examTitle)}</div></div>
            <div><div class="er-detail-label">ATC Center</div><div class="er-detail-value">${escHtml(atcName)}${centre && atcName !== centre ? ' (' + escHtml(centre) + ')' : ''}</div></div>
            <div><div class="er-detail-label">DLC Office</div><div class="er-detail-value">${escHtml(dlcName)}</div></div>
            <div><div class="er-detail-label">Score</div><div class="er-detail-value" style="font-size:1.2rem">${score}% <span class="er-badge ${result}" style="font-size:.65rem;vertical-align:middle;margin-left:.4rem">${result === 'pass' ? 'PASS' : 'FAIL'}</span></div></div>
            <div><div class="er-detail-label">Correct Answers</div><div class="er-detail-value">${correct} / ${total}</div></div>
            <div><div class="er-detail-label">Duration</div><div class="er-detail-value">${dMin}m ${dSec}s</div></div>
            <div><div class="er-detail-label">Submitted</div><div class="er-detail-value">${escHtml(submittedAt)}</div></div>
        </div>
    `;

    // Show answers if available
    const answers = sub.answers || [];
    if (answers.length > 0) {
        html += `<div class="er-answers-title">Question-wise Breakdown (${answers.length} questions)</div>`;
        html += `<div class="er-answers-list">`;
        answers.forEach((a, i) => {
            const isCorrect = a.is_correct || a.selected_option === a.correct_option;
            html += `
                <div class="er-answer-item">
                    <span style="font-weight:800;color:#6b7280;font-size:.75rem;min-width:22px">Q${i+1}</span>
                    <span class="er-answer-q">${a.question_text || 'Question ' + (i+1)}</span>
                    <span class="er-answer-status ${isCorrect ? 'correct' : 'wrong'}">${isCorrect ? 'Correct' : 'Wrong'}</span>
                </div>
            `;
        });
        html += `</div>`;
    }

    document.getElementById('detailContent').innerHTML = html;
    document.getElementById('detailModal').classList.add('active');
}

function closeDetail() {
    document.getElementById('detailModal').classList.remove('active');
}

document.getElementById('detailModal').addEventListener('click', function(e) {
    if (e.target === this) closeDetail();
});

function exportResults() {
    const csvCell = v => '"' + String(v ?? '').replace(/"/g, '""') + '"';
    let csv = 'Student Name,Student ID,Exam,Type,ATC Name,ATC Code,DLC Office,Score (%),Correct,Total,Result,Duration,Date\n';
    lastMatchedRows.forEach(row => {
        const idx = parseInt(row.dataset.index || '-1', 10);
        const s = submissions[idx];
        if (!s) return;
        const name = s.student_name || (s.student ? s.student.name : '');
        const id = s.student ? s.student.identifier : '';
        const exam = s.exam_title || (s.exam ? s.exam.title : '');
        const type = (row.dataset.examType || 'main').toUpperCase();
        const atcName = s._atc_name || s.centre_name || '';
        const atcCode = s._atc_code || s.centre_name || '';
        const dlcName = s._dlc_name || '';
        const durSec = Math.abs(parseInt(s.duration_taken || 0, 10) || 0);
        csv += [
            csvCell(name), csvCell(id), csvCell(exam), csvCell(type),
            csvCell(atcName), csvCell(atcCode), csvCell(dlcName),
            s.score ?? 0, s.correct_answers ?? 0, s.total_questions ?? 0,
            csvCell(s.result ?? ''), durSec, csvCell(s.submitted_at ?? '')
        ].join(',') + '\n';
    });
    const blob = new Blob([csv], {type: 'text/csv'});
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url; a.download = 'exam_results_' + currentExamType + '_' + new Date().toISOString().slice(0,10) + '.csv';
    a.click(); URL.revokeObjectURL(url);
}
</script>
</body>
</html>
