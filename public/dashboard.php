<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/balance.php';
require __DIR__ . '/../config/db.php';

$accounts = $pdo->query("SELECT id, name, type FROM financial_accounts ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$totalCash = 0;
foreach ($accounts as &$a) {
  $a['balance'] = account_balance($pdo, (int) $a['id']);
  $totalCash += $a['balance'];
}
unset($a);

$totalDue = (float) $pdo->query(
  "SELECT COALESCE(SUM(i.total_amount),0) - COALESCE((
     SELECT SUM(sp.amount) FROM supplier_payments sp
     JOIN transactions t ON t.id = sp.transaction_id
     WHERE t.status = 'active'), 0)
   FROM purchase_invoices i"
)->fetchColumn();

$month = date('Y-m');
$stmt = $pdo->prepare(
  "SELECT
     COALESCE(SUM(CASE WHEN type='income' THEN amount END),0) AS income,
     COALESCE(SUM(CASE WHEN type='expense' THEN amount END),0) AS expense
   FROM transactions
   WHERE status='active' AND DATE_FORMAT(txn_date, '%Y-%m') = ?"
);
$stmt->execute([$month]);
$m = $stmt->fetch(PDO::FETCH_ASSOC);

$partners = $pdo->query(
  "SELECT p.name, p.share_percent,
     COALESCE(SUM(CASE WHEN t.type='capital' THEN t.amount END),0) AS capital,
     COALESCE(SUM(CASE WHEN t.type='withdrawal' THEN t.amount END),0) AS withdrawn
   FROM partners p
   LEFT JOIN transactions t ON t.partner_id = p.id AND t.status = 'active'
   WHERE p.status = 'active'
   GROUP BY p.id, p.name, p.share_percent ORDER BY p.id"
)->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html>
<head>
  <title>PartnerHub Dashboard</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
  <div class="d-flex justify-content-between align-items-center mb-3">
    <div>
      <h2 class="mb-0">Welcome, <?= htmlspecialchars($_SESSION['name']) ?></h2>
      <small class="text-muted">Role: <?= htmlspecialchars($_SESSION['role']) ?></small>
    </div>
    <a class="btn btn-outline-secondary" href="logout.php">Logout</a>
  </div>

  <div class="mb-4">
    <a class="btn btn-dark btn-sm me-1 mb-1" href="accounts.php">Financial Accounts</a>
    <a class="btn btn-dark btn-sm me-1 mb-1" href="transactions.php">Income & Expenses</a>
    <a class="btn btn-dark btn-sm me-1 mb-1" href="transfers.php">Transfers</a>
    <a class="btn btn-dark btn-sm me-1 mb-1" href="suppliers.php">Suppliers & Dues</a>
    <a class="btn btn-dark btn-sm me-1 mb-1" href="partners.php">Partners</a>
    <a class="btn btn-dark btn-sm me-1 mb-1" href="partner_money.php">Capital & Withdrawals</a>
  </div>
    <a class="btn btn-dark btn-sm me-1 mb-1" href="profit.php">Sales & Profit</a>

  <div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card"><div class="card-body">
      <div class="text-muted">Total Cash (all accounts)</div>
      <h4>৳<?= number_format($totalCash, 2) ?></h4>
    </div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body">
      <div class="text-muted">Owed to Suppliers</div>
      <h4>৳<?= number_format($totalDue, 2) ?></h4>
    </div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body">
      <div class="text-muted">Income this month</div>
      <h4>৳<?= number_format($m['income'], 2) ?></h4>
    </div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body">
      <div class="text-muted">Expenses this month</div>
      <h4>৳<?= number_format($m['expense'], 2) ?></h4>
    </div></div></div>
  </div>
  <p class="text-muted small">Income minus expenses is not final profit yet. Product cost (COGS) is added in the next version.</p>

  <div class="row g-4">
    <div class="col-md-5">
      <h5>Account Balances</h5>
      <table class="table table-bordered bg-white">
        <tr><th>Account</th><th>Balance (৳)</th></tr>
        <?php foreach ($accounts as $a): ?>
          <tr><td><?= htmlspecialchars($a['name']) ?></td><td><?= number_format($a['balance'], 2) ?></td></tr>
        <?php endforeach; ?>
        <tr class="table-secondary"><th>Total</th><th><?= number_format($totalCash, 2) ?></th></tr>
      </table>
    </div>
    <div class="col-md-7">
      <h5>Partner Positions</h5>
      <table class="table table-bordered bg-white">
        <tr><th>Partner</th><th>Share %</th><th>Capital In (৳)</th><th>Withdrawn (৳)</th><th>Net (৳)</th></tr>
        <?php foreach ($partners as $p): ?>
          <tr>
            <td><?= htmlspecialchars($p['name']) ?></td>
            <td><?= number_format($p['share_percent'], 2) ?></td>
            <td><?= number_format($p['capital'], 2) ?></td>
            <td><?= number_format($p['withdrawn'], 2) ?></td>
            <td><?= number_format($p['capital'] - $p['withdrawn'], 2) ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
    </div>
  </div>
</div>
</body>
</html>