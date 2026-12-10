<?php
require __DIR__ . '/write.php';
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
if (!session_start()) {
    http_response_code(503);
    exit('The session service is unavailable. Try again later.');
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' &&
    (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf']))) {
    http_response_code(403);
    exit('Your session token expired. Reload the page and try again.');
}

