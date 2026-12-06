<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../config/db.php';

$canEdit = in_array($_SESSION['role'], ['admin', 'finance']);

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
  try {
    $name = trim($_POST['name'] ?? '');
    $type = $_POST['type'] ?? '';
    $amount = input_amount($_POST['opening_balance'] ?? '',true);
    if ($name === '' || !in_array($type,['cash','bank','bkash','nagad','other'],true)) {
      throw new DomainException('Enter an account name and type.');
    }
    begin_posting($pdo);
    $stmt = $pdo->prepare('INSERT INTO financial_accounts (name,type,opening_balance) VALUES (?,?,?)');
    $stmt->execute([$name,$type,$amount]);
    audit_record($pdo,'financial_accounts',(int) $pdo->lastInsertId(),'create',[$name,$type,$amount]);
    $pdo->commit();
    header('Location: accounts.php');
    exit;
  } catch (Throwable $e) {
    $error = db_error($pdo,$e);
  }
}

$accounts = $pdo->query('SELECT * FROM v_account_balances ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$total = $pdo->query('SELECT COALESCE(SUM(balance),0) FROM v_account_balances')->fetchColumn();
?>
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  
  <title>Financial Accounts</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<div class="container py-4">
  <h3 class="my-3">Financial Accounts</h3>

  <div class="table-scroll"><table class="table table-bordered bg-white">
    <tr><th>Name</th><th>Type</th><th>Opening Balance (৳)</th></tr>
    <?php foreach ($accounts as $a): ?>
      <tr>
        <td><?= htmlspecialchars($a['name']) ?></td>
        <td><?= htmlspecialchars($a['type']) ?></td>
        <td><?= number_format($a['opening_balance'], 2) ?></td><td><?= number_format($a['balance'], 2) ?></td>
      </tr>
    <?php endforeach; ?>
    <tr class="table-secondary"><th colspan="3">Total current balance</th><th><?= number_format($total, 2) ?></th></tr>
  </table></div>

  <?php if ($canEdit): ?>
  <h5>Add Account</h5>
  <?php if ($error): ?><p class="alert alert-danger"><?= htmlspecialchars($error) ?></p><?php endif; ?>
  <form method="post" class="row g-2">
    <?= csrf_field() ?>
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