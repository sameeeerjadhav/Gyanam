<?php
/**
 * ATC Abacus / Vedic Marks — same workflow as Certificate grades page.
 * Grade only after HO share paid; soft copies are Admin-dispatched.
 */
require_once __DIR__ . '/../includes/auth.php';
requireLogin(['ATC CENTER']);
header('Location: abacus_vedic_certificate.php', true, 302);
exit;
