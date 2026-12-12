<?php
header("Content-Type: text/plain");
echo "only_db\n";
require_once __DIR__ . "/config/db.php";
echo "db_ok defines=" . (defined("DB_NAME") ? "yes" : "no") . "\n";
