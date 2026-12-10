<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/finance.php';

$canEdit = in_array($_SESSION['role'], ['admin', 'finance']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  require_write_access($canEdit);
  $type = $_POST['type'] ?? '';
  try {
    $amount = input_amount($_POST['amount'] ?? '');
    $day = input_date($_POST['txn_date'] ?? '');
    $account = (int) ($_POST['account_id'] ?? 0);
    begin_posting($pdo);
    finance_post($pdo,is_string($type) ? $type : '',$amount,$day,$account,
      $_POST['category'] ?? '',$_POST['note'] ?? '',(int)$_SESSION['user_id']);
    $pdo->commit();
    header('Location: transactions.php');
    exit;
  } catch (Throwable $e) {
    $error = db_error($pdo, $e);
  }
}

$accounts = $pdo->query("SELECT * FROM v_account_balances ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

$rows = $pdo->query(
  "SELECT t.*, a.name AS account_name, u.name AS user_name
   FROM transactions t
   JOIN financial_accounts a ON a.id = t.account_id
   JOIN users u ON u.id = t.created_by
   ORDER BY t.txn_date DESC, t.id DESC LIMIT 50"
)->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  
  <title>Income & Expenses</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<div class="container py-4">
  <header class="overview-hero mb-4"><div><h1>Income &amp; expenses</h1><p>Record cash movements and review recent entries.</p></div></header>

  <h5>Current Balances</h5>
  <div class="table-scroll"><table class="table table-bordered bg-white">
    <tr><th>Account</th><th>Balance (৳)</th></tr>
    <?php foreach ($accounts as $a): ?>
      <tr><td><?= htmlspecialchars($a['name']) ?></td><td><?= number_format($a['balance'], 2) ?></td></tr>
    <?php endforeach; ?>
    <tr class="table-secondary"><th>Total</th><th><?= number_format(array_sum(array_column($accounts, 'balance')), 2) ?></th></tr>
  </table></div>

  <?php if ($canEdit): ?>
  <h5>Add Record</h5>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="post" class="row g-2 mb-4">
    <?= csrf_field() ?>
    <div class="col-md-2"><label class="form-label" for="entry-date">Date</label><input id="entry-date" class="form-control" type="date" name="txn_date" value="<?= date('Y-m-d') ?>" required></div>
    <div class="col-md-2">
      <label class="form-label" for="entry-type">Type</label>
      <select id="entry-type" class="form-select" name="type">
        <option value="income">Income</option>
        <option value="expense">Expense</option>
      </select>
    </div>
    <div class="col-md-2">
      <label class="form-label" for="entry-account_id">Account</label>
      <select id="entry-account_id" class="form-select" name="account_id" required>
        <?php foreach ($accounts as $a): ?>
          <option value="<?= $a['id'] ?>"><?= htmlspecialchars($a['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2"><label class="form-label" for="entry-amount">Amount (BDT)</label><input id="entry-amount" class="form-control" type="number" step="0.01" min="0.01" name="amount" required></div>
    <div class="col-md-2"><label class="form-label" for="entry-category">Category</label><input id="entry-category" class="form-control" name="category"></div>
    <div class="col-md-2"><label class="form-label" for="entry-note">Note</label><input id="entry-note" class="form-control" name="note"></div>
    <div class="col-12"><button class="btn btn-dark">Save Record</button></div>
  </form>
  <?php endif; ?>

  <h5>Recent Records</h5>
  <div class="table-scroll"><table class="table table-bordered bg-white">
    <tr><th>Date</th><th>Type</th><th>Account</th><th>Amount (৳)</th><th>Category</th><th>Note</th><th>By</th></tr>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= htmlspecialchars($r['txn_date']) ?></td>
        <td><?= htmlspecialchars($r['type']) ?></td>
        <td><?= htmlspecialchars($r['account_name']) ?></td>
        <td><?= number_format($r['amount'], 2) ?></td>
        <td><?= htmlspecialchars($r['category'] ?? '') ?></td>
        <td><?= htmlspecialchars($r['note'] ?? '') ?></td>
        <td><?= htmlspecialchars($r['user_name']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
</div>
</body>
</html>
