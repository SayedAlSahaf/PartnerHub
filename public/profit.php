<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../config/db.php';

$canEdit = in_array($_SESSION['role'], ['admin', 'finance']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
  $start = $_POST['period_start'] ?? '';
  $end = $_POST['period_end'] ?? '';
  $revenue = (float) ($_POST['delivered_revenue'] ?? 0);
  $returns = (float) ($_POST['returns_amount'] ?? 0);
  $cogs = (float) ($_POST['cogs'] ?? 0);

  if ($start === '' || $end === '' || $end < $start) {
    $error = 'Choose a valid date range.';
  } elseif ($revenue < 0 || $returns < 0 || $cogs < 0 || $returns > $revenue) {
    $error = 'Check the amounts. Returns cannot be more than delivered revenue.';
  } else {
    $stmt = $pdo->prepare(
      "SELECT COUNT(*) FROM sales_summaries
       WHERE status='active' AND period_start <= ? AND period_end >= ?"
    );
    $stmt->execute([$end, $start]);
    if ($stmt->fetchColumn() > 0) {
      $error = 'This date range overlaps an entry you already saved.';
    } else {
      try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
          "INSERT INTO sales_summaries
           (period_start, period_end, delivered_revenue, returns_amount, cogs, note, created_by)
           VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$start, $end, $revenue, $returns, $cogs, $_POST['note'] ?? '', $_SESSION['user_id']]);
        $id = $pdo->lastInsertId();
        $log = $pdo->prepare(
          "INSERT INTO audit_logs (user_id, action, table_name, record_id, new_value)
           VALUES (?, 'create', 'sales_summaries', ?, ?)"
        );
        $log->execute([$_SESSION['user_id'], $id, json_encode($_POST)]);
        $pdo->commit();
        header('Location: profit.php');
        exit;
      } catch (Exception $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        $error = 'Could not save. Please check the details.';
      }
    }
  }
}

$month = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $month)) { $month = date('Y-m'); }

$stmt = $pdo->prepare(
  "SELECT COALESCE(SUM(delivered_revenue),0) AS revenue,
          COALESCE(SUM(returns_amount),0) AS returns,
          COALESCE(SUM(cogs),0) AS cogs
   FROM sales_summaries
   WHERE status='active' AND DATE_FORMAT(period_end, '%Y-%m') = ?"
);
$stmt->execute([$month]);
$s = $stmt->fetch(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare(
  "SELECT COALESCE(SUM(amount),0) FROM transactions
   WHERE status='active' AND type='expense' AND DATE_FORMAT(txn_date, '%Y-%m') = ?"
);
$stmt->execute([$month]);
$expenses = (float) $stmt->fetchColumn();

$netSales = $s['revenue'] - $s['returns'];
$gross = $netSales - $s['cogs'];
$net = $gross - $expenses;

$entries = $pdo->query(
  "SELECT s.*, u.name AS user_name FROM sales_summaries s
   JOIN users u ON u.id = s.created_by
   WHERE s.status='active' ORDER BY s.period_end DESC, s.id DESC LIMIT 50"
)->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html>
<head>
  <title>Sales & Profit</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
  <a href="dashboard.php">&larr; Dashboard</a>
  <h3 class="my-3">Sales & Profit</h3>

  <form method="get" class="row g-2 mb-3">
    <div class="col-md-3"><input class="form-control" type="month" name="month" value="<?= htmlspecialchars($month) ?>"></div>
    <div class="col-md-2"><button class="btn btn-outline-dark w-100">Show month</button></div>
  </form>

  <table class="table table-bordered bg-white" style="max-width:520px">
    <tr><td>Delivered revenue</td><td class="text-end"><?= number_format($s['revenue'], 2) ?></td></tr>
    <tr><td>Minus returns</td><td class="text-end"><?= number_format($s['returns'], 2) ?></td></tr>
    <tr class="table-light"><th>Net sales</th><th class="text-end"><?= number_format($netSales, 2) ?></th></tr>
    <tr><td>Minus COGS (cost of products sold)</td><td class="text-end"><?= number_format($s['cogs'], 2) ?></td></tr>
    <tr class="table-light"><th>Gross profit</th><th class="text-end"><?= number_format($gross, 2) ?></th></tr>
    <tr><td>Minus operating expenses</td><td class="text-end"><?= number_format($expenses, 2) ?></td></tr>
    <tr class="table-secondary"><th>Net profit (৳)</th><th class="text-end"><?= number_format($net, 2) ?></th></tr>
  </table>
  <p class="text-muted small">A saved entry counts in the month its end date falls in. Capital, withdrawals, transfers, and supplier payments are not expenses.</p>

  <?php if ($canEdit): ?>
  <h5 class="mt-4">Add Sales Totals (from your website)</h5>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="post" class="row g-2 mb-4">
    <div class="col-md-2"><label class="form-label small mb-0">From</label><input class="form-control" type="date" name="period_start" required></div>
    <div class="col-md-2"><label class="form-label small mb-0">To</label><input class="form-control" type="date" name="period_end" required></div>
    <div class="col-md-2"><label class="form-label small mb-0">Delivered revenue</label><input class="form-control" type="number" step="0.01" min="0" name="delivered_revenue" required></div>
    <div class="col-md-2"><label class="form-label small mb-0">Returns / refunds</label><input class="form-control" type="number" step="0.01" min="0" name="returns_amount" value="0" required></div>
    <div class="col-md-2"><label class="form-label small mb-0">COGS</label><input class="form-control" type="number" step="0.01" min="0" name="cogs" required></div>
    <div class="col-md-2"><label class="form-label small mb-0">Note</label><input class="form-control" name="note"></div>
    <div class="col-12"><button class="btn btn-dark">Save Totals</button></div>
  </form>
  <?php endif; ?>

  <h5>Saved Entries</h5>
  <table class="table table-bordered bg-white">
    <tr><th>From</th><th>To</th><th>Revenue</th><th>Returns</th><th>COGS</th><th>Note</th><th>By</th></tr>
    <?php foreach ($entries as $e): ?>
      <tr>
        <td><?= htmlspecialchars($e['period_start']) ?></td>
        <td><?= htmlspecialchars($e['period_end']) ?></td>
        <td><?= number_format($e['delivered_revenue'], 2) ?></td>
        <td><?= number_format($e['returns_amount'], 2) ?></td>
        <td><?= number_format($e['cogs'], 2) ?></td>
        <td><?= htmlspecialchars($e['note'] ?? '') ?></td>
        <td><?= htmlspecialchars($e['user_name']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
</body>
</html>