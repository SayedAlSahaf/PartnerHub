<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/balance.php';
require __DIR__ . '/../config/db.php';

$canEdit = in_array($_SESSION['role'], ['admin', 'finance']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  require_write_access($canEdit);
  try {
    $type = $_POST['type'] ?? '';
    $partner = (int) ($_POST['partner_id'] ?? 0);
    $account = (int) ($_POST['account_id'] ?? 0);
    $amount = input_amount($_POST['amount'] ?? '');
    $day = input_date($_POST['txn_date'] ?? '');
    if (!in_array($type,['capital','withdrawal'],true) || $day > date('Y-m-d')) {
      throw new DomainException('Choose a valid type and a date through today.');
    }
    begin_posting($pdo);
    $stmt = $pdo->prepare("SELECT id FROM partners WHERE id=? AND status='active'");
    $stmt->execute([$partner]);
    if (!$stmt->fetchColumn()) throw new DomainException('Choose an active partner.');
    if ($type === 'withdrawal') require_funds($pdo,$account,$amount,$day);
    $stmt = $pdo->prepare('INSERT INTO transactions (txn_date,type,amount,account_id,partner_id,note,created_by) VALUES (?,?,?,?,?,?,?)');
    $stmt->execute([$day,$type,$amount,$account,$partner,$_POST['note'] ?? '',$_SESSION['user_id']]);
    audit_record($pdo,'transactions',(int) $pdo->lastInsertId(),'create',[$type,$partner,$account,$amount,$day]);
    $pdo->commit();
    header('Location: partner_money.php');
    exit;
  } catch (Throwable $e) {
    $error = db_error($pdo, $e);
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
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  
  <title>Capital & Withdrawals</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<div class="container py-4">
  <header class="overview-hero mb-4"><div><h1>Capital &amp; withdrawals</h1><p>Track partner contributions and withdrawals.</p></div></header>

  <h5>Partner Summary</h5>
  <div class="table-scroll"><table class="table table-bordered bg-white">
    <tr><th>Partner</th><th>Capital Put In (৳)</th><th>Withdrawn (৳)</th><th>Net (৳)</th></tr>
    <?php foreach ($summary as $s): ?>
      <tr>
        <td><?= htmlspecialchars($s['name']) ?></td>
        <td><?= number_format($s['capital'], 2) ?></td>
        <td><?= number_format($s['withdrawn'], 2) ?></td>
        <td><?= number_format($s['capital'] - $s['withdrawn'], 2) ?></td>
      </tr>
    <?php endforeach; ?>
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
        <option value="capital">Capital (money in)</option>
        <option value="withdrawal">Withdrawal (money out)</option>
      </select>
    </div>
    <div class="col-md-2">
      <label class="form-label" for="entry-partner_id">Partner</label>
      <select id="entry-partner_id" class="form-select" name="partner_id" required>
        <?php foreach ($partners as $p): ?>
          <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['name']) ?></option>
        <?php endforeach; ?>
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
    <div class="col-md-2"><label class="form-label" for="entry-note">Note</label><input id="entry-note" class="form-control" name="note"></div>
    <div class="col-12"><button class="btn btn-dark">Save Record</button></div>
  </form>
  <?php endif; ?>

  <h5>Recent Records</h5>
  <div class="table-scroll"><table class="table table-bordered bg-white">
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
  </table></div>
</div>
</body>
</html>
