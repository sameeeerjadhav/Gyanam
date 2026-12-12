<?php
/**
 * Training User Setup — Upload to Hostinger, run once, then DELETE
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$msg = '';

// Handle creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['create'])) {
    $atcId = intval($_POST['atc_id']);
    $username = trim($_POST['t_username']);
    $password = trim($_POST['t_password']);
    
    if ($atcId && $username && $password) {
        // Check if username exists
        $chk = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $chk->execute([$username]);
        if ($chk->fetch()) {
            $msg = '❌ Username "' . htmlspecialchars($username) . '" already exists!';
        } else {
            try {
                // Get ATC name
                $atcStmt = $pdo->prepare("SELECT name FROM atc_centers WHERE id = ?");
                $atcStmt->execute([$atcId]);
                $atcName = $atcStmt->fetchColumn() ?: 'ATC';
                
                // Show what we're trying to insert
                $debugInfo = "Attempting: username=$username, password=$password, role=Training, name={$atcName} (Training), atc_id=$atcId";
                
                // First check table columns
                $cols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
                $debugInfo .= " | Columns: " . implode(', ', $cols);
                
                $stmt = $pdo->prepare("INSERT INTO users (username, password, role, name, atc_id, status) VALUES (?, ?, 'Training', ?, ?, 'Active')");
                $result = $stmt->execute([$username, portalPasswordHash($password), $atcName . ' (Training)', $atcId]);
                
                if ($result) {
                    $newId = $pdo->lastInsertId();
                    $msg = '✅ Training user created! ID: ' . $newId . ' | Username: ' . htmlspecialchars($username) . ' | Password: ' . htmlspecialchars($password);
                } else {
                    $msg = '❌ INSERT returned false. Error: ' . implode(' | ', $stmt->errorInfo()) . ' | Debug: ' . $debugInfo;
                }
            } catch (Exception $e) {
                $msg = '❌ SQL Error: ' . $e->getMessage();
            }
        }
    } else {
        $msg = '❌ Please fill all fields (atcId=' . $atcId . ', user=' . $username . ', pass=' . ($password ? 'set' : 'empty') . ')';
    }
}

// Fetch ATCs
$atcs = $pdo->query("SELECT id, name FROM atc_centers ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
// Fetch training users
$training = $pdo->query("SELECT u.id, u.username, u.password, u.atc_id, u.status, a.name as atc_name FROM users u LEFT JOIN atc_centers a ON u.atc_id = a.id WHERE u.role='Training' ORDER BY u.id DESC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html><head>
<?php include __DIR__ . '/includes/favicon.php'; ?>
<title>Training User Setup</title>
<style>
body{font-family:system-ui;max-width:700px;margin:2rem auto;padding:0 1rem;background:#f8fafc}
h2{color:#1e1b4b}
table{width:100%;border-collapse:collapse;margin:1rem 0}
th,td{border:1px solid #e2e8f0;padding:.5rem .75rem;text-align:left;font-size:.85rem}
th{background:#4338ca;color:#fff}
.form-box{background:#fff;border:1.5px solid #c7d2fe;border-radius:12px;padding:1.25rem;margin:1.5rem 0}
label{display:block;font-weight:600;margin:.5rem 0 .25rem;font-size:.85rem}
select,input{width:100%;padding:.5rem;border:1.5px solid #e2e8f0;border-radius:8px;font-size:.9rem;box-sizing:border-box}
button{background:#4338ca;color:#fff;border:none;padding:.6rem 1.5rem;border-radius:8px;font-weight:700;cursor:pointer;margin-top:.75rem;font-size:.9rem}
button:hover{background:#3730a3}
.msg{padding:.75rem 1rem;border-radius:8px;margin:1rem 0;font-weight:600}
.msg.ok{background:#d1fae5;color:#065f46;border:1px solid #a7f3d0}
.msg.err{background:#fee2e2;color:#991b1b;border:1px solid #fca5a5}
.warn{background:#fef3c7;color:#92400e;padding:.75rem;border-radius:8px;margin-top:1rem;font-size:.82rem;font-weight:600}
</style></head><body>
<h2>🎬 Training User Setup</h2>

<?php if ($msg): ?>
<div class="msg <?= strpos($msg, '✅') !== false ? 'ok' : 'err' ?>"><?= $msg ?></div>
<?php endif; ?>

<div class="form-box">
    <h3>Create Training Login</h3>
    <form method="POST">
        <input type="hidden" name="create" value="1">
        <label>ATC Center</label>
        <select name="atc_id" required>
            <option value="">— Select ATC —</option>
            <?php foreach ($atcs as $a): ?>
            <option value="<?= $a['id'] ?>"><?= htmlspecialchars($a['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <label>Training Username</label>
        <input type="text" name="t_username" required placeholder="e.g. training_pune">
        <label>Training Password</label>
        <input type="text" name="t_password" required placeholder="e.g. Train@123">
        <button type="submit">✅ Create Training User</button>
    </form>
</div>

<h3>Existing Training Users (<?= count($training) ?>)</h3>
<?php if (empty($training)): ?>
<p style="color:#ef4444;font-weight:700">⚠️ No Training users found yet — create one above!</p>
<?php else: ?>
<table>
<tr><th>ID</th><th>Username</th><th>Password</th><th>ATC</th><th>Status</th></tr>
<?php foreach ($training as $t): ?>
<tr>
    <td><?= $t['id'] ?></td>
    <td><strong><?= htmlspecialchars($t['username']) ?></strong></td>
    <td><?= htmlspecialchars($t['password']) ?></td>
    <td><?= htmlspecialchars($t['atc_name'] ?: 'ID:' . $t['atc_id']) ?></td>
    <td><?= $t['status'] ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<div class="warn">⚠️ DELETE this file after setup! It exposes passwords.</div>
</body></html>
