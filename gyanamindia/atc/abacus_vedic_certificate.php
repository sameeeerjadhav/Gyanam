<?php
/**
 * Legacy URL — Abacus / Vedic grades live on Marks.
 */
require_once __DIR__ . '/../includes/auth.php';
requireLogin(['ATC CENTER']);
header('Location: abacus_vedic_marks.php', true, 302);
exit;
