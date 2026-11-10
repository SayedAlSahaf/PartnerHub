<?php
require __DIR__ . '/../includes/auth.php';
?>
<!DOCTYPE html>
<html>
<head>
  <title>PartnerHub Dashboard</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
  <h2>Welcome, <?= htmlspecialchars($_SESSION['name']) ?></h2>
  <p>Role: <?= htmlspecialchars($_SESSION['role']) ?></p>
  <a class="btn btn-dark me-2" href="accounts.php">Financial Accounts</a>
  <a class="btn btn-dark me-2" href="transactions.php">Income & Expenses</a>
  <a class="btn btn-dark me-2" href="partners.php">Partners</a>
  <a class="btn btn-dark me-2" href="partner_money.php">Capital & Withdrawals</a>
  <a class="btn btn-dark me-2" href="suppliers.php">Suppliers & Dues</a>
  <a class="btn btn-dark me-2" href="transfers.php">Transfers</a>
  <a class="btn btn-outline-secondary" href="logout.php">Logout</a>
</div>
</body>
</html>