<?php
/**
 * Gyanam Portal — DLC Ops Panel
 * Unpaid HO shares, pending dispatches, and ATC performance for this DLC region.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['DLC Office']);

$pdo = getDBConnection();
$userName = sanitize(getUserName());
$dlcId = (int)($_SESSION['dlc_id'] ?? 0);

if ($dlcId <= 0) {
    try {
        $s = $pdo->prepare('SELECT dlc_id FROM users WHERE id = ? LIMIT 1');
        $s->execute([(int)($_SESSION['user_id'] ?? 0)]);
        $dlcId = (int)($s->fetchColumn() ?: 0);
        if ($dlcId > 0) {
            $_SESSION['dlc_id'] = $dlcId;
        }
    } catch (Exception $e) {}
}

$dlcName = '';
if ($dlcId > 0) {
    try {
        $s = $pdo->prepare('SELECT name FROM dlc_offices WHERE id = ? LIMIT 1');
        $s->execute([$dlcId]);
        $dlcName = (string)($s->fetchColumn() ?: '');
    } catch (Exception $e) {}
}

$ops = $dlcId > 0
    ? buildDlcOpsSnapshot($pdo, $dlcId)
    : [
        'atcs' => [],
        'unpaid_students' => [],
        'pending_dispatches' => [],
        'legacy_pending' => [],
        'totals' => [
            'atc_count' => 0,
            'active_students' => 0,
            'share_paid' => 0,
            'share_unpaid' => 0,
            'unpaid_ho_amount' => 0.0,
            'pending_shipments' => 0,
            'pending_items' => 0,
            'legacy_sent_to_dlc' => 0,
        ],
    ];

$t = $ops['totals'];
$filterAtc = (int)($_GET['atc_id'] ?? 0);
$tab = strtolower(trim((string)($_GET['tab'] ?? 'overview')));
if (!in_array($tab, ['overview', 'unpaid', 'dispatches', 'atcs'], true)) {
    $tab = 'overview';
}

$unpaidRows = $ops['unpaid_students'];
$dispatchRows = $ops['pending_dispatches'];
$atcRows = $ops['atcs'];
if ($filterAtc > 0) {
    $unpaidRows = array_values(array_filter($unpaidRows, static fn($r) => (int)$r['atc_id'] === $filterAtc));
    $dispatchRows = array_values(array_filter($dispatchRows, static fn($r) => (int)$r['atc_id'] === $filterAtc));
    $atcRows = array_values(array_filter($atcRows, static fn($r) => (int)$r['id'] === $filterAtc));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/../includes/favicon.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ops Panel — DLC | Gyanam India</title>
    <?php include __DIR__ . '/../includes/head_fonts.php'; ?>
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    <style>
        .ops-page { width:100%; max-width:none; }
        .ops-note {
            background:linear-gradient(135deg,#ecfdf5,#f0fdfa); border:1.5px solid #a7f3d0;
            border-radius:12px; padding:.85rem 1.1rem; font-size:.84rem; color:#065f46;
            margin-bottom:1.1rem; line-height:1.5; font-weight:600;
        }
        .ops-kpi {
            display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr));
            gap:.85rem; margin-bottom:1.15rem;
        }
        .ops-kpi article {
            background:#fff; border:1.5px solid #e5e7eb; border-radius:14px;
            padding:1rem 1.1rem; box-shadow:0 2px 8px rgba(0,0,0,.04);
        }
        .ops-kpi span {
            display:block; font-size:.68rem; font-weight:800; letter-spacing:.05em;
            text-transform:uppercase; color:#6b7280;
        }
        .ops-kpi strong { display:block; margin-top:.35rem; font-size:1.4rem; font-weight:800; color:#111827; }
        .ops-kpi strong.warn { color:#c2410c; }
        .ops-kpi strong.ok { color:#059669; }
        .ops-tabs {
            display:flex; flex-wrap:wrap; gap:.45rem; margin-bottom:1rem;
        }
        .ops-tabs a {
            display:inline-flex; align-items:center; height:36px; padding:0 .9rem;
            border-radius:999px; border:1.5px solid #e2e8f0; background:#fff;
            color:#334155; font-weight:800; font-size:.78rem; text-decoration:none;
        }
        .ops-tabs a.active { background:#0f766e; border-color:#0f766e; color:#fff; }
        .ops-toolbar {
            display:flex; flex-wrap:wrap; gap:.65rem; align-items:end;
            margin-bottom:1rem; background:#fff; border:1.5px solid #e5e7eb;
            border-radius:14px; padding:.85rem 1rem;
        }
        .ops-toolbar label { display:block; font-size:.68rem; font-weight:800; color:#64748b; margin-bottom:.25rem; text-transform:uppercase; letter-spacing:.04em; }
        .ops-toolbar select {
            height:38px; min-width:220px; border:1.5px solid #e2e8f0; border-radius:10px;
            padding:0 .7rem; font-weight:700; font-family:inherit;
        }
        .ops-toolbar button, .ops-toolbar a.btn-reset {
            height:38px; padding:0 1rem; border-radius:10px; border:none;
            background:#0f766e; color:#fff; font-weight:800; cursor:pointer; text-decoration:none;
            display:inline-flex; align-items:center;
        }
        .ops-toolbar a.btn-reset { background:#fff; color:#334155; border:1.5px solid #e2e8f0; }
        .ops-card {
            background:#fff; border:1.5px solid #e5e7eb; border-radius:14px;
            overflow:hidden; margin-bottom:1.1rem; box-shadow:0 2px 8px rgba(0,0,0,.04);
        }
        .ops-card-head {
            display:flex; justify-content:space-between; gap:.75rem; flex-wrap:wrap;
            padding:.9rem 1.05rem; border-bottom:1px solid #f1f5f9; background:#f8fafc;
        }
        .ops-card-head h3 { margin:0; font-size:.95rem; font-weight:800; }
        .ops-card-head p { margin:.2rem 0 0; font-size:.76rem; color:#64748b; font-weight:600; }
        .ops-table { width:100%; border-collapse:collapse; font-size:.82rem; }
        .ops-table th {
            text-align:left; font-size:.68rem; letter-spacing:.04em; text-transform:uppercase;
            color:#64748b; padding:.7rem .85rem; background:#f8fafc; border-bottom:1px solid #eef2f7;
        }
        .ops-table td { padding:.7rem .85rem; border-top:1px solid #f1f5f9; vertical-align:middle; }
        .ops-name { font-weight:800; color:#111827; }
        .ops-sub { font-size:.72rem; color:#64748b; font-weight:600; margin-top:.15rem; }
        .ops-badge {
            display:inline-flex; align-items:center; height:24px; padding:0 .55rem;
            border-radius:999px; font-size:.68rem; font-weight:800;
        }
        .ops-badge.warn { background:#ffedd5; color:#9a3412; }
        .ops-badge.ok { background:#d1fae5; color:#065f46; }
        .ops-badge.info { background:#e0f2fe; color:#075985; }
        .ops-empty { padding:1.6rem 1rem; text-align:center; color:#64748b; font-weight:600; }
        .ops-amt { font-weight:800; color:#9a3412; font-variant-numeric:tabular-nums; }
        .ops-link { color:#0f766e; font-weight:800; text-decoration:none; font-size:.78rem; }
        @media (max-width:800px) {
            .ops-table { font-size:.78rem; }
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
                    <h2>Ops Panel</h2>
                    <p><?= htmlspecialchars($dlcName !== '' ? $dlcName : 'DLC Office') ?> — unpaid shares, pending dispatches, ATC performance</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div class="page-content">
            <div class="ops-page">
                <?php if ($dlcId <= 0): ?>
                    <div class="ops-empty">DLC office not linked to this login. Contact Admin.</div>
                <?php else: ?>
                <div class="ops-note">
                    Track what needs attention across your ATCs: HO share still unpaid, material/certificate shipments not finished, and which centres are lagging on share collection.
                </div>

                <div class="ops-kpi">
                    <article><span>ATC Centers</span><strong><?= (int)$t['atc_count'] ?></strong></article>
                    <article><span>Active students</span><strong><?= (int)$t['active_students'] ?></strong></article>
                    <article><span>Share paid</span><strong class="ok"><?= (int)$t['share_paid'] ?></strong></article>
                    <article><span>Share unpaid</span><strong class="warn"><?= (int)$t['share_unpaid'] ?></strong></article>
                    <article><span>Unpaid HO amount</span><strong class="warn">₹<?= number_format((float)$t['unpaid_ho_amount'], 0) ?></strong></article>
                    <article><span>Pending shipments</span><strong class="warn"><?= (int)$t['pending_shipments'] ?></strong></article>
                    <?php if ((int)$t['legacy_sent_to_dlc'] > 0): ?>
                    <article><span>Legacy at DLC</span><strong class="warn"><?= (int)$t['legacy_sent_to_dlc'] ?></strong></article>
                    <?php endif; ?>
                </div>

                <div class="ops-tabs">
                    <?php
                    $qsBase = $filterAtc > 0 ? ['atc_id' => $filterAtc] : [];
                    foreach ([
                        'overview' => 'Overview',
                        'unpaid' => 'Unpaid shares',
                        'dispatches' => 'Pending dispatches',
                        'atcs' => 'ATC performance',
                    ] as $key => $label):
                        $href = 'ops.php?' . http_build_query(array_filter(array_merge($qsBase, ['tab' => $key === 'overview' ? null : $key])));
                    ?>
                        <a class="<?= $tab === $key ? 'active' : '' ?>" href="<?= htmlspecialchars($href) ?>"><?= htmlspecialchars($label) ?></a>
                    <?php endforeach; ?>
                </div>

                <form class="ops-toolbar" method="get" action="ops.php">
                    <?php if ($tab !== 'overview'): ?>
                        <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
                    <?php endif; ?>
                    <div>
                        <label for="atc_id">Filter ATC</label>
                        <select name="atc_id" id="atc_id">
                            <option value="0">All ATCs</option>
                            <?php foreach ($ops['atcs'] as $a): ?>
                                <option value="<?= (int)$a['id'] ?>" <?= $filterAtc === (int)$a['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($a['name'] . (!empty($a['atc_code']) ? ' · ' . $a['atc_code'] : '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit">Apply</button>
                    <a class="btn-reset" href="ops.php<?= $tab !== 'overview' ? ('?tab=' . urlencode($tab)) : '' ?>">Reset</a>
                </form>

                <?php if ($tab === 'overview' || $tab === 'atcs'): ?>
                <div class="ops-card">
                    <div class="ops-card-head">
                        <div>
                            <h3>ATC performance</h3>
                            <p>Share collection and pending shipments per centre</p>
                        </div>
                        <a class="ops-link" href="atc_centers.php">Manage ATCs →</a>
                    </div>
                    <?php if ($atcRows === []): ?>
                        <div class="ops-empty">No ATC centers under this DLC.</div>
                    <?php else: ?>
                    <div style="overflow-x:auto">
                        <table class="ops-table">
                            <thead>
                                <tr>
                                    <th>ATC</th>
                                    <th>Students</th>
                                    <th>Share paid</th>
                                    <th>Unpaid</th>
                                    <th>Unpaid HO ₹</th>
                                    <th>Paid %</th>
                                    <th>Pending ship</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($atcRows as $a): ?>
                                <tr>
                                    <td>
                                        <div class="ops-name"><?= htmlspecialchars($a['name']) ?></div>
                                        <div class="ops-sub"><?= htmlspecialchars(trim(($a['atc_code'] ?: '') . ' · ' . ($a['city'] ?: $a['district'] ?: ''), ' ·')) ?></div>
                                    </td>
                                    <td><?= (int)$a['active_students'] ?></td>
                                    <td><span class="ops-badge ok"><?= (int)$a['share_paid'] ?></span></td>
                                    <td><span class="ops-badge warn"><?= (int)$a['share_unpaid'] ?></span></td>
                                    <td class="ops-amt">₹<?= number_format((float)$a['unpaid_ho_amount'], 0) ?></td>
                                    <td><?= number_format((float)$a['paid_pct'], 1) ?>%</td>
                                    <td>
                                        <?php if ((int)$a['pending_shipments'] > 0): ?>
                                            <span class="ops-badge info"><?= (int)$a['pending_shipments'] ?></span>
                                        <?php else: ?>
                                            <span class="ops-sub">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a class="ops-link" href="ops.php?tab=unpaid&atc_id=<?= (int)$a['id'] ?>">Unpaid</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ($tab === 'overview' || $tab === 'unpaid'): ?>
                <div class="ops-card">
                    <div class="ops-card-head">
                        <div>
                            <h3>Unpaid HO shares</h3>
                            <p>Active students whose ATC has not paid HO share yet (same map as Razorpay + Admin cash)</p>
                        </div>
                        <a class="ops-link" href="share_earnings.php">DLC earnings →</a>
                    </div>
                    <?php if ($unpaidRows === []): ?>
                        <div class="ops-empty">No unpaid HO shares<?= $filterAtc > 0 ? ' for this ATC' : '' ?>.</div>
                    <?php else: ?>
                    <div style="overflow-x:auto">
                        <table class="ops-table">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>ATC</th>
                                    <th>Course</th>
                                    <th>HO share</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($unpaidRows as $u): ?>
                                <tr>
                                    <td>
                                        <div class="ops-name"><?= htmlspecialchars($u['student_name']) ?></div>
                                        <div class="ops-sub"><?= htmlspecialchars($u['reg_id'] !== '' ? $u['reg_id'] : ('#' . $u['admission_id'])) ?></div>
                                    </td>
                                    <td><?= htmlspecialchars($u['atc_name']) ?></td>
                                    <td><?= htmlspecialchars($u['course']) ?></td>
                                    <td class="ops-amt">₹<?= number_format((float)$u['ho_share'], 0) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (count($ops['unpaid_students']) >= 150 && $filterAtc <= 0): ?>
                        <div class="ops-empty" style="padding:.8rem">Showing first 150 unpaid students. Filter by ATC for the full centre list.</div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ($tab === 'overview' || $tab === 'dispatches'): ?>
                <div class="ops-card">
                    <div class="ops-card-head">
                        <div>
                            <h3>Pending material / certificate shipments</h3>
                            <p>HO dispatches to your ATCs that are not fully delivered</p>
                        </div>
                        <a class="ops-link" href="dispatches.php">Legacy dispatches →</a>
                    </div>
                    <?php if ($dispatchRows === []): ?>
                        <div class="ops-empty">No pending material shipments<?= $filterAtc > 0 ? ' for this ATC' : '' ?>.</div>
                    <?php else: ?>
                    <div style="overflow-x:auto">
                        <table class="ops-table">
                            <thead>
                                <tr>
                                    <th>Dispatch</th>
                                    <th>ATC</th>
                                    <th>Date</th>
                                    <th>Status</th>
                                    <th>Items</th>
                                    <th>Tracking</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($dispatchRows as $d): ?>
                                <tr>
                                    <td class="ops-name"><?= htmlspecialchars($d['dispatch_id'] !== '' ? $d['dispatch_id'] : ('#' . $d['id'])) ?></td>
                                    <td><?= htmlspecialchars($d['atc_name']) ?></td>
                                    <td><?= !empty($d['dispatch_date']) ? htmlspecialchars(date('d M Y', strtotime($d['dispatch_date']))) : '—' ?></td>
                                    <td><span class="ops-badge warn"><?= htmlspecialchars($d['status'] ?: 'Pending') ?></span></td>
                                    <td>
                                        <?= (int)$d['item_count'] ?>
                                        <?php if ((int)$d['pending_item_count'] > 0): ?>
                                            <div class="ops-sub"><?= (int)$d['pending_item_count'] ?> line(s) pending</div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= htmlspecialchars($d['tracking_id'] !== '' ? $d['tracking_id'] : '—') ?>
                                        <?php if ($d['postal_service'] !== ''): ?>
                                            <div class="ops-sub"><?= htmlspecialchars($d['postal_service']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if ($ops['legacy_pending'] !== [] && $filterAtc <= 0): ?>
                <div class="ops-card">
                    <div class="ops-card-head">
                        <div>
                            <h3>Legacy courier packets at DLC</h3>
                            <p>Status “Sent to DLC” — forward to ATC from Dispatches</p>
                        </div>
                        <a class="ops-link" href="dispatches.php?status=Sent+to+DLC">Open →</a>
                    </div>
                    <div style="overflow-x:auto">
                        <table class="ops-table">
                            <thead>
                                <tr>
                                    <th>Dispatch no</th>
                                    <th>ATC</th>
                                    <th>Tracking</th>
                                    <th>Received</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($ops['legacy_pending'] as $lp): ?>
                                <tr>
                                    <td class="ops-name"><?= htmlspecialchars((string)($lp['dispatch_no'] ?? '')) ?></td>
                                    <td><?= htmlspecialchars((string)($lp['atc_name'] ?? '—')) ?></td>
                                    <td><?= htmlspecialchars((string)($lp['tracking_number'] ?? '—')) ?></td>
                                    <td><?= !empty($lp['created_at']) ? htmlspecialchars(date('d M Y', strtotime((string)$lp['created_at']))) : '—' ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php endif; ?>
                <?php endif; ?>

                <?php endif; ?>
            </div>
        </div>
    </main>
</div>
<script src="../assets/js/dashboard.js"></script>
</body>
</html>
