<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';
requireLogin(['Admin']);
$pdo = getDBConnection();
$userName = sanitize(getUserName());
$msg = '';

$maxVideoBytes = 1024 * 1024 * 1024; // 1 GB
$uploadDir = __DIR__ . '/../uploads/training_videos/';
if (!is_dir($uploadDir)) {
    @mkdir($uploadDir, 0755, true);
}

/**
 * Human-readable PHP upload error.
 */
function trainingUploadErrorMessage(int $code, int $maxBytes): string {
    $maxMb = (int)round($maxBytes / 1048576);
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE =>
            "File exceeds server upload limit. Need upload_max_filesize/post_max_size ≥ {$maxMb}MB. Check Hostinger PHP settings / .user.ini.",
        UPLOAD_ERR_PARTIAL => 'Upload was interrupted. Please try again on a stable connection.',
        UPLOAD_ERR_NO_FILE => 'No file was received.',
        UPLOAD_ERR_NO_TMP_DIR => 'Server temp folder missing. Contact hosting support.',
        UPLOAD_ERR_CANT_WRITE => 'Server disk write failed — check Hostinger storage space.',
        UPLOAD_ERR_EXTENSION => 'Upload blocked by a server extension.',
        default => "Upload failed (error code {$code}).",
    };
}

// Oversized POST: PHP empties $_POST/$_FILES when post_max_size is exceeded
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && empty($_POST)
    && empty($_FILES)
    && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
) {
    $clMb = round(((int)$_SERVER['CONTENT_LENGTH']) / 1048576, 1);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'message' => "Upload rejected: request was {$clMb}MB but server post_max_size is too small. Deploy .user.ini (1024M) and wait a few minutes, or use a YouTube link.",
    ]);
    exit;
}

// AJAX upload handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    requireValidCsrf('json');
    // Long-running move for large files (upload_max_filesize itself cannot be raised here)
    @set_time_limit(3600);
    @ini_set('max_execution_time', '3600');

    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add_video') {
            $title = trim($_POST['title'] ?? '');
            $type  = $_POST['video_type'] ?? 'youtube';
            $url   = trim($_POST['video_url'] ?? '');
            $desc  = trim($_POST['description'] ?? '');
            $path  = null;

            if ($type === 'upload') {
                if (!isset($_FILES['video_file'])) {
                    echo json_encode(['success' => false, 'message' => 'No video file received. If the bar hit 100%, the server upload limit is still too low — confirm .user.ini is live.']);
                    exit;
                }
                $ferr = (int)$_FILES['video_file']['error'];
                if ($ferr !== UPLOAD_ERR_OK) {
                    echo json_encode(['success' => false, 'message' => trainingUploadErrorMessage($ferr, $maxVideoBytes)]);
                    exit;
                }
                $size = (int)$_FILES['video_file']['size'];
                if ($size <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Empty file.']);
                    exit;
                }
                if ($size > $maxVideoBytes) {
                    echo json_encode(['success' => false, 'message' => 'File exceeds 1 GB limit. Compress the video or use YouTube.']);
                    exit;
                }
                $ext = strtolower(pathinfo($_FILES['video_file']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['mp4', 'webm', 'mov'], true)) {
                    echo json_encode(['success' => false, 'message' => 'Invalid file type. Use MP4, WebM, or MOV.']);
                    exit;
                }
                $fname = 'vid_' . time() . '_' . mt_rand(1000, 9999) . '.' . $ext;
                $dest  = $uploadDir . $fname;
                if (!move_uploaded_file($_FILES['video_file']['tmp_name'], $dest)) {
                    echo json_encode(['success' => false, 'message' => 'Could not save file. Check uploads/training_videos permissions and disk space.']);
                    exit;
                }
                $path = 'uploads/training_videos/' . $fname;
            }

            if (!$title) {
                echo json_encode(['success' => false, 'message' => 'Title required']);
                exit;
            }
            if ($type === 'upload' && !$path) {
                echo json_encode(['success' => false, 'message' => 'Upload failed — no file saved.']);
                exit;
            }
            if (in_array($type, ['youtube', 'link'], true) && $url === '') {
                echo json_encode(['success' => false, 'message' => 'Video URL is required for this type.']);
                exit;
            }

            $pdo->prepare("INSERT INTO training_videos (title,description,video_type,video_url,video_path,uploaded_by) VALUES (?,?,?,?,?,?)")
                ->execute([$title, $desc, $type, $url ?: null, $path, getUserId()]);
            $vid = $pdo->lastInsertId();
            // Auto-assign if ATCs selected
            $atcs = $_POST['assign_atcs'] ?? [];
            $start = $_POST['access_start'] ?? date('Y-m-d');
            $end   = $_POST['access_end'] ?? date('Y-m-d', strtotime('+30 days'));
            if (!empty($atcs)) {
                $stmt = $pdo->prepare("INSERT INTO video_assignments (video_id,atc_id,access_start,access_end,assigned_by) VALUES (?,?,?,?,?)");
                foreach ($atcs as $a) {
                    $stmt->execute([$vid, $a === 'all' ? null : (int)$a, $start, $end, getUserId()]);
                }
            }
            echo json_encode(['success' => true, 'message' => 'Video added & assigned!']);
            exit;
        }
        if ($action === 'delete_video') {
            $vidId = (int)$_POST['video_id'];
            $row = $pdo->prepare("SELECT video_path FROM training_videos WHERE id=?");
            $row->execute([$vidId]);
            $vp = $row->fetchColumn();
            if ($vp) {
                $abs = __DIR__ . '/../' . ltrim(str_replace(['..', '\\'], '', (string)$vp), '/');
                if (is_file($abs)) {
                    @unlink($abs);
                }
            }
            $pdo->prepare("DELETE FROM training_videos WHERE id=?")->execute([$vidId]);
            echo json_encode(['success' => true, 'message' => 'Deleted']);
            exit;
        }
        if ($action === 'assign') {
            $vid = $_POST['video_id'];
            $atcId = $_POST['atc_id'] === 'all' ? null : (int)$_POST['atc_id'];
            $pdo->prepare("INSERT INTO video_assignments (video_id,atc_id,access_start,access_end,assigned_by) VALUES (?,?,?,?,?)")
                ->execute([$vid, $atcId, $_POST['access_start'], $_POST['access_end'], getUserId()]);
            echo json_encode(['success' => true, 'message' => 'Assigned!']);
            exit;
        }
        if ($action === 'delete_assignment') {
            $pdo->prepare("DELETE FROM video_assignments WHERE id=?")->execute([(int)$_POST['assignment_id']]);
            echo json_encode(['success' => true, 'message' => 'Removed']);
            exit;
        }
        if ($action === 'extend') {
            $pdo->prepare("UPDATE video_assignments SET access_end=? WHERE id=?")->execute([$_POST['new_end'], (int)$_POST['assignment_id']]);
            echo json_encode(['success' => true, 'message' => 'Extended!']);
            exit;
        }
        if ($action === 'edit_video') {
            $vidId = (int)($_POST['video_id'] ?? 0);
            $title = trim((string)($_POST['title'] ?? ''));
            $type  = trim((string)($_POST['video_type'] ?? 'youtube'));
            $url   = trim((string)($_POST['video_url'] ?? ''));
            $desc  = trim((string)($_POST['description'] ?? ''));
            if (!$vidId || $title === '') { echo json_encode(['success' => false, 'message' => 'Video ID and title are required']); exit; }
            if (!in_array($type, ['youtube', 'link', 'upload'], true)) { echo json_encode(['success' => false, 'message' => 'Invalid video type']); exit; }

            $curSt = $pdo->prepare("SELECT * FROM training_videos WHERE id = ? LIMIT 1");
            $curSt->execute([$vidId]);
            $cur = $curSt->fetch(PDO::FETCH_ASSOC);
            if (!$cur) { echo json_encode(['success' => false, 'message' => 'Video not found']); exit; }

            $newPath = $cur['video_path'] ?? null;
            if ($type === 'upload') {
                if (isset($_FILES['video_file']) && ($_FILES['video_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $ferr = (int)$_FILES['video_file']['error'];
                    if ($ferr !== UPLOAD_ERR_OK) { echo json_encode(['success' => false, 'message' => trainingUploadErrorMessage($ferr, $maxVideoBytes)]); exit; }
                    $size = (int)$_FILES['video_file']['size'];
                    if ($size <= 0 || $size > $maxVideoBytes) { echo json_encode(['success' => false, 'message' => 'Video must be between 1 byte and 1 GB.']); exit; }
                    $ext = strtolower(pathinfo((string)$_FILES['video_file']['name'], PATHINFO_EXTENSION));
                    if (!in_array($ext, ['mp4', 'webm', 'mov'], true)) { echo json_encode(['success' => false, 'message' => 'Invalid file type. Use MP4, WebM, or MOV.']); exit; }
                    $fname = 'vid_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                    if (!move_uploaded_file($_FILES['video_file']['tmp_name'], $uploadDir . $fname)) {
                        echo json_encode(['success' => false, 'message' => 'Could not save replacement video.']); exit;
                    }
                    if (!empty($newPath)) {
                        $abs = __DIR__ . '/../' . ltrim(str_replace(['..', '\\'], '', (string)$newPath), '/');
                        if (is_file($abs)) @unlink($abs);
                    }
                    $newPath = 'uploads/training_videos/' . $fname;
                } elseif (empty($newPath)) {
                    echo json_encode(['success' => false, 'message' => 'Choose a video file to upload.']); exit;
                }
                $url = '';
            } else {
                if ($url === '') { echo json_encode(['success' => false, 'message' => 'Video URL is required for YouTube/External Link.']); exit; }
                if (!preg_match('#^https?://#i', $url)) { echo json_encode(['success' => false, 'message' => 'Video URL must start with http:// or https://']); exit; }
            }

            $pdo->prepare("UPDATE training_videos SET title=?, description=?, video_type=?, video_url=?, video_path=? WHERE id=?")
                ->execute([$title, $desc !== '' ? $desc : null, $type, $url !== '' ? $url : null, $newPath, $vidId]);
            echo json_encode(['success' => true, 'message' => 'Video updated!']);
            exit;
        }
        if ($action === 'edit_assignment') {
            $aid = (int)($_POST['assignment_id'] ?? 0);
            $atcId = (($_POST['atc_id'] ?? 'all') === 'all') ? null : (int)$_POST['atc_id'];
            $start = trim((string)($_POST['access_start'] ?? ''));
            $end   = trim((string)($_POST['access_end'] ?? ''));
            if (!$aid || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
                echo json_encode(['success' => false, 'message' => 'Valid assignment and dates required']); exit;
            }
            $pdo->prepare("UPDATE video_assignments SET atc_id=?, access_start=?, access_end=? WHERE id=?")
                ->execute([$atcId, $start, $end, $aid]);
            echo json_encode(['success' => true, 'message' => 'Assignment updated!']);
            exit;
        }
        if ($action === 'bulk_assignment_action') {
            $ids = array_values(array_unique(array_filter(array_map('intval', $_POST['ids'] ?? []), static fn($x) => $x > 0)));
            $op  = trim((string)($_POST['op'] ?? ''));
            if (empty($ids)) { echo json_encode(['success' => false, 'message' => 'Select at least one assignment.']); exit; }
            $ph = implode(',', array_fill(0, count($ids), '?'));
            if ($op === 'delete') {
                $pdo->prepare("DELETE FROM video_assignments WHERE id IN ($ph)")->execute($ids);
                echo json_encode(['success' => true, 'message' => count($ids) . ' assignment(s) removed.']); exit;
            }
            if ($op === 'extend') {
                $newEnd = trim((string)($_POST['new_end'] ?? ''));
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $newEnd)) { echo json_encode(['success' => false, 'message' => 'Valid end date required.']); exit; }
                $pdo->prepare("UPDATE video_assignments SET access_end = ? WHERE id IN ($ph)")->execute(array_merge([$newEnd], $ids));
                echo json_encode(['success' => true, 'message' => count($ids) . ' assignment(s) extended.']); exit;
            }
            echo json_encode(['success' => false, 'message' => 'Unknown bulk action.']); exit;
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
    echo json_encode(['success' => false, 'message' => 'Unknown action']);
    exit;
}

$videos = $pdo->query("SELECT v.*, (SELECT COUNT(*) FROM video_assignments WHERE video_id=v.id) AS assign_count FROM training_videos v ORDER BY v.created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
$assignments = $pdo->query("SELECT va.*, tv.title AS video_title, atc.name AS atc_name FROM video_assignments va JOIN training_videos tv ON tv.id=va.video_id LEFT JOIN atc_centers atc ON atc.id=va.atc_id ORDER BY va.access_end DESC")->fetchAll(PDO::FETCH_ASSOC);
try {
    $atcList = $pdo->query("SELECT id, name, COALESCE(district,'') AS district, COALESCE(center_type,'') AS center_type FROM atc_centers WHERE status='Active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $atcList = $pdo->query("SELECT id, name, '' AS district, '' AS center_type FROM atc_centers WHERE status='Active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
}
$atcDistricts = [];
foreach ($atcList as $atcRow) {
    $districtName = trim((string)($atcRow['district'] ?? ''));
    if ($districtName !== '') {
        $atcDistricts[$districtName] = true;
    }
}
$atcDistricts = array_keys($atcDistricts);
sort($atcDistricts, SORT_NATURAL | SORT_FLAG_CASE);
$totalV = count($videos); $totalA = count($assignments);
$activeA = count(array_filter($assignments, fn($a) => $a['access_start'] <= date('Y-m-d') && $a['access_end'] >= date('Y-m-d')));

function phpIniSizeToBytes(string $val): int {
    $val = trim($val);
    if ($val === '') return 0;
    $unit = strtolower(substr($val, -1));
    $num = (float)$val;
    return (int) match ($unit) {
        'g' => $num * 1073741824,
        'm' => $num * 1048576,
        'k' => $num * 1024,
        default => (int)$num,
    };
}
$phpUploadBytes = phpIniSizeToBytes((string)ini_get('upload_max_filesize'));
$phpPostBytes   = phpIniSizeToBytes((string)ini_get('post_max_size'));
$phpUploadMb    = (int)floor($phpUploadBytes / 1048576);
$phpPostMb      = (int)floor($phpPostBytes / 1048576);
$serverAllows1gb = ($phpUploadBytes >= $maxVideoBytes && $phpPostBytes >= $maxVideoBytes);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Training Videos — Admin | Gyanam India</title>
    <?php include __DIR__ . '/../includes/head_fonts.php'; ?>
<link href="https://fonts.googleapis.com/css2?family=Sora:wght@400;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../assets/css/global.css">
<link rel="stylesheet" href="../assets/css/dashboard.css">
<link rel="stylesheet" href="../assets/css/notifications.css">
<style>
:root {
    --font:'Sora',sans-serif; --bg:#f4f6fb; --surface:#ffffff; --border:#e6eaf3; --border-2:#d4dae8;
    --text:#111827; --text-2:#374151; --text-3:#6b7280; --text-4:#9ca3af;
    --brand:#4361ee; --brand-dark:#3451d1; --brand-light:#eef1fd; --brand-glow:rgba(67,97,238,.18);
    --violet:#7c3aed; --violet-soft:#f5f3ff; --emerald:#10b981; --emerald-dark:#059669; --emerald-soft:#ecfdf5;
    --amber:#f59e0b; --amber-dark:#d97706; --amber-soft:#fffbeb; --rose:#f43f5e; --rose-soft:#fff1f3;
    --sky:#0ea5e9; --sky-soft:#f0f9ff;
    --shadow-sm:0 1px 4px rgba(0,0,0,.06), 0 2px 8px rgba(0,0,0,.04);
    --shadow-md:0 4px 16px rgba(0,0,0,.08), 0 2px 6px rgba(0,0,0,.04);
    --r-md:10px; --r-lg:14px; --r-xl:18px; --r-full:9999px; --t:.18s ease;
}

/* ── Toast ── */
.tv-toast { position:fixed; top:1.25rem; right:1.25rem; z-index:9999; display:flex; align-items:center; gap:.75rem;
    padding:.875rem 1.25rem; border-radius:var(--r-lg); min-width:280px; max-width:400px;
    background:var(--surface); border:1px solid var(--border); box-shadow:0 20px 60px rgba(0,0,0,.12);
    font-size:.875rem; font-weight:600; animation:toastIn .3s cubic-bezier(.34,1.56,.64,1); }
.tv-toast.ok { border-left:4px solid var(--emerald); }
.tv-toast.err { border-left:4px solid var(--rose); }
.tv-toast .ti { width:32px; height:32px; border-radius:50%; display:flex; align-items:center; justify-content:center; flex-shrink:0; font-size:.9rem; }
.tv-toast.ok .ti { background:var(--emerald-soft); }
.tv-toast.err .ti { background:var(--rose-soft); }
@keyframes toastIn { from{opacity:0;transform:translateX(30px) scale(.95)} to{opacity:1;transform:translateX(0) scale(1)} }

/* ── Page header ── */
.page-hero { display:flex; align-items:center; gap:1rem; margin-bottom:1.75rem; }
.page-hero-icon { width:50px; height:50px; border-radius:var(--r-lg); background:linear-gradient(135deg,var(--brand),var(--violet));
    display:flex; align-items:center; justify-content:center; box-shadow:0 6px 20px var(--brand-glow); flex-shrink:0; }
.page-hero-icon svg { width:24px; height:24px; stroke:#fff; fill:none; }
.page-hero-title { font-size:1.375rem; font-weight:800; color:var(--text); letter-spacing:-.03em; }
.page-hero-sub { font-size:.8125rem; color:var(--text-3); margin-top:.15rem; }

/* ── KPI Cards ── */
.kpi-row { display:grid; grid-template-columns:repeat(4,1fr); gap:1rem; margin-bottom:1.75rem; }
.kpi { background:var(--surface); border:1px solid var(--border); border-radius:var(--r-xl); padding:1.25rem 1.5rem;
    position:relative; overflow:hidden; box-shadow:var(--shadow-sm); transition:transform var(--t), box-shadow var(--t); display:flex; align-items:center; gap:1rem; }
.kpi:hover { transform:translateY(-3px); box-shadow:var(--shadow-md); }
.kpi::before { content:''; position:absolute; top:0; left:0; bottom:0; width:4px; border-radius:var(--r-xl) 0 0 var(--r-xl); }
.kpi.c-brand::before { background:linear-gradient(180deg,var(--brand),#818cf8); }
.kpi.c-emerald::before { background:linear-gradient(180deg,var(--emerald),#34d399); }
.kpi.c-amber::before { background:linear-gradient(180deg,var(--amber),#fcd34d); }
.kpi.c-violet::before { background:linear-gradient(180deg,var(--violet),#a78bfa); }
.kpi-icon { width:42px; height:42px; border-radius:var(--r-md); display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.kpi-icon svg { width:20px; height:20px; fill:none; }
.kpi-icon.brand { background:var(--brand-light); } .kpi-icon.brand svg { stroke:var(--brand); }
.kpi-icon.emerald { background:var(--emerald-soft); } .kpi-icon.emerald svg { stroke:var(--emerald-dark); }
.kpi-icon.amber { background:var(--amber-soft); } .kpi-icon.amber svg { stroke:var(--amber-dark); }
.kpi-icon.violet { background:var(--violet-soft); } .kpi-icon.violet svg { stroke:var(--violet); }
.kpi-val { font-size:1.75rem; font-weight:900; color:var(--text); letter-spacing:-.05em; line-height:1; }
.kpi-lbl { font-size:.7rem; font-weight:700; color:var(--text-4); text-transform:uppercase; letter-spacing:.06em; margin-top:.3rem; }

/* ── Section Headers ── */
.tv-section { display:flex; align-items:center; gap:.5rem; font-size:.75rem; font-weight:800; letter-spacing:.08em;
    text-transform:uppercase; color:var(--text-3); margin:2rem 0 1rem; padding-bottom:.5rem;
    border-bottom:2px solid var(--border); }
.tv-section svg { width:16px; height:16px; stroke:currentColor; fill:none; }

/* ── Form Cards ── */
.tv-form { background:var(--surface); border:1.5px solid var(--border); border-radius:var(--r-xl); padding:1.5rem 1.75rem;
    margin-bottom:1.5rem; box-shadow:var(--shadow-sm); }
.tv-form label { display:block; font-size:.8rem; font-weight:700; color:var(--text-2); margin-bottom:.35rem; margin-top:.85rem; }
.tv-form label:first-child { margin-top:0; }
.tv-form input, .tv-form select, .tv-form textarea {
    width:100%; padding:.65rem .9rem; border:1.5px solid var(--border); border-radius:var(--r-md);
    font-family:var(--font); font-size:.875rem; font-weight:500; background:#fafbfd; color:var(--text);
    outline:none; transition:border-color var(--t), box-shadow var(--t); }
.tv-form input:focus, .tv-form select:focus, .tv-form textarea:focus { border-color:var(--brand); box-shadow:0 0 0 3px var(--brand-glow); background:#fff; }
.tv-form textarea { height:70px; resize:vertical; }
.tv-form select { cursor:pointer; appearance:none; -webkit-appearance:none;
    background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%239ca3af' stroke-width='2'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
    background-repeat:no-repeat; background-position:right .7rem center; background-size:14px; padding-right:2.25rem; }
.tv-row { display:flex; gap:1rem; flex-wrap:wrap; } .tv-row > * { flex:1; min-width:200px; }

/* ── Buttons ── */
.tv-btn { display:inline-flex; align-items:center; gap:.4rem; padding:.65rem 1.35rem; border:none; border-radius:var(--r-md);
    font-weight:700; font-family:var(--font); font-size:.85rem; cursor:pointer; margin-top:.85rem; transition:all var(--t); }
.tv-btn-primary { background:linear-gradient(135deg,var(--brand),var(--brand-dark)); color:#fff; box-shadow:0 4px 14px var(--brand-glow); }
.tv-btn-primary:hover { transform:translateY(-2px); box-shadow:0 8px 24px var(--brand-glow); }
.tv-btn-primary:disabled { opacity:.5; cursor:not-allowed; transform:none; }
.tv-btn-danger { background:var(--rose-soft); color:var(--rose); border:1.5px solid #fecdd3; font-size:.75rem; padding:.35rem .75rem; margin:0;
    border-radius:var(--r-md); font-weight:700; font-family:var(--font); cursor:pointer; transition:all var(--t); }
.tv-btn-danger:hover { background:#fee2e2; border-color:#fca5a5; }
.tv-btn-amber { background:var(--amber-soft); color:var(--amber-dark); border:1.5px solid #fde68a; font-size:.75rem; padding:.35rem .75rem; margin:0;
    border-radius:var(--r-md); font-weight:700; font-family:var(--font); cursor:pointer; transition:all var(--t); }
.tv-btn-amber:hover { background:#fef3c7; border-color:#fcd34d; }

/* ── Upload Progress ── */
.upload-progress { display:none; margin-top:.85rem; padding:.75rem 1rem; background:linear-gradient(135deg,#eef1fd,#f5f3ff);
    border:1.5px solid #ddd6fe; border-radius:var(--r-md); }
.prog-outer { height:10px; background:#e0e7ff; border-radius:var(--r-full); overflow:hidden; }
.prog-inner { height:100%; background:linear-gradient(90deg,var(--brand),var(--violet),#818cf8); border-radius:var(--r-full);
    transition:width .25s ease; width:0; box-shadow:0 0 12px var(--brand-glow); }
.prog-meta { display:flex; justify-content:space-between; margin-top:.4rem; }
.prog-text { font-size:.75rem; font-weight:800; color:var(--brand); }
.prog-status { font-size:.72rem; font-weight:600; color:var(--text-3); }

/* ── ATC Chips ── */
.atc-picker-tools { display:flex; flex-wrap:wrap; gap:.45rem; align-items:center; margin-top:.45rem; }
.atc-picker-tools input, .atc-picker-tools select {
    width:auto; flex:1 1 150px; min-width:140px; margin:0; padding:.48rem .75rem; font-size:.8rem;
}
.atc-picker-tools .tv-mini {
    margin:0; padding:.48rem .85rem; border-radius:var(--r-md); border:1.5px solid var(--border);
    background:#fff; color:var(--text-2); font-family:var(--font); font-size:.78rem; font-weight:700; cursor:pointer;
}
.atc-picker-tools .tv-mini.primary { background:var(--brand-light); color:var(--brand); border-color:#c7d2fe; }
.atc-picker-tools .tv-mini:hover { border-color:var(--brand); }
.atc-pick-meta { margin:.4rem 0 0; font-size:.75rem; font-weight:600; color:var(--text-3); }
.atc-chips { display:flex; flex-wrap:wrap; gap:.4rem; margin-top:.45rem; max-height:220px; overflow-y:auto; padding:.35rem; border:1.5px solid var(--border); border-radius:var(--r-md); background:#fafbfd; }
.atc-chip.is-hidden { display:none; }
.atc-chip { display:inline-flex; align-items:center; gap:.3rem; padding:.3rem .7rem; border-radius:var(--r-full);
    font-size:.75rem; font-weight:700; cursor:pointer; border:1.5px solid var(--border); background:#fafbfd;
    color:var(--text-2); transition:all .15s ease; user-select:none; }
.atc-chip:hover { border-color:#93c5fd; background:var(--sky-soft); color:var(--sky); }
.atc-chip.selected { background:var(--brand); color:#fff; border-color:var(--brand); box-shadow:0 2px 8px var(--brand-glow); }
.atc-chip.selected::before { content:'✓ '; font-size:.65rem; }
.atc-chip.all-chip.selected { background:var(--violet); border-color:var(--violet); box-shadow:0 2px 8px rgba(124,58,237,.2); }

/* ── Tables ── */
.tv-table-wrap { background:var(--surface); border:1.5px solid var(--border); border-radius:var(--r-xl); overflow:hidden;
    margin-bottom:1.5rem; box-shadow:var(--shadow-sm); }
.tv-table { width:100%; border-collapse:collapse; font-size:.875rem; }
.tv-table thead { background:linear-gradient(180deg,#f8fafc,#f1f5f9); }
.tv-table th { padding:.8rem 1.125rem; text-align:left; font-size:.68rem; font-weight:800; color:var(--text-4);
    text-transform:uppercase; letter-spacing:.07em; border-bottom:1.5px solid var(--border); white-space:nowrap; }
.tv-table td { padding:.85rem 1.125rem; border-bottom:1px solid #f3f5f9; vertical-align:middle; }
.tv-table tbody tr:last-child td { border-bottom:none; }
.tv-table tbody tr { transition:background var(--t); }
.tv-table tbody tr:hover { background:#fafbff; }

/* ── Badges ── */
.badge-active { background:var(--emerald-soft); color:var(--emerald-dark); padding:.25rem .65rem; border-radius:var(--r-full);
    font-size:.72rem; font-weight:800; border:1px solid #a7f3d0; display:inline-flex; align-items:center; gap:.25rem; }
.badge-active::before { content:''; width:6px; height:6px; border-radius:50%; background:var(--emerald); }
.badge-expired { background:var(--rose-soft); color:#be123c; padding:.25rem .65rem; border-radius:var(--r-full);
    font-size:.72rem; font-weight:800; border:1px solid #fecdd3; display:inline-flex; align-items:center; gap:.25rem; }
.badge-expired::before { content:''; width:6px; height:6px; border-radius:50%; background:var(--rose); }
.badge-upcoming { background:#eff6ff; color:#1d4ed8; padding:.25rem .65rem; border-radius:var(--r-full);
    font-size:.72rem; font-weight:800; border:1px solid #bfdbfe; display:inline-flex; align-items:center; gap:.25rem; }
.badge-upcoming::before { content:''; width:6px; height:6px; border-radius:50%; background:var(--sky); }
.badge-type { background:var(--brand-light); color:var(--brand); padding:.2rem .6rem; border-radius:var(--r-md); font-size:.72rem; font-weight:700; border:1px solid #c7d2fe; }
.badge-count { background:#f3f4f6; color:var(--text-2); padding:.2rem .6rem; border-radius:var(--r-md); font-size:.72rem; font-weight:700; border:1px solid var(--border); }

/* ── Responsive ── */
@media (max-width:1280px) { .kpi-row { grid-template-columns:repeat(2,1fr); } }
@media (max-width:768px) { .kpi-row { grid-template-columns:1fr; } .tv-row { flex-direction:column; } .page-hero { flex-wrap:wrap; } }
</style>
</head>
<body>
<div class="dashboard-layout">
<?php include __DIR__ . '/sidebar.php'; ?>
<main class="main-content">
<header class="top-header">
    <div class="header-left">
        <button class="hamburger" id="hamburgerBtn"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
        <div class="header-greeting"><h2>Training Videos</h2><p>Upload, assign and manage training content</p></div>
    </div>
    <div class="header-right"><?php include __DIR__.'/../includes/notification_bell.php'; ?><?php include __DIR__.'/../includes/profile_dropdown.php'; ?></div>
</header>
<div class="page-content">

<!-- Page Hero -->
<div class="page-hero">
    <div class="page-hero-icon">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="5 3 19 12 5 21 5 3"/></svg>
    </div>
    <div>
        <h1 class="page-hero-title">Training Videos</h1>
        <p class="page-hero-sub">Upload, assign and manage training content for ATC centers</p>
    </div>
</div>

<?php if (!$serverAllows1gb): ?>
<div style="margin:0 0 1rem;padding:.85rem 1.1rem;border-radius:12px;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;font-size:.85rem;font-weight:600;line-height:1.45">
    Server PHP upload limit is currently <strong><?= (int)$phpUploadMb ?>MB</strong> (post <?= (int)$phpPostMb ?>MB).
    After deploying <code>.user.ini</code>, wait 2–5 minutes then refresh this page — it should show ~1024MB.
    Until then, large uploads will hit 100% and fail. Prefer <strong>YouTube</strong> for big videos to save Hostinger disk space.
</div>
<?php else: ?>
<div style="margin:0 0 1rem;padding:.85rem 1.1rem;border-radius:12px;background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;font-size:.85rem;font-weight:600;line-height:1.45">
    Upload limit OK (<?= (int)$phpUploadMb ?>MB). Tip: use <strong>YouTube / External Link</strong> for large training videos — each 1GB file uses Hostinger disk and bandwidth when trainees watch.
</div>
<?php endif; ?>

<!-- KPIs -->
<div class="kpi-row">
    <div class="kpi c-brand">
        <div class="kpi-icon brand"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="5 3 19 12 5 21 5 3"/></svg></div>
        <div><div class="kpi-val"><?=$totalV?></div><div class="kpi-lbl">Total Videos</div></div>
    </div>
    <div class="kpi c-emerald">
        <div class="kpi-icon emerald"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></div>
        <div><div class="kpi-val"><?=$activeA?></div><div class="kpi-lbl">Active Assigns</div></div>
    </div>
    <div class="kpi c-amber">
        <div class="kpi-icon amber"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg></div>
        <div><div class="kpi-val"><?=$totalA?></div><div class="kpi-lbl">Total Assigns</div></div>
    </div>
    <div class="kpi c-violet">
        <div class="kpi-icon violet"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c0 2 2 3 6 3s6-1 6-3v-5"/></svg></div>
        <div><div class="kpi-val"><?=count($atcList)?></div><div class="kpi-lbl">ATC Centers</div></div>
    </div>
</div>

<!-- ADD VIDEO -->
<div class="tv-section">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
    Add New Video & Assign
</div>
<form id="addVideoForm" class="tv-form" enctype="multipart/form-data">
    <div class="tv-row">
        <div><label>Title *</label><input type="text" name="title" id="vTitle" required placeholder="e.g. Module 1 - Introduction"></div>
        <div><label>Type</label>
            <select name="video_type" id="vType" onchange="toggleType()">
                <option value="youtube">YouTube Link</option>
                <option value="link">External Link</option>
                <option value="upload">Upload MP4</option>
            </select>
        </div>
    </div>
    <div id="fUrl"><label>Video URL</label><input type="url" name="video_url" id="vUrl" placeholder="https://youtube.com/watch?v=..."></div>
    <div id="fUpload" style="display:none">
        <label>Video File (MP4/WebM/MOV, max 1 GB)</label>
        <input type="file" name="video_file" id="vFile" accept=".mp4,.webm,.mov,video/mp4,video/webm,video/quicktime">
        <p style="margin:.4rem 0 0;font-size:.75rem;color:var(--text-4);font-weight:500">Large files take time. Prefer YouTube to save server storage (50GB plan).</p>
    </div>
    <div class="upload-progress" id="uploadProgress">
        <div class="prog-outer"><div class="prog-inner" id="progBar"></div></div>
        <div class="prog-meta"><span class="prog-status" id="progStatus">Uploading...</span><span class="prog-text" id="progText">0%</span></div>
    </div>
    <label>Description</label><textarea name="description" placeholder="Optional description..."></textarea>

    <label>Assign to ATCs <span style="font-weight:400;color:var(--text-4)">(click to select)</span></label>
    <div class="atc-picker-tools">
        <input type="search" id="atcSearch" placeholder="Search centre name" oninput="filterAtcChips()" autocomplete="off">
        <select id="atcType" onchange="filterAtcChips()">
            <option value="">All types</option>
            <option value="IT">IT</option>
            <option value="Abacus">Abacus</option>
            <option value="Vedic">Vedic Maths</option>
        </select>
        <select id="atcDistrict" onchange="filterAtcChips()">
            <option value="">All districts</option>
            <?php foreach ($atcDistricts as $districtName): ?>
            <option value="<?= htmlspecialchars($districtName) ?>"><?= htmlspecialchars($districtName) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="button" class="tv-mini primary" onclick="selectVisibleAtcs()">Select all</button>
        <button type="button" class="tv-mini" onclick="clearAtcSelection()">Clear</button>
    </div>
    <p class="atc-pick-meta" id="atcPickMeta">All ATCs covers every centre. Select all ticks the centres shown below.</p>
    <div class="atc-chips" id="atcChips">
        <span class="atc-chip all-chip" data-id="all" onclick="toggleChip(this)">All ATCs</span>
        <?php foreach ($atcList as $a): ?>
        <span class="atc-chip" data-id="<?= (int)$a['id'] ?>" data-name="<?= htmlspecialchars(mb_strtolower((string)$a['name'])) ?>" data-district="<?= htmlspecialchars((string)($a['district'] ?? '')) ?>" data-type="<?= htmlspecialchars((string)($a['center_type'] ?? '')) ?>" onclick="toggleChip(this)"><?= htmlspecialchars($a['name']) ?></span>
        <?php endforeach; ?>
    </div>

    <div class="tv-row">
        <div><label>Access Start</label><input type="date" name="access_start" value="<?=date('Y-m-d')?>"></div>
        <div><label>Valid Till</label><input type="date" name="access_end" value="<?=date('Y-m-d',strtotime('+30 days'))?>"></div>
    </div>
    <button type="submit" class="tv-btn tv-btn-primary" id="addBtn">🎬 Add & Assign Video</button>
</form>

<!-- VIDEOS LIST -->
<div class="tv-section">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2"><polygon points="5 3 19 12 5 21 5 3"/></svg>
    All Videos (<?=$totalV?>)
</div>
<div class="tv-table-wrap"><table class="tv-table">
<thead><tr><th>#</th><th>Title</th><th>Type</th><th>Source</th><th>Assigns</th><th>Added</th><th></th></tr></thead>
<tbody>
<?php if(empty($videos)):?><tr><td colspan="7" style="text-align:center;padding:2.5rem;color:var(--text-4)">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:36px;height:36px;margin-bottom:.5rem;opacity:.4"><polygon points="5 3 19 12 5 21 5 3"/></svg><br>No videos uploaded yet
</td></tr>
<?php else: foreach($videos as $i=>$v):?>
<tr>
    <td style="color:var(--text-4);font-weight:600"><?=$i+1?></td>
    <td style="font-weight:800;color:var(--text)"><?=htmlspecialchars($v['title'])?></td>
    <td><span class="badge-type"><?=ucfirst($v['video_type'])?></span></td>
    <td style="font-size:.8rem;color:var(--text-3);max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?=htmlspecialchars($v['video_url']?:$v['video_path']?:'—')?></td>
    <td><span class="badge-count"><?=$v['assign_count']?> ATC<?=$v['assign_count']!=1?'s':''?></span></td>
    <td style="font-size:.8rem;color:var(--text-4);white-space:nowrap"><?=date('d M Y',strtotime($v['created_at']))?></td>
    <td style="white-space:nowrap">
        <button class="tv-btn-amber" style="background:#eef2ff;color:#3730a3;border-color:#c7d2fe;margin-right:.3rem" onclick='openEditVideo(<?= htmlspecialchars(json_encode([
            "id" => (int)$v["id"],
            "title" => (string)$v["title"],
            "description" => (string)($v["description"] ?? ""),
            "video_type" => (string)$v["video_type"],
            "video_url" => (string)($v["video_url"] ?? ""),
            "has_file" => !empty($v["video_path"]),
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE), ENT_QUOTES, "UTF-8") ?>)'>Edit</button>
        <button class="tv-btn-danger" onclick="deleteVideo(<?=$v['id']?>)">Delete</button>
    </td>
</tr>
<?php endforeach; endif;?>
</tbody></table></div>

<!-- QUICK ASSIGN -->
<?php if(!empty($videos)):?>
<div class="tv-section">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/></svg>
    Quick Assign Existing Video
</div>
<form id="assignForm" class="tv-form">
    <div class="tv-row">
        <div><label>Video *</label><select name="video_id" required><option value="">— Select Video —</option><?php foreach($videos as $v):?><option value="<?=$v['id']?>"><?=htmlspecialchars($v['title'])?></option><?php endforeach;?></select></div>
        <div><label>ATC Center</label><select name="atc_id"><option value="all">🌐 All ATCs</option><?php foreach($atcList as $a):?><option value="<?=$a['id']?>"><?=htmlspecialchars($a['name'])?></option><?php endforeach;?></select></div>
    </div>
    <div class="tv-row">
        <div><label>Access Start</label><input type="date" name="access_start" value="<?=date('Y-m-d')?>"></div>
        <div><label>Valid Till</label><input type="date" name="access_end" value="<?=date('Y-m-d',strtotime('+30 days'))?>"></div>
    </div>
    <button type="submit" class="tv-btn tv-btn-primary">📌 Assign Video</button>
</form>
<?php endif;?>

<!-- ASSIGNMENTS -->
<div class="tv-section" style="justify-content:space-between;flex-wrap:wrap;gap:.5rem">
    <span style="display:inline-flex;align-items:center;gap:.5rem">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
        All Assignments (<?=$totalA?>)
    </span>
    <?php if (!empty($assignments)): ?>
    <span style="display:inline-flex;align-items:center;gap:.45rem;font-size:.76rem;text-transform:none;letter-spacing:0">
        <input type="date" id="bulkEndDate" value="<?=date('Y-m-d',strtotime('+30 days'))?>" style="padding:.28rem .5rem;border:1.5px solid var(--border);border-radius:8px;font-size:.76rem;font-family:var(--font)">
        <button type="button" class="tv-btn-amber" onclick="bulkAssignOp('extend')">Bulk Extend</button>
        <button type="button" class="tv-btn-danger" onclick="bulkAssignOp('delete')">Bulk Revoke</button>
    </span>
    <?php endif; ?>
</div>
<div class="tv-table-wrap"><table class="tv-table">
<thead><tr><th style="width:36px"><input type="checkbox" onclick="document.querySelectorAll('.va-cb').forEach(c=>c.checked=this.checked)"></th><th>Video</th><th>ATC Center</th><th>Start</th><th>Valid Till</th><th>Status</th><th>Actions</th></tr></thead>
<tbody>
<?php if(empty($assignments)):?><tr><td colspan="7" style="text-align:center;padding:2.5rem;color:var(--text-4)">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:36px;height:36px;margin-bottom:.5rem;opacity:.4"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><br>No assignments yet
</td></tr>
<?php else: foreach($assignments as $a):
    $now=date('Y-m-d');
    if($now<$a['access_start']){$stl='badge-upcoming';$stx='Upcoming';}
    elseif($now>$a['access_end']){$stl='badge-expired';$stx='Expired';}
    else{$stl='badge-active';$stx='Active';}
?>
<tr>
    <td><input type="checkbox" class="va-cb" value="<?=(int)$a['id']?>"></td>
    <td style="font-weight:700;color:var(--text)"><?=htmlspecialchars($a['video_title'])?></td>
    <td><?=$a['atc_name']?htmlspecialchars($a['atc_name']):'<span style="color:var(--violet);font-weight:700">All ATCs</span>'?></td>
    <td style="font-size:.8rem;color:var(--text-3)"><?=date('d M Y',strtotime($a['access_start']))?></td>
    <td style="font-size:.8rem;color:var(--text-3)"><?=date('d M Y',strtotime($a['access_end']))?></td>
    <td><span class="<?=$stl?>"><?=$stx?></span></td>
    <td style="display:flex;gap:.35rem;align-items:center;flex-wrap:wrap">
        <button type="button" class="tv-btn-amber" style="background:#eef2ff;color:#3730a3;border-color:#c7d2fe" onclick='openEditAssign(<?= htmlspecialchars(json_encode([
            "id" => (int)$a["id"],
            "video_title" => (string)$a["video_title"],
            "atc_id" => $a["atc_id"] ? (string)(int)$a["atc_id"] : "all",
            "access_start" => (string)$a["access_start"],
            "access_end" => (string)$a["access_end"],
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE), ENT_QUOTES, "UTF-8") ?>)'>Edit</button>
        <form class="extendForm" style="display:inline-flex;gap:.3rem;align-items:center">
            <input type="hidden" name="assignment_id" value="<?=$a['id']?>">
            <input type="date" name="new_end" value="<?=$a['access_end']?>" style="padding:.3rem .5rem;border:1.5px solid var(--border);border-radius:8px;font-size:.78rem;width:135px;font-family:var(--font)">
            <button type="submit" class="tv-btn-amber">Extend</button>
        </form>
        <button class="tv-btn-danger" onclick="deleteAssignment(<?=$a['id']?>)">Remove</button>
    </td>
</tr>
<?php endforeach; endif;?>
</tbody></table></div>

<!-- Edit Video Modal -->
<div id="editVideoModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.5);z-index:9999;align-items:center;justify-content:center;padding:1rem">
    <div style="background:#fff;border-radius:16px;width:min(560px,95vw);padding:1.4rem;box-shadow:0 24px 60px rgba(0,0,0,.22)">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem">
            <h3 style="margin:0;font-size:1.05rem;font-weight:800">Edit Video</h3>
            <button type="button" onclick="document.getElementById('editVideoModal').style.display='none'" style="border:none;background:none;font-size:1.2rem;cursor:pointer">✕</button>
        </div>
        <form id="editVideoForm" class="tv-form" style="padding:0;border:none;box-shadow:none;margin:0" enctype="multipart/form-data">
            <input type="hidden" name="video_id" id="ev_id">
            <label>Title *</label><input type="text" name="title" id="ev_title" required>
            <label>Type</label>
            <select name="video_type" id="ev_type" onchange="toggleEditVideoType()">
                <option value="youtube">YouTube Link</option>
                <option value="link">External Link</option>
                <option value="upload">Upload MP4/WebM/MOV</option>
            </select>
            <div id="ev_url_wrap"><label>Video URL</label><input type="url" name="video_url" id="ev_url" placeholder="https://..."></div>
            <div id="ev_file_wrap" style="display:none"><label>Replace File (optional)</label><input type="file" name="video_file" id="ev_file" accept=".mp4,.webm,.mov,video/mp4,video/webm,video/quicktime"></div>
            <label>Description</label><textarea name="description" id="ev_desc"></textarea>
            <div style="display:flex;justify-content:flex-end;gap:.5rem;margin-top:1rem">
                <button type="button" class="tv-btn" style="background:#f3f4f6;color:#374151;margin:0" onclick="document.getElementById('editVideoModal').style.display='none'">Cancel</button>
                <button type="submit" class="tv-btn tv-btn-primary" style="margin:0">Save Video</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Assignment Modal -->
<div id="editAssignModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.5);z-index:9999;align-items:center;justify-content:center;padding:1rem">
    <div style="background:#fff;border-radius:16px;width:min(480px,95vw);padding:1.4rem;box-shadow:0 24px 60px rgba(0,0,0,.22)">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.75rem">
            <h3 style="margin:0;font-size:1.05rem;font-weight:800">Edit Assignment</h3>
            <button type="button" onclick="document.getElementById('editAssignModal').style.display='none'" style="border:none;background:none;font-size:1.2rem;cursor:pointer">✕</button>
        </div>
        <p id="ea_title" style="margin:0 0 .85rem;font-size:.84rem;color:var(--text-3);font-weight:700"></p>
        <form id="editAssignForm" class="tv-form" style="padding:0;border:none;box-shadow:none;margin:0">
            <input type="hidden" name="assignment_id" id="ea_id">
            <label>ATC Center</label>
            <select name="atc_id" id="ea_atc">
                <option value="all">All ATCs</option>
                <?php foreach($atcList as $a):?><option value="<?=(int)$a['id']?>"><?=htmlspecialchars($a['name'])?></option><?php endforeach;?>
            </select>
            <div class="tv-row">
                <div><label>Access Start</label><input type="date" name="access_start" id="ea_start" required></div>
                <div><label>Valid Till</label><input type="date" name="access_end" id="ea_end" required></div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:.5rem;margin-top:1rem">
                <button type="button" class="tv-btn" style="background:#f3f4f6;color:#374151;margin:0" onclick="document.getElementById('editAssignModal').style.display='none'">Cancel</button>
                <button type="submit" class="tv-btn tv-btn-primary" style="margin:0">Save Assignment</button>
            </div>
        </form>
    </div>
</div>

</div></main></div>
<?= csrfScriptTag() ?>
<script src="../assets/js/csrf.js"></script>
<script src="../assets/js/dashboard.js"></script>
<script>
function tvAppendCsrf(fd){ if(typeof gyanamAppendCsrf==='function') gyanamAppendCsrf(fd); return fd; }
function toast(msg,ok=true){const d=document.createElement('div');d.className='tv-toast '+(ok?'ok':'err');
    const ic=document.createElement('div');ic.className='ti';ic.textContent=ok?'✓':'!';
    const sp=document.createElement('span');sp.textContent=String(msg??'');
    d.appendChild(ic);d.appendChild(sp);document.body.appendChild(d);setTimeout(()=>d.remove(),3500)}
function toggleEditVideoType(){const t=document.getElementById('ev_type').value;document.getElementById('ev_url_wrap').style.display=t!=='upload'?'block':'none';document.getElementById('ev_file_wrap').style.display=t==='upload'?'block':'none'}
function openEditVideo(v){
    document.getElementById('ev_id').value=v.id;
    document.getElementById('ev_title').value=v.title||'';
    document.getElementById('ev_type').value=v.video_type||'youtube';
    document.getElementById('ev_url').value=v.video_url||'';
    document.getElementById('ev_desc').value=v.description||'';
    document.getElementById('ev_file').value='';
    toggleEditVideoType();
    document.getElementById('editVideoModal').style.display='flex';
}
function openEditAssign(a){
    document.getElementById('ea_id').value=a.id;
    document.getElementById('ea_title').textContent=a.video_title||'';
    document.getElementById('ea_atc').value=a.atc_id||'all';
    document.getElementById('ea_start').value=a.access_start||'';
    document.getElementById('ea_end').value=a.access_end||'';
    document.getElementById('editAssignModal').style.display='flex';
}
async function bulkAssignOp(op){
    const ids=Array.from(document.querySelectorAll('.va-cb:checked')).map(c=>c.value);
    if(!ids.length){toast('Select at least one assignment first.',false);return;}
    if(op==='delete' && !confirm('Remove '+ids.length+' selected assignment(s)?')) return;
    const fd=tvAppendCsrf(new FormData());
    fd.append('ajax','1');fd.append('action','bulk_assignment_action');fd.append('op',op);
    if(op==='extend') fd.append('new_end',document.getElementById('bulkEndDate').value);
    ids.forEach(id=>fd.append('ids[]',id));
    const r=await(await fetch('',{method:'POST',body:fd})).json();
    toast(r.message,r.success);if(r.success)setTimeout(()=>location.reload(),700);
}
function toggleType(){const t=document.getElementById('vType').value;document.getElementById('fUpload').style.display=t==='upload'?'block':'none';document.getElementById('fUrl').style.display=t!=='upload'?'block':'none'}
function atcTypeMatches(centerType, filter){
    if(!filter) return true;
    const t=(centerType||'').toLowerCase();
    if(filter==='Vedic') return t.includes('vedic');
    if(filter==='Abacus') return t.includes('abacus');
    if(filter==='IT') return t.includes('typing') || /(^|[^a-z])it([^a-z]|$)/.test(t);
    return true;
}
function filterAtcChips(){
    const q=(document.getElementById('atcSearch')?.value||'').trim().toLowerCase();
    const type=document.getElementById('atcType')?.value||'';
    const district=document.getElementById('atcDistrict')?.value||'';
    let shown=0;
    document.querySelectorAll('#atcChips .atc-chip:not(.all-chip)').forEach(chip=>{
        const ok=(!q || (chip.dataset.name||'').includes(q))
            && (!district || chip.dataset.district===district)
            && atcTypeMatches(chip.dataset.type, type);
        chip.classList.toggle('is-hidden', !ok);
        if(ok) shown++;
    });
    const selected=document.querySelectorAll('#atcChips .atc-chip.selected:not(.all-chip)').length;
    const allOn=document.querySelector('#atcChips .atc-chip.all-chip')?.classList.contains('selected');
    const meta=document.getElementById('atcPickMeta');
    if(meta){
        meta.textContent=allOn
            ? 'All ATCs is on — this video goes to every centre.'
            : ('Showing '+shown+' · '+selected+' selected. Select all ticks the centres shown. All ATCs covers every centre.');
    }
}
function selectVisibleAtcs(){
    document.querySelector('#atcChips .atc-chip.all-chip')?.classList.remove('selected');
    let n=0;
    document.querySelectorAll('#atcChips .atc-chip:not(.all-chip)').forEach(chip=>{
        if(chip.classList.contains('is-hidden')) return;
        chip.classList.add('selected');
        n++;
    });
    filterAtcChips();
    if(!n) toast('No centres match these filters', false);
}
function clearAtcSelection(){
    document.querySelectorAll('#atcChips .atc-chip').forEach(c=>c.classList.remove('selected'));
    filterAtcChips();
}
function toggleChip(el){
    if(el.dataset.id==='all'){
        const wasSelected=el.classList.contains('selected');
        document.querySelectorAll('.atc-chip').forEach(c=>c.classList.remove('selected'));
        if(!wasSelected)el.classList.add('selected');
    } else {
        document.querySelector('.atc-chip.all-chip')?.classList.remove('selected');
        el.classList.toggle('selected');
    }
    filterAtcChips();
}
filterAtcChips();

// Add video — large file uploads run in a background popup so navigating away is safe
document.getElementById('addVideoForm').addEventListener('submit', function(e){
    e.preventDefault();
    const btn=document.getElementById('addBtn');
    const isUpload=document.getElementById('vType').value==='upload';
    const MAX_BYTES=1024*1024*1024;
    let file=null;
    if(isUpload){
        file=document.getElementById('vFile').files[0];
        if(!file){toast('Please choose a video file',false);return}
        if(file.size>MAX_BYTES){toast('File exceeds 1 GB. Compress it or use a YouTube link.',false);return}
        const serverMb=<?= (int)$phpUploadMb ?>;
        if(serverMb>0 && file.size>serverMb*1048576){
            toast('File is '+ (file.size/1048576).toFixed(0) +'MB but server limit is '+serverMb+'MB. Wait for .user.ini to apply, or use YouTube.',false);
            return;
        }
    }

    const assign_atcs=[];
    document.querySelectorAll('.atc-chip.selected').forEach(c=>assign_atcs.push(c.dataset.id));
    const payload={
        title: document.getElementById('vTitle').value.trim(),
        video_type: document.getElementById('vType').value,
        video_url: (document.getElementById('vUrl')?.value || '').trim(),
        description: (this.querySelector('[name="description"]')?.value || '').trim(),
        access_start: this.querySelector('[name="access_start"]')?.value || '',
        access_end: this.querySelector('[name="access_end"]')?.value || '',
        assign_atcs,
        file: file || null
    };
    if(!payload.title){toast('Title required',false);return}
    if(!isUpload && !payload.video_url){toast('Video URL is required',false);return}

    // Non-file adds stay on-page (fast). File uploads go to background window.
    if(!isUpload){
        const fd=tvAppendCsrf(new FormData(this));
        fd.append('ajax','1'); fd.append('action','add_video');
        assign_atcs.forEach(id=>fd.append('assign_atcs[]',id));
        btn.disabled=true; btn.textContent='⏳ Saving...';
        fetch('',{method:'POST',body:fd}).then(r=>r.json()).then(r=>{
            btn.disabled=false; btn.textContent='🎬 Add & Assign Video';
            toast(r.message,r.success); if(r.success) setTimeout(()=>location.reload(),800);
        }).catch(()=>{btn.disabled=false;btn.textContent='🎬 Add & Assign Video';toast('Failed',false)});
        return;
    }

    const bg=window.open('training_upload_bg.php','gyanamTrainingUpload','width=460,height=420,menubar=no,toolbar=no,location=no,status=no');
    if(!bg){
        toast('Please allow popups for this site so the upload can continue in the background.',false);
        return;
    }

    let handedOff=false;
    const sendStart=()=>{
        if(handedOff || bg.closed) return;
        try{ bg.postMessage({type:'gyanam_start_training_upload', payload}, window.location.origin); }
        catch(err){ try{ bg.postMessage({type:'gyanam_start_training_upload', payload}, '*'); }catch(e2){} }
    };
    const onMsg=(ev)=>{
        if(!ev.data) return;
        if(ev.data.type==='gyanam_upload_bg_ready') sendStart();
        if(ev.data.type==='gyanam_upload_started'){
            handedOff=true;
            window.removeEventListener('message', onMsg);
            clearInterval(retry);
        }
        if(ev.data.type==='gyanam_upload_done' && ev.data.success){
            if(location.pathname.includes('training_videos')) setTimeout(()=>location.reload(), 600);
        }
    };
    window.addEventListener('message', onMsg);
    const retry=setInterval(()=>{
        if(handedOff){ clearInterval(retry); return; }
        if(bg.closed){ clearInterval(retry); window.removeEventListener('message', onMsg); toast('Upload window was closed before start',false); return; }
        sendStart();
    }, 400);
    // Safety stop retrying after 30s if never started
    setTimeout(()=>{ clearInterval(retry); if(!handedOff) toast('Could not start background upload. Allow popups and try again.',false); }, 30000);

    toast('Upload started in a background window. You can switch modules — keep that window open.', true);
    btn.disabled=false;
    btn.textContent='🎬 Add & Assign Video';
    try{ document.getElementById('vFile').value=''; }catch(e){}
    const progWrap=document.getElementById('uploadProgress');
    if(progWrap){
        progWrap.style.display='block';
        document.getElementById('progBar').style.width='100%';
        document.getElementById('progText').textContent='BG';
        document.getElementById('progStatus').textContent='Running in background window — safe to leave this page';
    }
});

// Edit Video & Edit Assignment forms
document.getElementById('editVideoForm')?.addEventListener('submit', async function(e){
    e.preventDefault();
    const fd=tvAppendCsrf(new FormData(this));fd.append('ajax','1');fd.append('action','edit_video');
    const r=await(await fetch('',{method:'POST',body:fd})).json();
    toast(r.message,r.success);if(r.success)setTimeout(()=>location.reload(),700);
});
document.getElementById('editAssignForm')?.addEventListener('submit', async function(e){
    e.preventDefault();
    const fd=tvAppendCsrf(new FormData(this));fd.append('ajax','1');fd.append('action','edit_assignment');
    const r=await(await fetch('',{method:'POST',body:fd})).json();
    toast(r.message,r.success);if(r.success)setTimeout(()=>location.reload(),700);
});

// Quick assign form
document.getElementById('assignForm')?.addEventListener('submit', async function(e){
    e.preventDefault();
    const fd=tvAppendCsrf(new FormData(this));fd.append('ajax','1');fd.append('action','assign');
    const r=await(await fetch('',{method:'POST',body:fd})).json();
    toast(r.message,r.success);if(r.success)setTimeout(()=>location.reload(),800);
});

// Extend forms
document.querySelectorAll('.extendForm').forEach(f=>f.addEventListener('submit', async function(e){
    e.preventDefault();
    const fd=tvAppendCsrf(new FormData(this));fd.append('ajax','1');fd.append('action','extend');
    const r=await(await fetch('',{method:'POST',body:fd})).json();
    toast(r.message,r.success);if(r.success)setTimeout(()=>location.reload(),800);
}));

async function deleteVideo(id){if(!confirm('Delete video & all assignments?'))return;
    const fd=tvAppendCsrf(new FormData());fd.append('ajax','1');fd.append('action','delete_video');fd.append('video_id',id);
    const r=await(await fetch('',{method:'POST',body:fd})).json();toast(r.message,r.success);if(r.success)setTimeout(()=>location.reload(),800)}
async function deleteAssignment(id){if(!confirm('Remove assignment?'))return;
    const fd=tvAppendCsrf(new FormData());fd.append('ajax','1');fd.append('action','delete_assignment');fd.append('assignment_id',id);
    const r=await(await fetch('',{method:'POST',body:fd})).json();toast(r.message,r.success);if(r.success)setTimeout(()=>location.reload(),800)}
</script>
</body></html>
