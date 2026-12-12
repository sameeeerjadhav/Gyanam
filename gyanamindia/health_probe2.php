<?php
header("Content-Type: text/plain");
echo "before_db\n";
require_once __DIR__ . "/config/db.php";
echo "after_db\n";
echo "before_fn\n";
require_once __DIR__ . "/includes/functions.php";
echo "after_fn\n";
