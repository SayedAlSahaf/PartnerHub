<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/balance.php';
require __DIR__ . '/../config/db.php';

$canEdit = in_array($_SESSION['role'], ['admin', 'finance']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
  $type = $_POST['type'] ?? '';
  $amount = (float) ($_POST['amount'] ?? 0);
  $partnerId = (int) ($_POST['partner_id'] ?? 0);
  $accountId = (int) ($_POST['account_id'] ?? 0);

  if (!in_array($type, ['capital', 'withdrawal']) || $amount <= 0 || !$partnerId || !$accountId) {
    $error = 'Choose a type, partner, account, and an amount above 0.';
  } elseif ($type === 'withdrawal' && $amount > account_balance($pdo, $accountId)) {
    $error = 'That account does not have enough money for this withdrawal.';
  } else {
    try {
      $pdo->beginTransaction();
      $stmt = $pdo->prepare(
        "INSERT INTO transactions (txn_date, type, amount, account_id, partner_id, category, note, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
      );
      $stmt->execute([
        $_POST['txn_date'], $type, $amount, $accountId, $partnerId,
        $type === 'capital' ? 'Partner capital' : 'Partner withdrawal',
        $_POST['note'], $_SESSION['user_id']
      ]);
      $id = $pdo->lastInsertId();
      $log = $pdo->prepare(
        "INSERT INTO audit_logs (user_id, action, table_name, record_id, new_value)
         VALUES (?, 'create', 'transactions', ?, ?)"
      );
      $log->execute([$_SESSION['user_id'], $id, json_encode($_POST)]);
      $pdo->commit();
      header('Location: partner_money.php');
      exit;
    } catch (Exception $e) {
      $pdo->rollBack();
      $error = 'Could not save. Please check the details.';
    }
  }
}

$partners = $pdo->query("SELECT id, name FROM partners WHERE status='active' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$accounts = $pdo->query("SELECT id, name FROM financial_accounts ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

$summary = $pdo->query(
  "SELECT p.id, p.name,
     COALESCE(SUM(CASE WHEN t.type='capital' THEN t.amount END),0) AS capital,
     COALESCE(SUM(CASE WHEN t.type='withdrawal' THEN t.amount END),0) AS withdrawn
   FROM partners p
   LEFT JOIN transactions t ON t.partner_id = p.id AND t.status = 'active'
   GROUP BY p.id, p.name ORDER BY p.id"
)->fetchAll(PDO::FETCH_ASSOC);

$rows = $pdo->query(
  "SELECT t.*, p.name AS partner_name, a.name AS account_name, u.name AS user_name
   FROM transactions t
   JOIN partners p ON p.id = t.partner_id
   JOIN financial_accounts a ON a.id = t.account_id
   JOIN users u ON u.id = t.created_by
   WHERE t.type IN ('capital','withdrawal')
   ORDER BY t.txn_date DESC, t.id DESC LIMIT 50"
)->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html>
<head>
  <title>Capital & Withdrawals</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
  <a href="dashboard.php">&larr; Dashboard</a>
  <h3 class="my-3">Capital & Withdrawals</h3>

  <h5>Partner Summary</h5>
  <table class="table table-bordered bg-white">
    <tr><th>Partner</th><th>Capital Put In (৳)</th><th>Withdrawn (৳)</th><th>Net (৳)</th></tr>
    <?php foreach ($summary as $s): ?>
      <tr>
        <td><?= htmlspecialchars($s['name']) ?></td>
        <td><?= number_format($s['capital'], 2) ?></td>
        <td><?= number_format($s['withdrawn'], 2) ?></td>
        <td><?= number_format($s['capital'] - $s['withdrawn'], 2) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>

  <?php if ($canEdit): ?>
  <h5>Add Record</h5>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="post" class="row g-2 mb-4">
    <div class="col-md-2"><input class="form-control" type="date" name="txn_date" value="<?= date('Y-m-d') ?>" required></div>
    <div class="col-md-2">
      <select class="form-select" name="type">
        <option value="capital">Capital (money in)</option>
        <option value="withdrawal">Withdrawal (money out)</option>
      </select>
    </div>
    <div class="col-md-2">
      <select class="form-select" name="partner_id" required>
        <?php foreach ($partners as $p): ?>
          <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2">
      <select class="form-select" name="account_id" required>
        <?php foreach ($accounts as $a): ?>
          <option value="<?= $a['id'] ?>"><?= htmlspecialchars($a['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2"><input class="form-control" type="number" step="0.01" min="0.01" name="amount" placeholder="Amount" required></div>
    <div class="col-md-2"><input class="form-control" name="note" placeholder="Note"></div>
    <div class="col-12"><button class="btn btn-dark">Save Record</button></div>
  </form>
  <?php endif; ?>

  <h5>Recent Records</h5>
  <table class="table table-bordered bg-white">
    <tr><th>Date</th><th>Type</th><th>Partner</th><th>Account</th><th>Amount (৳)</th><th>Note</th><th>By</th></tr>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= htmlspecialchars($r['txn_date']) ?></td>
        <td><?= htmlspecialchars($r['type']) ?></td>
        <td><?= htmlspecialchars($r['partner_name']) ?></td>
        <td><?= htmlspecialchars($r['account_name']) ?></td>
        <td><?= number_format($r['amount'], 2) ?></td>
        <td><?= htmlspecialchars($r['note'] ?? '') ?></td>
        <td><?= htmlspecialchars($r['user_name']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
</body>
</html>