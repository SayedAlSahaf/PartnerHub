<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../config/db.php';

$admin = $_SESSION['role'] === 'admin';
$canEdit = $admin || $_SESSION['role'] === 'finance';
$month = $_POST['month'] ?? $_GET['month'] ?? date('Y-m');
if (!is_string($month) || !preg_match('/^[1-8][0-9]{3}-(0[1-9]|1[0-2])$/D', $month)) $month = date('Y-m');
$start = $month . '-01';
$end = (new DateTimeImmutable($start))->modify('first day of next month')->format('Y-m-d');

function fetch_row(PDO $pdo, string $sql, array $args): ?array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function monthly_totals(PDO $pdo, string $start, string $end): array {
    return fetch_row($pdo, "SELECT COUNT(*) AS summaries,
        COALESCE(SUM(delivered_revenue),0) AS revenue, COALESCE(SUM(returns_amount),0) AS returns_amount,
        COALESCE(SUM(cogs),0) AS cogs,
        (SELECT COALESCE(SUM(amount),0) FROM transactions
         WHERE type='expense' AND status='active' AND txn_date>=? AND txn_date<?) AS expenses
        FROM sales_summaries WHERE status='active' AND period_end>=? AND period_end<?", [$start,$end,$start,$end]);
}

function period_profit(PDO $pdo, array $totals): array {
    return fetch_row($pdo, 'SELECT calculate_gross_profit(?,?,?) AS gross, calculate_gross_profit(?,?,?) - CAST(? AS DECIMAL(18,2)) AS net',
      [$totals['revenue'],$totals['returns_amount'],$totals['cogs'],
       $totals['revenue'],$totals['returns_amount'],$totals['cogs'],$totals['expenses']]);
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  require_write_access($canEdit);
    try {
        begin_posting($pdo);
        $closed = fetch_row($pdo,'SELECT * FROM monthly_closings WHERE month_start=?',[$start]);
        $action = $_POST['action'] ?? '';
        if ($action === 'sales') {
            if ($closed) throw new DomainException('This month is closed.');
            $from = input_date($_POST['period_start'] ?? '');
            $through = input_date($_POST['period_end'] ?? '');
            if ($from < $start || $through >= $end || $through < $from || $through > date('Y-m-d')) {
                throw new DomainException('Choose completed dates within the selected month.');
            }
            $sales = input_amount($_POST['revenue'] ?? '',true);
            $returns = input_amount($_POST['returns'] ?? '',true);
            $cogs = input_amount($_POST['cogs'] ?? '',true);
            if (money_cents($returns) > money_cents($sales)) throw new DomainException('Returns cannot exceed sales.');
            if (fetch_row($pdo,"SELECT id FROM sales_summaries WHERE status='active' AND period_start<=? AND period_end>=? LIMIT 1",[$through,$from])) {
                throw new DomainException('This date range overlaps a saved entry.');
            }
            $stmt = $pdo->prepare('INSERT INTO sales_summaries (period_start,period_end,delivered_revenue,returns_amount,cogs,created_by) VALUES (?,?,?,?,?,?)');
            $stmt->execute([$from,$through,$sales,$returns,$cogs,$_SESSION['user_id']]);
            audit_record($pdo,'sales_summaries',(int) $pdo->lastInsertId(),'create',[$from,$through,$sales,$returns,$cogs]);
        } elseif ($action === 'close' && $admin) {
            if ($closed || $month >= date('Y-m')) throw new DomainException('Select an open past month.');
            $totals = monthly_totals($pdo,$start,$end);
            if (!$totals['summaries']) throw new DomainException('Save a sales summary first, even for a zero-sales month.');
            $partners = $pdo->query("SELECT id,share_percent FROM partners WHERE status='active' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
            if (!$partners || array_sum(array_map('money_cents',array_column($partners,'share_percent'))) > 10000) {
                throw new DomainException('Configure active partners whose shares total 100% or less.');
            }
            $distributable = max(0,money_cents(period_profit($pdo,$totals)['net']));
            $reserve = $distributable;
            $allocations = [];
            foreach ($partners as $partner) {
                $share = money_cents($partner['share_percent']);
                $entitlement = intdiv($distributable,10000)*$share + intdiv(($distributable % 10000)*$share,10000);
                $reserve -= $entitlement;
                $allocations[] = [$start,$partner['id'],$partner['share_percent'],money_decimal($entitlement)];
            }
            $stmt = $pdo->prepare('INSERT INTO monthly_closings (month_start,revenue,returns_amount,cogs,expenses,reserve_amount,closed_by) VALUES (?,?,?,?,?,?,?)');
            $stmt->execute([$start,$totals['revenue'],$totals['returns_amount'],$totals['cogs'],$totals['expenses'],money_decimal($reserve),$_SESSION['user_id']]);
            $stmt = $pdo->prepare('INSERT INTO profit_allocations (month_start,partner_id,share_percent,entitlement) VALUES (?,?,?,?)');
            foreach ($allocations as $allocation) $stmt->execute($allocation);
            audit_record($pdo,'monthly_closings',(int) str_replace('-','',$start),'close',[$start,$allocations,$reserve]);
        } elseif ($action === 'payout') {
            $amount = input_amount($_POST['amount'] ?? '');
            $allocation = fetch_row($pdo,'SELECT * FROM v_profit_entitlements WHERE id=? AND month_start=?',[(int) ($_POST['allocation_id'] ?? 0),$start]);
            if (!$allocation || money_cents($amount) > money_cents($allocation['unpaid'])) {
                throw new DomainException('Payout cannot exceed the unpaid entitlement.');
            }
            $account = (int) ($_POST['account_id'] ?? 0);
            $today = date('Y-m-d');
            require_funds($pdo,$account,$amount,$today);
            $stmt = $pdo->prepare("INSERT INTO transactions (txn_date,type,amount,account_id,partner_id,category,created_by)
              VALUES (?,'withdrawal',?,?,?,'Profit payout',?)");
            $stmt->execute([$today,$amount,$account,$allocation['partner_id'],$_SESSION['user_id']]);
            $transaction = (int) $pdo->lastInsertId();
            $stmt = $pdo->prepare('INSERT INTO profit_payouts (transaction_id,allocation_id) VALUES (?,?)');
            $stmt->execute([$transaction,$allocation['id']]);
            audit_record($pdo,'profit_payouts',$transaction,'create',[$allocation['id'],$account,$amount]);
        } else {
            throw new DomainException('This action requires administrator access.');
        }
        $pdo->commit();
        header('Location: profit.php?month=' . $month);
        exit;
    } catch (Throwable $e) {
        $error = db_error($pdo,$e);
    }
}
$closed = fetch_row($pdo,'SELECT * FROM monthly_closings WHERE month_start=?',[$start]);
$totals = $closed ?: monthly_totals($pdo,$start,$end);
$profit = period_profit($pdo,$totals);
$stmt = $pdo->prepare('SELECT e.*,p.name FROM v_profit_entitlements e JOIN partners p ON p.id=e.partner_id WHERE e.month_start=? ORDER BY e.id');
$stmt->execute([$start]);
$entitlements = $stmt->fetchAll(PDO::FETCH_ASSOC);
$stmt = $pdo->prepare("SELECT period_start,period_end,delivered_revenue,returns_amount,cogs FROM sales_summaries WHERE status='active' AND period_end>=? AND period_end<? ORDER BY period_start");
$stmt->execute([$start,$end]);
$entries = $stmt->fetchAll(PDO::FETCH_ASSOC);
$accounts = $pdo->query('SELECT id,name FROM financial_accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Monthly profit · PartnerHub</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?><main class="container py-4">
<header class="overview-hero mb-4"><div><h1>Monthly profit</h1><p>Review sales, costs and partner entitlements.</p></div></header>
<form method="get" class="d-flex gap-2 mb-3">
<label>Month <input name="month" type="month" value="<?= $month ?>" required></label>
<button class="btn btn-outline-dark">View report</button>
</form>
<?php if ($error): ?><p class="alert alert-danger"><?= htmlspecialchars($error) ?></p><?php endif; ?>
<div class="table-scroll"><table class="table">
<?php foreach (['Delivered sales'=>$totals['revenue'],'Returns'=>$totals['returns_amount'],'COGS'=>$totals['cogs'],
                'Gross profit'=>$profit['gross'],'Operating expenses'=>$totals['expenses'],'Net profit'=>$profit['net']] as $label=>$amount): ?>
<tr><th><?= $label ?></th><td>BDT <?= number_format($amount,2) ?></td></tr>
<?php endforeach; ?>
</table></div>
<?php if ($closed): ?>
<p><strong>Finalized.</strong> Reserve retained: BDT <?= number_format($closed['reserve_amount'],2) ?></p>
<h2>Partner entitlements</h2>
<div class="table-scroll"><table class="table">
<tr><th>Partner</th><th>Share</th><th>Entitlement</th><th>Paid</th><th>Unpaid</th><?php if ($canEdit): ?><th>Record payout</th><?php endif; ?></tr>
<?php foreach ($entitlements as $entry): ?>
<tr><td><?= htmlspecialchars($entry['name']) ?></td><td><?= $entry['share_percent'] ?>%</td>
<td><?= $entry['entitlement'] ?></td><td><?= $entry['paid'] ?></td><td><?= $entry['unpaid'] ?></td>
<?php if ($canEdit): ?><td><?php if (money_cents($entry['unpaid']) > 0): ?>
<form method="post" class="d-flex gap-2">
<?= csrf_field() ?><input type="hidden" name="action" value="payout"><input type="hidden" name="month" value="<?= $month ?>">
<input type="hidden" name="allocation_id" value="<?= $entry['id'] ?>">
<select name="account_id" aria-label="Payout account" required>
<?php foreach ($accounts as $account): ?><option value="<?= $account['id'] ?>"><?= htmlspecialchars($account['name']) ?></option><?php endforeach; ?>
</select>
<input name="amount" type="number" min="0.01" step="0.01" aria-label="Payout amount" required>
<button class="btn btn-dark">Save</button>
</form><?php endif; ?></td><?php endif; ?></tr>
<?php endforeach; ?>
</table></div>
<?php elseif ($canEdit): ?>
<h2>Record sales totals</h2>
<form method="post" class="row g-2 mb-3">
<?= csrf_field() ?><input type="hidden" name="action" value="sales"><input type="hidden" name="month" value="<?= $month ?>">
<div class="col"><label>From <input class="form-control" type="date" name="period_start" required></label></div>
<div class="col"><label>Through <input class="form-control" type="date" name="period_end" required></label></div>
<?php foreach (['revenue'=>'Delivered sales','returns'=>'Returns','cogs'=>'COGS'] as $field=>$label): ?>
<div class="col"><label><?= $label ?> <input class="form-control" type="number" name="<?= $field ?>" min="0" step="0.01" required></label></div>
<?php endforeach; ?>
<div class="col-12"><button class="btn btn-dark">Save totals</button></div>
</form>
<?php if ($admin && $month < date('Y-m')): ?>
<form method="post" class="mb-4"><?= csrf_field() ?>
<input type="hidden" name="action" value="close"><input type="hidden" name="month" value="<?= $month ?>">
<button class="btn btn-outline-dark">Finalize month and allocate profit</button></form>
<?php endif; endif; ?>
<h2>Sales summaries</h2>
<?php if (!$entries): ?><p>No entries for this month.</p><?php else: ?>
<div class="table-scroll"><table class="table">
<tr><th>From</th><th>Through</th><th>Sales</th><th>Returns</th><th>COGS</th></tr>
<?php foreach ($entries as $entry): ?><tr><?php foreach ($entry as $value): ?><td><?= htmlspecialchars((string) $value) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
</table></div><?php endif; ?>
</main></body></html>
