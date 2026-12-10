<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/balance.php';
require __DIR__ . '/../config/db.php';

$canEdit = in_array($_SESSION['role'], ['admin', 'finance']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  require_write_access($canEdit);
  try {
    $from = (int) ($_POST['from_account'] ?? 0);
    $to = (int) ($_POST['to_account'] ?? 0);
    $amount = input_amount($_POST['amount'] ?? '');
    $day = input_date($_POST['txn_date'] ?? '');
    if (!$from || !$to || $from === $to || $day > date('Y-m-d')) {
      throw new DomainException('Choose two different accounts and a date through today.');
    }
    begin_posting($pdo);
    require_funds($pdo,$from,$amount,$day);
    $stmt = $pdo->prepare("INSERT INTO transactions (txn_date,type,amount,account_id,to_account_id,category,note,created_by) VALUES (?,'transfer',?,?,?,'Transfer',?,?)");
    $stmt->execute([$day,$amount,$from,$to,$_POST['note'] ?? '',$_SESSION['user_id']]);
    audit_record($pdo,'transactions',(int) $pdo->lastInsertId(),'create',[$from,$to,$amount,$day]);
    $pdo->commit();
    header('Location: transfers.php');
    exit;
  } catch (Throwable $e) {
    $error = db_error($pdo, $e);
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
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  
  <title>Transfers</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<div class="container py-4">
  <header class="overview-hero mb-4"><div><h1>Transfers</h1><p>Move funds between HushMan accounts.</p></div></header>

  <?php if ($canEdit): ?>
  <h5>Move Money Between Accounts</h5>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="post" class="row g-2 mb-4">
    <?= csrf_field() ?>
    <div class="col-md-2"><label class="form-label" for="entry-date">Date</label><input id="entry-date" class="form-control" type="date" name="txn_date" value="<?= date('Y-m-d') ?>" required></div>
    <div class="col-md-3">
      <label class="form-label" for="entry-from_account">From account</label>
      <select id="entry-from_account" class="form-select" name="from_account" required>
        <?php foreach ($accounts as $a): ?>
          <option value="<?= $a['id'] ?>">From: <?= htmlspecialchars($a['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-3">
      <label class="form-label" for="entry-to_account">To account</label>
      <select id="entry-to_account" class="form-select" name="to_account" required>
        <?php foreach ($accounts as $a): ?>
          <option value="<?= $a['id'] ?>">To: <?= htmlspecialchars($a['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2"><label class="form-label" for="entry-amount">Amount (BDT)</label><input id="entry-amount" class="form-control" type="number" step="0.01" min="0.01" name="amount" required></div>
    <div class="col-md-2"><label class="form-label" for="entry-note">Note</label><input id="entry-note" class="form-control" name="note"></div>
    <div class="col-12"><button class="btn btn-dark">Transfer</button></div>
  </form>
  <?php endif; ?>

  <h5>Recent Transfers</h5>
  <div class="table-scroll"><table class="table table-bordered bg-white">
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
  </table></div>
</div>
</body>
</html>
