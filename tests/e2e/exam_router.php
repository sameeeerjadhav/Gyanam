<?php
// Minimal SPA router for PHP built-in server (mirrors Hostinger .htaccess)
$docRoot = realpath(__DIR__ . '/../../gyanamexam');
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$full = $docRoot . $uriPath;
if ($uriPath !== '/' && is_file($full)) {
    return false; // let php -S serve the static asset directly
}
$ext = pathinfo($uriPath, PATHINFO_EXTENSION);
if ($ext !== '' && $ext !== 'html') {
    http_response_code(404);
    echo 'Not Found';
    return true;
}
readfile($docRoot . '/index.html');
return true;
