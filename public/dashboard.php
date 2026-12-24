<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/balance.php';
require __DIR__ . '/../includes/staff.php';
require __DIR__ . '/../config/db.php';

$orderWork = $pdo->query("SELECT status,COUNT(*) AS total FROM orders WHERE status IN ('pending_confirmation','booking')
    GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$codMismatches = $pdo->query('SELECT order_id FROM v_cod_reconciliation
    WHERE collection_difference<>0 OR settlement_difference<>0 ORDER BY settled_on DESC,order_id DESC LIMIT 5')->fetchAll(PDO::FETCH_COLUMN);
$owner = staff_owner($pdo);
$importCount = $owner ? (int)$pdo->query('SELECT COUNT(*) FROM website_import_failures WHERE reviewed_at IS NULL')->fetchColumn() : 0;
$telegramCount = $owner ? (int)$pdo->query("SELECT COUNT(*) FROM telegram_updates WHERE reviewed_at IS NULL AND outcome='clarify'")->fetchColumn() : 0;
$accounts = $pdo->query("SELECT * FROM v_account_balances ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$totalCash = $pdo->query("SELECT COALESCE(SUM(balance),0) FROM v_account_balances")->fetchColumn();
$totalDue = $pdo->query("SELECT COALESCE(SUM(outstanding),0) FROM v_invoice_dues")->fetchColumn();

$month = date('Y-m');
$monthStart = $month . '-01';
$nextMonth = date('Y-m-01', strtotime($monthStart . ' +1 month'));
$stmt = $pdo->prepare(
  "SELECT
     COALESCE(SUM(CASE WHEN type='income' THEN amount END),0) AS income,
     COALESCE(SUM(CASE WHEN type='expense' THEN amount END),0) AS expense
   FROM transactions
   WHERE status='active' AND txn_date >= ? AND txn_date < ?"
);
$stmt->execute([$monthStart, $nextMonth]);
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
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  
  <title>PartnerHub Dashboard</title>
  <link href="bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<main class="container py-4 dashboard">
<?php if($owner && getenv("PH_LAB")==="1"): ?><a class="btn btn-outline-dark mb-2" target="_blank" href="lab.php">Open SQL lab ↗</a><?php endif ?>
  <header class="overview-hero">
    <div>
      <p class="period"><?= htmlspecialchars(date('F Y')) ?></p>
      <h1>Financial overview</h1>
      <p>Welcome back, <?= htmlspecialchars($_SESSION['name']) ?>.</p>
    </div>
    <div class="d-flex flex-wrap gap-2"><?php if($owner): ?><a class="hero-action" href="partners.php">Add partner</a><?php endif ?>
    <a class="hero-action" href="transactions.php">Income & expenses</a><a class="hero-action" href="suppliers.php">Suppliers</a><a class="hero-action" href="orders.php">Orders <?= ui_icon('arrow') ?></a><a class="hero-action" href="inventory.php">Master inventory <?= ui_icon('arrow') ?></a></div>
  </header>

  <section class="data-panel mt-3" aria-labelledby="attention-heading">
    <header><h2 id="attention-heading">Needs attention</h2></header>
    <div class="d-flex flex-wrap gap-2 px-3 pb-3">
      <a class="btn btn-outline-secondary" href="orders.php?status=pending_confirmation">Website confirmations (<?= (int)($orderWork['pending_confirmation'] ?? 0) ?>)</a>
      <a class="btn btn-outline-secondary" href="orders.php?status=booking">Bookings to verify (<?= (int)($orderWork['booking'] ?? 0) ?>)</a>
      <?php if ($owner): ?>
        <a class="btn btn-outline-secondary" href="integrations.php#website-imports">Website import failures (<?= $importCount ?>)</a>
        <a class="btn btn-outline-secondary" href="integrations.php#telegram-clarifications">Telegram clarifications (<?= $telegramCount ?>)</a>
      <?php endif; ?>
    </div>
    <?php if ($codMismatches): ?>
      <ul class="mb-0 pb-3"><?php foreach ($codMismatches as $orderId): ?>
        <li><a href="orders.php?order=<?= (int)$orderId ?>#cod-reconciliation">COD mismatch for order #<?= (int)$orderId ?></a></li>
      <?php endforeach; ?></ul>
    <?php endif; ?>
  </section>

  <?php $metrics = [
      ['Cash across accounts', $totalCash, 'accounts.php', 'wallet', 'violet'],
      ['Outstanding supplier dues', $totalDue, 'suppliers.php', 'receipt', 'amber'],
      ['Income this month', $m['income'], 'transactions.php', 'activity', 'mint'],
      ['Expenses this month', $m['expense'], 'transactions.php', 'chart', 'rose'],
  ]; ?>
  <section class="metric-grid" aria-label="Financial summary">
    <?php foreach ($metrics as [$label, $amount, $link, $icon, $tone]): ?>
      <a class="metric" href="<?= $link ?>">
        <span class="metric-top"><span class="metric-icon <?= $tone ?>"><?= ui_icon($icon) ?></span><?= ui_icon('arrow') ?></span>
        <span class="metric-label"><?= $label ?></span>
        <strong><small>BDT</small> <?= number_format($amount, 2) ?></strong>
      </a>
    <?php endforeach; ?>
  </section>

  <div class="overview-tables">
    <section class="data-panel">
      <header><h2>Account balances</h2><a href="accounts.php">View accounts <?= ui_icon('arrow') ?></a></header>
      <div class="table-scroll"><table class="table">
        <thead><tr><th scope="col">Account</th><th scope="col">Balance (BDT)</th></tr></thead>
        <tbody>
        <?php if (!$accounts): ?><tr><td colspan="2">No financial accounts yet.</td></tr><?php endif; ?>
        <?php foreach ($accounts as $account): ?>
          <tr><td><?= htmlspecialchars($account['name']) ?></td><td><?= number_format($account['balance'], 2) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th scope="row">Total</th><td><?= number_format($totalCash, 2) ?></td></tr></tfoot>
      </table></div>
    </section>
    <section class="data-panel">
      <header><h2>Partner positions</h2><a href="partners.php">View partners <?= ui_icon('arrow') ?></a></header>
      <div class="table-scroll"><table class="table">
        <thead><tr><th scope="col">Partner</th><th scope="col">Share</th><th scope="col">Capital (BDT)</th><th scope="col">Withdrawn (BDT)</th><th scope="col">Net (BDT)</th></tr></thead>
        <tbody>
        <?php if (!$partners): ?><tr><td colspan="5">No active partners yet.</td></tr><?php endif; ?>
        <?php foreach ($partners as $partner): ?>
          <tr>
            <td><?= htmlspecialchars($partner['name']) ?></td>
            <td><?= number_format($partner['share_percent'], 2) ?>%</td>
            <td><?= number_format($partner['capital'], 2) ?></td>
            <td><?= number_format($partner['withdrawn'], 2) ?></td>
            <td><?= number_format($partner['capital'] - $partner['withdrawn'], 2) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>
  </div>
</main>
</body>
</html>

