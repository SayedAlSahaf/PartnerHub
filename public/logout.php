<?php
require __DIR__ . '/../includes/session.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  exit;
}
$_SESSION = [];
session_destroy();
header('Location: login.php');
exit;
