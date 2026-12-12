<?php
/**
 * Temporary deploy health probe — delete after diagnosis.
 */
header('Content-Type: text/plain; charset=utf-8');
echo "probe_ok\n";
echo 'php=' . PHP_VERSION . "\n";

try {
    require_once __DIR__ . '/config/db.php';
    echo "db_require_ok\n";
} catch (Throwable $e) {
    echo 'db_require_fail=' . $e->getMessage() . "\n";
    exit;
}

try {
    require_once __DIR__ . '/includes/auth.php';
    echo "auth_require_ok\n";
} catch (Throwable $e) {
    echo 'auth_require_fail=' . $e->getMessage() . "\n";
    exit;
}

try {
    require_once __DIR__ . '/includes/functions.php';
    echo "functions_require_ok\n";
} catch (Throwable $e) {
    echo 'functions_require_fail=' . $e->getMessage() . "\n";
    echo 'at=' . $e->getFile() . ':' . $e->getLine() . "\n";
    exit;
}

try {
    $pdo = getDBConnection();
    echo "db_connect_ok\n";
} catch (Throwable $e) {
    echo 'db_connect_fail=' . $e->getMessage() . "\n";
    exit;
}

try {
    if (function_exists('ensureIssuedCertificatesTable')) {
        ensureIssuedCertificatesTable($pdo);
        echo "issued_schema_ok\n";
    }
} catch (Throwable $e) {
    echo 'issued_schema_fail=' . $e->getMessage() . "\n";
}

try {
    if (function_exists('getHoSharePaidAdmissionIds')) {
        $n = count(getHoSharePaidAdmissionIds($pdo, null));
        echo 'share_paid_map_ok count=' . $n . "\n";
    }
} catch (Throwable $e) {
    echo 'share_paid_map_fail=' . $e->getMessage() . "\n";
}

echo "done\n";
