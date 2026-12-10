<?php
require __DIR__ . '/session.php';
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

function require_write_access(bool $allowed): void {
    if (!$allowed) {
        http_response_code(403);
        exit('Your role cannot make this change.');
    }
}
