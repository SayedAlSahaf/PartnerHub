<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/balance.php';
require __DIR__ . '/../config/db.php';

$canEdit = in_array($_SESSION['role'], ['admin', 'finance']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
  $from = (int) ($_POST['from_account'] ?? 0);
  $to = (int) ($_POST['to_account'] ?? 0);
  $amount = (float) ($_POST['amount'] ?? 0);

  if (!$from || !$to || $amount <= 0) {
    $error = 'Choose both accounts and an amount above 0.';
  } elseif ($from === $to) {
    $error = 'Choose two different accounts.';
  } elseif ($amount > account_balance($pdo, $from)) {
    $error = 'The source account does not have enough money.';
  } else {
    try {
      $pdo->beginTransaction();
      $stmt = $pdo->prepare(
        "INSERT INTO transactions (txn_date, type, amount, account_id, to_account_id, category, note, created_by)
         VALUES (?, 'transfer', ?, ?, ?, 'Transfer', ?, ?)"
      );
      $stmt->execute([$_POST['txn_date'], $amount, $from, $to, $_POST['note'] ?? '', $_SESSION['user_id']]);
      $id = $pdo->lastInsertId();
      $log = $pdo->prepare(
        "INSERT INTO audit_logs (user_id, action, table_name, record_id, new_value)
         VALUES (?, 'create', 'transactions', ?, ?)"
      );
      $log->execute([$_SESSION['user_id'], $id, json_encode($_POST)]);
      $pdo->commit();
      header('Location: transfers.php');
      exit;
    } catch (Exception $e) {
      $pdo->rollBack();
      $error = 'Could not save. Please check the details.';
    }
  }
}

$accounts = $pdo->query("SELECT id, name FROM financial_accounts ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$rows = $pdo->query(
  "SELECT t.*, f.name AS from_name, d.name AS to_name, u.name AS user_name
   FROM transactions t
   JOIN financial_accounts f ON f.id = t.account_id
   JOIN financial_accounts d ON d.id = t.to_account_id
   JOIN users u ON u.id = t.created_by
   WHERE t.type = 'transfer'
   ORDER BY t.txn_date DESC, t.id DESC LIMIT 50"
)->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html>
<head>
  <title>Transfers</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
  <a href="dashboard.php">&larr; Dashboard</a>
  <h3 class="my-3">Transfers</h3>

  <?php if ($canEdit): ?>
  <h5>Move Money Between Accounts</h5>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="post" class="row g-2 mb-4">
    <div class="col-md-2"><input class="form-control" type="date" name="txn_date" value="<?= date('Y-m-d') ?>" required></div>
    <div class="col-md-3">
      <select class="form-select" name="from_account" required>
        <?php foreach ($accounts as $a): ?>
          <option value="<?= $a['id'] ?>">From: <?= htmlspecialchars($a['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-3">
      <select class="form-select" name="to_account" required>
        <?php foreach ($accounts as $a): ?>
          <option value="<?= $a['id'] ?>">To: <?= htmlspecialchars($a['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2"><input class="form-control" type="number" step="0.01" min="0.01" name="amount" placeholder="Amount" required></div>
    <div class="col-md-2"><input class="form-control" name="note" placeholder="Note"></div>
    <div class="col-12"><button class="btn btn-dark">Transfer</button></div>
  </form>
  <?php endif; ?>

  <h5>Recent Transfers</h5>
  <table class="table table-bordered bg-white">
    <tr><th>Date</th><th>From</th><th>To</th><th>Amount (৳)</th><th>Note</th><th>By</th></tr>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= htmlspecialchars($r['txn_date']) ?></td>
        <td><?= htmlspecialchars($r['from_name']) ?></td>
        <td><?= htmlspecialchars($r['to_name']) ?></td>
        <td><?= number_format($r['amount'], 2) ?></td>
        <td><?= htmlspecialchars($r['note'] ?? '') ?></td>
        <td><?= htmlspecialchars($r['user_name']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
</body>
</html>