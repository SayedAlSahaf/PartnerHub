<?php
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
?>
<h2>Welcome, <?= htmlspecialchars($_SESSION['name']) ?></h2>
<p>Role: <?= htmlspecialchars($_SESSION['role']) ?></p>
<a href="logout.php">Logout</a>