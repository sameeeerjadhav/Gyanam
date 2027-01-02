<?php
/**
 * ATC — this centre's expenses.
 * Course costs go in IT, Abacus, or Vedic Maths.
 * Rent, salary, and other shared costs go in Centre.
 * Rows are stored per centre and never mixed with Head Office expenses.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['ATC CENTER']);

$pdo = getDBConnection();
$atcId = (int)($_SESSION['atc_id'] ?? 0);

if (!isSchemaFlagSet('schema_atc_expenses_v2')) {
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS atc_expenses (
            id INT AUTO_INCREMENT PRIMARY KEY,
            atc_id INT NOT NULL,
            stream VARCHAR(32) NOT NULL,
            expense_date DATE NOT NULL,
            title VARCHAR(255) NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            payment_mode VARCHAR(40) NOT NULL DEFAULT 'Cash',
            notes TEXT,
            created_by INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_atc_exp (atc_id, stream, expense_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (Exception $e) {
    error_log('[atc_expenses] ' . $e->getMessage());
}
try {
    $have = [];
    foreach ($pdo->query('SHOW COLUMNS FROM atc_expenses') as $col) {
        $have[(string)$col['Field']] = true;
    }
    foreach ([
        'category' => 'VARCHAR(64) NULL',
        'paid_to' => 'VARCHAR(255) NULL',
        'reference_no' => 'VARCHAR(80) NULL',
    ] as $column => $definition) {
        if (!isset($have[$column])) {
            $pdo->exec("ALTER TABLE atc_expenses ADD COLUMN {$column} {$definition}");
        }
    }
    markSchemaFlag('schema_atc_expenses_v2');
} catch (Exception $e) {
    error_log('[atc_expenses] ' . $e->getMessage());
}
}

$streams = [
    'IT' => ['slug' => 'it', 'color' => '#2563eb', 'soft' => '#eff6ff', 'border' => '#bfdbfe'],
    'Abacus' => ['slug' => 'abacus', 'color' => '#7c3aed', 'soft' => '#f5f3ff', 'border' => '#ddd6fe'],
    'Vedic Maths' => ['slug' => 'vedic', 'color' => '#d97706', 'soft' => '#fffbeb', 'border' => '#fde68a'],
    'Centre' => ['slug' => 'centre', 'color' => '#475569', 'soft' => '#f8fafc', 'border' => '#e2e8f0'],
];
$modes = ['Cash', 'UPI', 'Bank Transfer', 'Cheque'];
$heads = [
    'Salary & Wages',
    'Rent',
    'Electricity',
    'Internet & Phone',
    'Stationery',
    'Printing',
    'Marketing',
    'Travel',
    'Software & Subscriptions',
    'Repairs & Maintenance',
    'Training Material',
    'Professional Fees',
    'Bank Charges',
    'Miscellaneous',
];

$month = trim((string)($_GET['month'] ?? $_POST['month'] ?? date('Y-m')));
if ($month !== 'all' && !preg_match('/^\d{4}-\d{2}$/', $month)) {
    $month = date('Y-m');
}
$streamFilter = trim((string)($_GET['stream'] ?? $_POST['filter_stream'] ?? 'all'));
if ($streamFilter !== 'all' && !isset($streams[$streamFilter])) {
    $streamFilter = 'all';
}
$headFilter = trim((string)($_GET['head'] ?? $_POST['filter_head'] ?? 'all'));
if ($headFilter !== 'all' && !in_array($headFilter, $heads, true)) {
    $headFilter = 'all';
}
$modeFilter = trim((string)($_GET['mode'] ?? $_POST['filter_mode'] ?? 'all'));
if ($modeFilter !== 'all' && !in_array($modeFilter, $modes, true)) {
    $modeFilter = 'all';
}
$search = trim((string)($_GET['q'] ?? $_POST['filter_q'] ?? ''));
if (strlen($search) > 80) {
    $search = substr($search, 0, 80);
}

$expenseReturnUrl = static function (array $extra = []) use ($month, $streamFilter, $headFilter, $modeFilter, $search): string {
    $query = ['month' => $month];
    if ($streamFilter !== 'all') {
        $query['stream'] = $streamFilter;
    }
    if ($headFilter !== 'all') {
        $query['head'] = $headFilter;
    }
    if ($modeFilter !== 'all') {
        $query['mode'] = $modeFilter;
    }
    if ($search !== '') {
        $query['q'] = $search;
    }
    foreach ($extra as $key => $value) {
        if ($value === '' || $value === null) {
            unset($query[$key]);
            continue;
        }
        $query[$key] = $value;
    }
    return 'expenses.php?' . http_build_query($query);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $atcId > 0) {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add') {
        $stream = (string)($_POST['stream'] ?? '');
        $category = trim((string)($_POST['category'] ?? ''));
        $title = trim((string)($_POST['title'] ?? ''));
        $paidTo = trim((string)($_POST['paid_to'] ?? ''));
        $date = trim((string)($_POST['expense_date'] ?? ''));
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $mode = (string)($_POST['payment_mode'] ?? 'Cash');
        $reference = trim((string)($_POST['reference_no'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));
        if (!isset($streams[$stream]) || !in_array($category, $heads, true) || $title === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $amount <= 0) {
            header('Location: ' . $expenseReturnUrl(['err' => '1']));
            exit;
        }
        if (!in_array($mode, $modes, true)) {
            $mode = 'Cash';
        }
        if ($mode !== 'Cash' && $reference === '') {
            header('Location: ' . $expenseReturnUrl(['err' => 'ref']));
            exit;
        }
        $pdo->prepare('INSERT INTO atc_expenses (atc_id, stream, category, expense_date, title, paid_to, amount, payment_mode, reference_no, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $atcId,
                $stream,
                $category,
                $date,
                $title,
                $paidTo !== '' ? $paidTo : null,
                $amount,
                $mode,
                $reference !== '' ? $reference : null,
                $notes !== '' ? $notes : null,
                getUserId(),
            ]);
    } elseif ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        $stream = (string)($_POST['stream'] ?? '');
        $category = trim((string)($_POST['category'] ?? ''));
        $title = trim((string)($_POST['title'] ?? ''));
        $paidTo = trim((string)($_POST['paid_to'] ?? ''));
        $date = trim((string)($_POST['expense_date'] ?? ''));
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $mode = (string)($_POST['payment_mode'] ?? 'Cash');
        $reference = trim((string)($_POST['reference_no'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));
        if ($id <= 0 || !isset($streams[$stream]) || !in_array($category, $heads, true) || $title === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $amount <= 0) {
            header('Location: ' . $expenseReturnUrl(['err' => '1', 'edit' => $id > 0 ? (string)$id : '']));
            exit;
        }
        if (!in_array($mode, $modes, true)) {
            $mode = 'Cash';
        }
        if ($mode !== 'Cash' && $reference === '') {
            header('Location: ' . $expenseReturnUrl(['err' => 'ref', 'edit' => (string)$id]));
            exit;
        }
        $pdo->prepare('UPDATE atc_expenses SET stream = ?, category = ?, expense_date = ?, title = ?, paid_to = ?, amount = ?, payment_mode = ?, reference_no = ?, notes = ? WHERE id = ? AND atc_id = ?')
            ->execute([
                $stream,
                $category,
                $date,
                $title,
                $paidTo !== '' ? $paidTo : null,
                $amount,
                $mode,
                $reference !== '' ? $reference : null,
                $notes !== '' ? $notes : null,
                $id,
                $atcId,
            ]);
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stream = (string)($_POST['stream'] ?? '');
        if ($id > 0 && isset($streams[$stream])) {
            $pdo->prepare('DELETE FROM atc_expenses WHERE id = ? AND atc_id = ? AND stream = ?')->execute([$id, $atcId, $stream]);
        }
    }

    header('Location: ' . $expenseReturnUrl());
    exit;
}

$streamTotals = [];
foreach ($streams as $name => $meta) {
    $streamTotals[$name] = ['count' => 0, 'sum' => 0.0];
}
$rows = [];
$filteredCount = 0;
$filteredSum = 0.0;
$pager = paginationMeta(0, paginationParams(20, 100, 'page'));
$loadError = $atcId <= 0 ? 'This login is not linked to an ATC centre.' : '';
if ($atcId > 0) {
    try {
        $monthSql = '';
        $monthParams = [];
        if ($month !== 'all') {
            $monthStart = $month . '-01';
            $monthEnd = date('Y-m-d', strtotime($monthStart . ' +1 month'));
            $monthSql = ' AND expense_date >= ? AND expense_date < ?';
            $monthParams = [$monthStart, $monthEnd];
        }
        $totSt = $pdo->prepare("SELECT stream, COUNT(*), COALESCE(SUM(amount), 0) FROM atc_expenses WHERE atc_id = ? {$monthSql} GROUP BY stream");
        $totSt->execute(array_merge([$atcId], $monthParams));
        foreach ($totSt->fetchAll(PDO::FETCH_NUM) as $totRow) {
            $streamName = (string)$totRow[0];
            if (isset($streamTotals[$streamName])) {
                $streamTotals[$streamName] = ['count' => (int)$totRow[1], 'sum' => (float)$totRow[2]];
            }
        }

        $where = 'atc_id = ?' . $monthSql;
        $params = array_merge([$atcId], $monthParams);
        if ($streamFilter !== 'all') {
            $where .= ' AND stream = ?';
            $params[] = $streamFilter;
        }
        if ($headFilter !== 'all') {
            $where .= ' AND category = ?';
            $params[] = $headFilter;
        }
        if ($modeFilter !== 'all') {
            $where .= ' AND payment_mode = ?';
            $params[] = $modeFilter;
        }
        if ($search !== '') {
            $where .= ' AND (title LIKE ? OR paid_to LIKE ? OR reference_no LIKE ? OR notes LIKE ? OR category LIKE ?)';
            $like = '%' . $search . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }
        $countSt = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(amount), 0) FROM atc_expenses WHERE {$where}");
        $countSt->execute($params);
        $countRow = $countSt->fetch(PDO::FETCH_NUM);
        $filteredCount = (int)(is_array($countRow) ? $countRow[0] : 0);
        $filteredSum = (float)(is_array($countRow) ? $countRow[1] : 0);
        $pager = paginationMeta($filteredCount, paginationParams(20, 100, 'page'));
        $perPage = (int)$pager['per_page'];
        $offset = (int)$pager['offset'];
        $listSt = $pdo->prepare("SELECT * FROM atc_expenses WHERE {$where} ORDER BY expense_date DESC, id DESC LIMIT {$perPage} OFFSET {$offset}");
        $listSt->execute($params);
        $rows = $listSt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('[atc_expenses] ' . $e->getMessage());
        $loadError = 'Expenses could not be loaded. ' . $e->getMessage();
    }
}

if (($_GET['export'] ?? '') === 'csv' && $loadError === '' && isset($where, $params)) {
    $exportSt = $pdo->prepare("SELECT expense_date, stream, category, title, paid_to, payment_mode, reference_no, notes, amount FROM atc_expenses WHERE {$where} ORDER BY expense_date DESC, id DESC LIMIT 10000");
    $exportSt->execute($params);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="atc-expenses-' . $month . '.csv"');
    header('Cache-Control: no-store');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date', 'Stream', 'Head', 'Particular', 'Paid to', 'Payment mode', 'Reference', 'Note', 'Amount']);
    while ($csvRow = $exportSt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($out, [
            substr((string)$csvRow['expense_date'], 0, 10),
            (string)$csvRow['stream'],
            (string)($csvRow['category'] ?? ''),
            (string)$csvRow['title'],
            (string)($csvRow['paid_to'] ?? ''),
            (string)($csvRow['payment_mode'] ?? ''),
            (string)($csvRow['reference_no'] ?? ''),
            (string)($csvRow['notes'] ?? ''),
            number_format((float)$csvRow['amount'], 2, '.', ''),
        ]);
    }
    fclose($out);
    exit;
}

$editRow = null;
$editId = (int)($_GET['edit'] ?? 0);
if ($editId > 0 && $atcId > 0) {
    try {
        $editSt = $pdo->prepare('SELECT * FROM atc_expenses WHERE id = ? AND atc_id = ?');
        $editSt->execute([$editId, $atcId]);
        $found = $editSt->fetch(PDO::FETCH_ASSOC);
        if (is_array($found) && isset($streams[(string)($found['stream'] ?? '')])) {
            $editRow = $found;
        }
    } catch (Throwable $e) {
        $editRow = null;
    }
}

if (!function_exists('exMoney')) {
    function exMoney(float $amount): string
    {
        $whole = abs($amount - round($amount)) < 0.001;
        $text = $whole ? number_format($amount, 0) : number_format($amount, 2);
        return '<span class="ex-rs">&#8377;</span>' . $text;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Expenses — ATC | Gyanam India</title>
    <?php include __DIR__ . '/../includes/head_fonts.php'; ?>
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <style>
        .ex-rs { font-family: "Segoe UI", "Nirmala UI", Arial, sans-serif !important; font-weight: 700; }
        .ex-err { background:#fef2f2; color:#991b1b; border:1px solid #fecaca; border-radius:10px; padding:.7rem 1rem; font-weight:700; margin-bottom:1rem }
        .ex-chips { display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:.75rem; margin-bottom:1rem }
        .ex-chip { display:flex; justify-content:space-between; align-items:center; gap:.5rem; text-decoration:none; background:#fff; border:1px solid #e6eaf3; border-radius:14px; padding:.8rem .95rem; box-shadow:0 1px 2px rgba(15,23,42,.04) }
        .ex-chip.is-on { border-color:var(--ex, #2563eb); box-shadow:0 0 0 3px color-mix(in srgb, var(--ex, #2563eb) 16%, transparent) }
        .ex-chip b { display:block; font-size:.78rem; font-weight:800; color:var(--ex, #111827) }
        .ex-chip span { font-size:.68rem; font-weight:700; color:#64748b }
        .ex-chip strong { font-size:1.05rem; font-weight:800; color:#111827; font-variant-numeric:tabular-nums; white-space:nowrap }
        .ex-tools { display:flex; align-items:flex-end; justify-content:space-between; gap:.75rem; flex-wrap:wrap; background:#fff; border:1px solid #e6eaf3; border-radius:14px; padding:.85rem; margin-bottom:1rem }
        .ex-filters { display:flex; gap:.55rem; flex-wrap:wrap; align-items:flex-end }
        .ex-filters label { display:flex; flex-direction:column; gap:.28rem; font-size:.68rem; font-weight:800; color:#64748b }
        .ex-filters input, .ex-filters select { height:38px; border:1.5px solid #e2e8f0; border-radius:9px; padding:0 .65rem; font-weight:650; color:#111827; background:#fff; min-width:140px }
        .ex-filters input[type="search"] { min-width:180px }
        .ex-add { height:38px; border:none; border-radius:10px; background:#2563eb; color:#fff; font-weight:800; padding:0 1rem; cursor:pointer }
        .ex-add:hover { filter:brightness(.95) }
        .ex-add:disabled { opacity:.45; cursor:not-allowed }
        .ex-panel { background:#fff; border:1px solid #e6eaf3; border-radius:14px; overflow:hidden; box-shadow:0 8px 24px rgba(15,23,42,.04) }
        .ex-panel-head { display:flex; justify-content:space-between; align-items:center; gap:.75rem; padding:.85rem 1rem; border-bottom:1px solid #eef2f7 }
        .ex-panel-head h3 { margin:0; font-size:.95rem; font-weight:800 }
        .ex-panel-head span { font-size:.78rem; font-weight:700; color:#64748b }
        .ex-panel-meta { display:flex; align-items:center; gap:.85rem; }
        .ex-export { font-size:.78rem; font-weight:800; color:#1d4ed8; text-decoration:none; white-space:nowrap; }
        .ex-export:hover { text-decoration:underline; }
        .ex-pill { display:inline-flex; align-items:center; padding:.15rem .5rem; border-radius:999px; font-size:.68rem; font-weight:800; background:var(--ex-soft, #f8fafc); color:var(--ex, #111827) }
        .ex-form { display:grid; grid-template-columns:1fr 1fr; gap:.7rem .75rem }
        .ex-field { display:flex; flex-direction:column; gap:.28rem; min-width:0 }
        .ex-cap { font-size:.68rem; font-weight:700; color:#64748b }
        .ex-span { grid-column:1 / -1 }
        .ex-table { width:100%; border-collapse:collapse; font-size:.8rem }
        .ex-table th { text-align:left; font-size:.66rem; letter-spacing:.04em; text-transform:uppercase; color:#64748b; padding:.65rem .85rem; background:#f8fafc }
        .ex-table td { padding:.7rem .85rem; border-top:1px solid #f1f5f9; vertical-align:middle }
        .ex-table .num { text-align:right; font-weight:800; white-space:nowrap; font-variant-numeric:tabular-nums }
        .ex-title { font-weight:800; color:#111827 }
        .ex-note { color:#64748b; font-size:.72rem; font-weight:600; margin-top:.12rem }
        .ex-actions { display:flex; justify-content:flex-end; gap:.1rem; white-space:nowrap }
        .ex-edit, .ex-del { border:none; background:transparent; border-radius:7px; font-weight:800; font-size:.72rem; padding:.3rem .4rem; cursor:pointer }
        .ex-edit { color:#1d4ed8 }
        .ex-edit:hover { background:#eff6ff }
        .ex-del { color:#b91c1c }
        .ex-del:hover { background:#fef2f2 }
        .ex-empty { margin:1rem; padding:1.1rem .5rem; text-align:center; color:#94a3b8; font-weight:700; font-size:.84rem; border:1px dashed #e2e8f0; border-radius:10px; background:#fafbfc }
        .ex-panel .pager { margin:.75rem .9rem .9rem }
        .ex-form input, .ex-form select, .ex-filters select { height:38px; border:1.5px solid #e2e8f0; border-radius:9px; padding:0 .65rem; font-weight:600; width:100%; box-sizing:border-box; background-color:#fff; color:#111827 }
        .ex-form select, .ex-filters select { appearance:none; background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath fill='none' stroke='%2364748b' stroke-width='1.6' stroke-linecap='round' d='M1 1.5 6 6.5 11 1.5'/%3E%3C/svg%3E"); background-repeat:no-repeat; background-position:right .7rem center; padding-right:1.8rem }
        .ex-form input:focus, .ex-form select:focus, .ex-filters input:focus, .ex-filters select:focus { outline:none; border-color:#a5b4fc; box-shadow:0 0 0 3px rgba(99,102,241,.12) }
        .ex-amt { display:flex; align-items:center; height:38px; border:1.5px solid #e2e8f0; border-radius:9px; background:#fff; overflow:hidden }
        .ex-amt:focus-within { border-color:#a5b4fc; box-shadow:0 0 0 3px rgba(99,102,241,.12) }
        .ex-amt .ex-rs { padding-left:.65rem; color:#64748b }
        .ex-amt input { border:none; height:100%; border-radius:0; box-shadow:none; padding-left:.35rem }
        .ex-amt input:focus { box-shadow:none }
        .ex-save { height:38px; border:none; border-radius:10px; background:#2563eb; color:#fff; font-weight:800; padding:0 1rem; cursor:pointer }
        .ex-cancel { height:38px; border:1.5px solid #e2e8f0; border-radius:10px; background:#fff; color:#334155; font-weight:800; padding:0 .9rem; cursor:pointer }
        .ex-cancel.is-on { border-color:#2563eb; color:#1d4ed8; background:#eff6ff }
        #exModal .modal-card { max-width:680px }
        @media (max-width:640px) { .ex-chips, .ex-form { grid-template-columns:1fr } }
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
                    <h2>Expenses</h2>
                    <p>This centre only. Course costs in IT, Abacus, and Vedic Maths. Shared costs in Centre.</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>
        <div class="page-content">
            <?php
                $monthGrand = 0.0;
                foreach ($streamTotals as $tot) {
                    $monthGrand += (float)$tot['sum'];
                }
                $keep = ['month' => $month];
                if ($headFilter !== 'all') {
                    $keep['head'] = $headFilter;
                }
                if ($modeFilter !== 'all') {
                    $keep['mode'] = $modeFilter;
                }
                if ($search !== '') {
                    $keep['q'] = $search;
                }
                $chipHref = static function (string $stream) use ($keep): string {
                    $query = $keep;
                    if ($stream !== 'all') {
                        $query['stream'] = $stream;
                    }
                    return 'expenses.php?' . http_build_query($query);
                };
            ?>
            <?php if ($loadError !== ''): ?>
                <div class="ex-err"><?= htmlspecialchars($loadError) ?></div>
            <?php endif; ?>
            <?php if (($_GET['err'] ?? '') === 'ref'): ?>
                <div class="ex-err">Enter the UTR or cheque number. Cash can be saved without one.</div>
            <?php elseif (isset($_GET['err'])): ?>
                <div class="ex-err">Choose a stream and an expense head, then enter the particular, date, and an amount greater than zero.</div>
            <?php endif; ?>

            <div class="ex-chips">
                <?php foreach ($streams as $name => $meta): ?>
                    <a class="ex-chip<?= $streamFilter === $name ? ' is-on' : '' ?>" style="--ex:<?= $meta['color'] ?>;--ex-soft:<?= $meta['soft'] ?>" href="<?= htmlspecialchars($chipHref($name)) ?>">
                        <div>
                            <b><?= htmlspecialchars($name) ?></b>
                            <span><?= (int)$streamTotals[$name]['count'] ?> expense<?= (int)$streamTotals[$name]['count'] === 1 ? '' : 's' ?></span>
                        </div>
                        <strong><?= exMoney((float)$streamTotals[$name]['sum']) ?></strong>
                    </a>
                <?php endforeach; ?>
                <a class="ex-chip<?= $streamFilter === 'all' ? ' is-on' : '' ?>" style="--ex:#111827" href="<?= htmlspecialchars($chipHref('all')) ?>">
                    <div>
                        <b>All streams</b>
                        <span><?= htmlspecialchars($month === 'all' ? 'All time' : date('F Y', strtotime($month . '-01'))) ?></span>
                    </div>
                    <strong><?= exMoney($monthGrand) ?></strong>
                </a>
            </div>

            <form method="get" class="ex-tools">
                <div class="ex-filters">
                    <label>Month
                        <input type="hidden" name="month" value="<?= htmlspecialchars($month) ?>">
                        <input type="month" value="<?= $month === 'all' ? '' : htmlspecialchars($month) ?>" onchange="if (this.value) { this.previousElementSibling.value = this.value; this.form.submit(); }">
                    </label>
                    <label>Stream
                        <select name="stream" onchange="this.form.submit()">
                            <option value="all">All streams</option>
                            <?php foreach ($streams as $name => $meta): ?>
                                <option value="<?= htmlspecialchars($name) ?>" <?= $streamFilter === $name ? 'selected' : '' ?>><?= htmlspecialchars($name) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Expense head
                        <select name="head" onchange="this.form.submit()">
                            <option value="all">All heads</option>
                            <?php foreach ($heads as $head): ?>
                                <option value="<?= htmlspecialchars($head) ?>" <?= $headFilter === $head ? 'selected' : '' ?>><?= htmlspecialchars($head) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Payment mode
                        <select name="mode" onchange="this.form.submit()">
                            <option value="all">All modes</option>
                            <?php foreach ($modes as $mode): ?>
                                <option value="<?= htmlspecialchars($mode) ?>" <?= $modeFilter === $mode ? 'selected' : '' ?>><?= htmlspecialchars($mode) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Search
                        <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Particular, payee, reference">
                    </label>
                    <button type="submit" class="ex-cancel">Apply</button>
                    <a class="ex-cancel<?= $month === 'all' ? ' is-on' : '' ?>" style="display:inline-flex;align-items:center;text-decoration:none" href="<?= htmlspecialchars($expenseReturnUrl(['month' => 'all'])) ?>">All months</a>
                </div>
                <button type="button" class="ex-add" <?= $atcId <= 0 ? 'disabled' : '' ?> onclick="openExpenseModal(null)">Add expense</button>
            </form>
            <section class="ex-panel">
                <div class="ex-panel-head">
                    <h3>Expenses</h3>
                    <div class="ex-panel-meta">
                        <span><?= (int)$filteredCount ?> record<?= $filteredCount === 1 ? '' : 's' ?> &middot; <?= exMoney($filteredSum) ?></span>
                        <?php if ($loadError === ''): ?>
                            <a class="ex-export" href="<?= htmlspecialchars($expenseReturnUrl(['export' => 'csv'])) ?>">Export CSV</a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($rows === []): ?>
                    <div class="ex-empty">No expenses match these filters.</div>
                <?php else: ?>
                <div style="overflow-x:auto">
                    <table class="ex-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Stream</th>
                                <th>Head</th>
                                <th>Particular</th>
                                <th>Paid to</th>
                                <th>Reference</th>
                                <th>Mode</th>
                                <th class="num">Amount</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $row):
                            $streamName = (string)($row['stream'] ?? '');
                            $meta = $streams[$streamName] ?? ['color' => '#111827', 'soft' => '#f8fafc'];
                        ?>
                            <tr>
                                <td><?= date('d M Y', strtotime((string)$row['expense_date'])) ?></td>
                                <td><span class="ex-pill" style="--ex:<?= $meta['color'] ?>;--ex-soft:<?= $meta['soft'] ?>"><?= htmlspecialchars($streamName) ?></span></td>
                                <td><?= htmlspecialchars((string)($row['category'] ?? '')) !== '' ? htmlspecialchars((string)$row['category']) : '&mdash;' ?></td>
                                <td>
                                    <div class="ex-title"><?= htmlspecialchars((string)$row['title']) ?></div>
                                    <?php if (!empty($row['notes'])): ?>
                                        <div class="ex-note"><?= htmlspecialchars((string)$row['notes']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars((string)($row['paid_to'] ?? '')) !== '' ? htmlspecialchars((string)$row['paid_to']) : '&mdash;' ?></td>
                                <td><?= htmlspecialchars((string)($row['reference_no'] ?? '')) !== '' ? htmlspecialchars((string)$row['reference_no']) : '&mdash;' ?></td>
                                <td><?= htmlspecialchars((string)($row['payment_mode'] ?? '')) ?></td>
                                <td class="num"><?= exMoney((float)$row['amount']) ?></td>
                                <td>
                                    <div class="ex-actions">
                                        <button type="button" class="ex-edit" data-expense="<?= htmlspecialchars(json_encode([
                                            'id' => (int)$row['id'],
                                            'stream' => (string)$row['stream'],
                                            'category' => (string)($row['category'] ?? ''),
                                            'expense_date' => substr((string)$row['expense_date'], 0, 10),
                                            'title' => (string)$row['title'],
                                            'paid_to' => (string)($row['paid_to'] ?? ''),
                                            'amount' => number_format((float)$row['amount'], 2, '.', ''),
                                            'payment_mode' => (string)($row['payment_mode'] ?? 'Cash'),
                                            'reference_no' => (string)($row['reference_no'] ?? ''),
                                            'notes' => (string)($row['notes'] ?? ''),
                                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" onclick="openExpenseModal(JSON.parse(this.getAttribute('data-expense')))">Edit</button>
                                        <form method="post" onsubmit="return confirm('Remove this expense?')">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                            <input type="hidden" name="stream" value="<?= htmlspecialchars($streamName) ?>">
                                            <input type="hidden" name="month" value="<?= htmlspecialchars($month) ?>">
                                            <input type="hidden" name="filter_stream" value="<?= htmlspecialchars($streamFilter) ?>">
                                            <input type="hidden" name="filter_head" value="<?= htmlspecialchars($headFilter) ?>">
                                            <input type="hidden" name="filter_mode" value="<?= htmlspecialchars($modeFilter) ?>">
                                            <input type="hidden" name="filter_q" value="<?= htmlspecialchars($search) ?>">
                                            <button type="submit" class="ex-del">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?= renderPagination($pager, 'expenses') ?>
                <?php endif; ?>
            </section>
        </div>
    </main>
</div>

<div class="modal-overlay<?= (isset($_GET['err']) || $editRow) ? ' active' : '' ?>" id="exModal" data-today="<?= date('Y-m-d') ?>" onclick="if (event.target === this) this.classList.remove('active')">
    <div class="modal-card" role="dialog" aria-labelledby="exModalTitle">
        <div class="modal-header">
            <h3 id="exModalTitle"><?= $editRow ? 'Edit expense' : 'Add expense' ?></h3>
            <button type="button" class="modal-close" onclick="document.getElementById('exModal').classList.remove('active')" aria-label="Close">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>
        <form method="post">
            <div class="modal-body">
                <input type="hidden" name="action" value="<?= $editRow ? 'update' : 'add' ?>">
                <input type="hidden" name="id" value="<?= $editRow ? (int)$editRow['id'] : '' ?>">
                <input type="hidden" name="month" value="<?= htmlspecialchars($month) ?>">
                <input type="hidden" name="filter_stream" value="<?= htmlspecialchars($streamFilter) ?>">
                <input type="hidden" name="filter_head" value="<?= htmlspecialchars($headFilter) ?>">
                <input type="hidden" name="filter_mode" value="<?= htmlspecialchars($modeFilter) ?>">
                <input type="hidden" name="filter_q" value="<?= htmlspecialchars($search) ?>">
                <div class="ex-form">
                    <label class="ex-field">
                        <span class="ex-cap">Stream</span>
                        <select name="stream" required>
                            <option value="" <?= $editRow ? '' : 'selected' ?> disabled>Select stream</option>
                            <?php foreach ($streams as $name => $meta): ?>
                                <option value="<?= htmlspecialchars($name) ?>" <?= $editRow && (string)$editRow['stream'] === $name ? 'selected' : '' ?>><?= htmlspecialchars($name) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="ex-field">
                        <span class="ex-cap">Expense head</span>
                        <select name="category" required>
                            <option value="" <?= $editRow ? '' : 'selected' ?> disabled>Select head</option>
                            <?php foreach ($heads as $head): ?>
                                <option value="<?= htmlspecialchars($head) ?>" <?= $editRow && (string)($editRow['category'] ?? '') === $head ? 'selected' : '' ?>><?= htmlspecialchars($head) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="ex-field">
                        <span class="ex-cap">Date</span>
                        <input type="date" name="expense_date" required value="<?= htmlspecialchars($editRow ? substr((string)$editRow['expense_date'], 0, 10) : date('Y-m-d')) ?>">
                    </label>
                    <label class="ex-field">
                        <span class="ex-cap">Amount</span>
                        <span class="ex-amt">
                            <span class="ex-rs">&#8377;</span>
                            <input type="number" name="amount" required min="0.01" step="0.01" placeholder="0.00" inputmode="decimal" value="<?= $editRow ? htmlspecialchars(number_format((float)$editRow['amount'], 2, '.', '')) : '' ?>">
                        </span>
                    </label>
                    <label class="ex-field ex-span">
                        <span class="ex-cap">Particular</span>
                        <input type="text" name="title" required maxlength="255" placeholder="Short description of this expense" value="<?= htmlspecialchars((string)($editRow['title'] ?? '')) ?>">
                    </label>
                    <label class="ex-field">
                        <span class="ex-cap">Paid to</span>
                        <input type="text" name="paid_to" maxlength="255" placeholder="Vendor or person" value="<?= htmlspecialchars((string)($editRow['paid_to'] ?? '')) ?>">
                    </label>
                    <label class="ex-field">
                        <span class="ex-cap">Payment mode</span>
                        <select name="payment_mode" onchange="syncExpenseReference(this.form)">
                            <?php foreach ($modes as $mode): ?>
                                <option value="<?= htmlspecialchars($mode) ?>" <?= (($editRow ? (string)($editRow['payment_mode'] ?? 'Cash') : 'Cash') === $mode) ? 'selected' : '' ?>><?= htmlspecialchars($mode) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="ex-field">
                        <span class="ex-cap">Reference</span>
                        <input type="text" name="reference_no" maxlength="80" placeholder="UTR or cheque no." value="<?= htmlspecialchars((string)($editRow['reference_no'] ?? '')) ?>">
                    </label>
                    <label class="ex-field ex-span">
                        <span class="ex-cap">Note</span>
                        <input type="text" name="notes" maxlength="500" placeholder="Optional" value="<?= htmlspecialchars((string)($editRow['notes'] ?? '')) ?>">
                    </label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ex-cancel" onclick="document.getElementById('exModal').classList.remove('active')">Cancel</button>
                <button type="submit" class="ex-save"><?= $editRow ? 'Save changes' : 'Save expense' ?></button>
            </div>
        </form>
    </div>
</div>
<script>
function syncExpenseReference(form) {
    var needs = form.payment_mode.value !== 'Cash';
    form.reference_no.required = needs;
    form.reference_no.placeholder = needs ? 'UTR or cheque no. required' : 'UTR or cheque no.';
}
function openExpenseModal(row) {
    var form = document.querySelector('#exModal form');
    var action = form.querySelector('[name="action"]');
    var idInput = form.querySelector('[name="id"]');
    action.value = row ? 'update' : 'add';
    idInput.value = row ? String(row.id) : '';
    document.getElementById('exModalTitle').textContent = row ? 'Edit expense' : 'Add expense';
    form.querySelector('.ex-save').textContent = row ? 'Save changes' : 'Save expense';
    form.stream.value = row ? (row.stream || '') : '';
    form.category.value = row ? (row.category || '') : '';
    form.expense_date.value = row ? (row.expense_date || '') : (document.getElementById('exModal').getAttribute('data-today') || '');
    form.amount.value = row ? (row.amount || '') : '';
    form.title.value = row ? (row.title || '') : '';
    form.paid_to.value = row ? (row.paid_to || '') : '';
    form.payment_mode.value = row ? (row.payment_mode || 'Cash') : 'Cash';
    form.reference_no.value = row ? (row.reference_no || '') : '';
    form.notes.value = row ? (row.notes || '') : '';
    syncExpenseReference(form);
    document.getElementById('exModal').classList.add('active');
}
syncExpenseReference(document.querySelector('#exModal form'));
</script>
<script src="../assets/js/dashboard.js"></script>
<script src="../assets/js/table-sort.js"></script>
<script>
GyanamTableSort({
    table: 'table.ex-table',
    cols: [
        { index: 0, type: 'date',   dir: 'desc' },
        { index: 1, type: 'text',   dir: 'asc' },
        { index: 2, type: 'text',   dir: 'asc' },
        { index: 3, type: 'text',   dir: 'asc' },
        { index: 4, type: 'text',   dir: 'asc' },
        { index: 6, type: 'text',   dir: 'asc' },
        { index: 7, type: 'number', dir: 'desc' }
    ]
});
</script>
</body>
</html>
