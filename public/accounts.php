<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../config/db.php';

$canEdit = in_array($_SESSION['role'], ['admin', 'finance']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
  $stmt = $pdo->prepare("INSERT INTO financial_accounts (name, type, opening_balance) VALUES (?, ?, ?)");
  $stmt->execute([$_POST['name'], $_POST['type'], $_POST['opening_balance']]);
  header('Location: accounts.php');
  exit;
}

$accounts = $pdo->query("SELECT * FROM financial_accounts ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$total = array_sum(array_column($accounts, 'opening_balance'));
?>
<!DOCTYPE html>
<html>
<head>
  <title>Financial Accounts</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
  <a href="dashboard.php">&larr; Dashboard</a>
  <h3 class="my-3">Financial Accounts</h3>

  <table class="table table-bordered bg-white">
    <tr><th>Name</th><th>Type</th><th>Opening Balance (৳)</th></tr>
    <?php foreach ($accounts as $a): ?>
      <tr>
        <td><?= htmlspecialchars($a['name']) ?></td>
        <td><?= htmlspecialchars($a['type']) ?></td>
        <td><?= number_format($a['opening_balance'], 2) ?></td>
      </tr>
    <?php endforeach; ?>
    <tr class="table-secondary"><th colspan="2">Total</th><th><?= number_format($total, 2) ?></th></tr>
  </table>

  <?php if ($canEdit): ?>
  <h5>Add Account</h5>
  <form method="post" class="row g-2">
    <div class="col-md-4"><input class="form-control" name="name" placeholder="Name (e.g. Cash in hand)" required></div>
    <div class="col-md-3">
      <select class="form-select" name="type">
        <option value="cash">Cash</option>
        <option value="bank">Bank</option>
        <option value="bkash">bKash</option>
        <option value="nagad">Nagad</option>
        <option value="other">Other</option>
      </select>
    </div>
    <div class="col-md-3"><input class="form-control" type="number" step="0.01" min="0" name="opening_balance" placeholder="Opening balance" required></div>
    <div class="col-md-2"><button class="btn btn-dark w-100">Add</button></div>
  </form>
  <?php endif; ?>
</div>
</body>
</html>