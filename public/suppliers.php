<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/balance.php';
require __DIR__ . '/../config/db.php';

$canEdit = in_array($_SESSION['role'], ['admin', 'finance']);
$error = '';

function outstanding(PDO $pdo, int $invoiceId): float {
  $stmt = $pdo->prepare(
    "SELECT i.total_amount - COALESCE((
       SELECT SUM(sp.amount) FROM supplier_payments sp
       JOIN transactions t ON t.id = sp.transaction_id
       WHERE sp.invoice_id = i.id AND t.status = 'active'), 0)
     FROM purchase_invoices i WHERE i.id = ?"
  );
  $stmt->execute([$invoiceId]);
  return (float) $stmt->fetchColumn();
}

function audit(PDO $pdo, string $table, $id, array $data): void {
  $log = $pdo->prepare(
    "INSERT INTO audit_logs (user_id, action, table_name, record_id, new_value)
     VALUES (?, 'create', ?, ?, ?)"
  );
  $log->execute([$_SESSION['user_id'], $table, $id, json_encode($data)]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
  $action = $_POST['action'] ?? '';
  try {
    if ($action === 'add_supplier') {
      $name = trim($_POST['name'] ?? '');
      if ($name === '') {
        $error = 'Enter the supplier name.';
      } else {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO suppliers (name, phone, address) VALUES (?, ?, ?)");
        $stmt->execute([$name, $_POST['phone'] ?? '', $_POST['address'] ?? '']);
        audit($pdo, 'suppliers', $pdo->lastInsertId(), $_POST);
        $pdo->commit();
      }
    } elseif ($action === 'add_invoice') {
      $total = (float) ($_POST['total_amount'] ?? 0);
      if ($total <= 0 || empty($_POST['supplier_id']) || empty($_POST['invoice_date'])) {
        $error = 'Choose a supplier, a date, and a total above 0.';
      } else {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
          "INSERT INTO purchase_invoices (supplier_id, invoice_no, invoice_date, due_date, total_amount)
           VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([
          (int) $_POST['supplier_id'], $_POST['invoice_no'], $_POST['invoice_date'],
          $_POST['due_date'] !== '' ? $_POST['due_date'] : null, $total
        ]);
        audit($pdo, 'purchase_invoices', $pdo->lastInsertId(), $_POST);
        $pdo->commit();
      }
    } elseif ($action === 'pay') {
      $invoiceId = (int) ($_POST['invoice_id'] ?? 0);
      $accountId = (int) ($_POST['account_id'] ?? 0);
      $amount = (float) ($_POST['amount'] ?? 0);
      $stmt = $pdo->prepare("SELECT supplier_id FROM purchase_invoices WHERE id = ?");
      $stmt->execute([$invoiceId]);
      $supplierId = (int) $stmt->fetchColumn();

      if (!$supplierId || !$accountId || $amount <= 0) {
        $error = 'Choose an account and an amount above 0.';
      } elseif ($amount > outstanding($pdo, $invoiceId)) {
        $error = 'Payment is more than the amount still owed on this invoice.';
      } elseif ($amount > account_balance($pdo, $accountId)) {
        $error = 'That account does not have enough money for this payment.';
      } else {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
          "INSERT INTO transactions (txn_date, type, amount, account_id, supplier_id, category, note, created_by)
           VALUES (?, 'supplier_payment', ?, ?, ?, 'Supplier payment', ?, ?)"
        );
        $stmt->execute([date('Y-m-d'), $amount, $accountId, $supplierId, $_POST['note'] ?? '', $_SESSION['user_id']]);
        $txnId = (int) $pdo->lastInsertId();
        $stmt = $pdo->prepare(
          "INSERT INTO supplier_payments (invoice_id, transaction_id, amount, payment_date)
           VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$invoiceId, $txnId, $amount, date('Y-m-d')]);
        audit($pdo, 'supplier_payments', $pdo->lastInsertId(), $_POST);
        $pdo->commit();
      }
    }
    if ($error === '') { header('Location: suppliers.php'); exit; }
  } catch (Exception $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    $error = 'Could not save. Please check the details.';
  }
}

$suppliers = $pdo->query("SELECT * FROM suppliers ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$accounts = $pdo->query("SELECT id, name FROM financial_accounts ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$invoices = $pdo->query(
  "SELECT i.*, s.name AS supplier_name,
     COALESCE((SELECT SUM(sp.amount) FROM supplier_payments sp
               JOIN transactions t ON t.id = sp.transaction_id
               WHERE sp.invoice_id = i.id AND t.status = 'active'), 0) AS paid
   FROM purchase_invoices i JOIN suppliers s ON s.id = i.supplier_id
   ORDER BY i.due_date IS NULL, i.due_date, i.id"
)->fetchAll(PDO::FETCH_ASSOC);

$dueBySupplier = [];
$totalDue = 0;
foreach ($invoices as $i) {
  $out = $i['total_amount'] - $i['paid'];
  $dueBySupplier[$i['supplier_name']] = ($dueBySupplier[$i['supplier_name']] ?? 0) + $out;
  $totalDue += $out;
}
?>
<!DOCTYPE html>
<html>
<head>
  <title>Suppliers & Dues</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
  <a href="dashboard.php">&larr; Dashboard</a>
  <h3 class="my-3">Suppliers & Dues</h3>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

  <h5>Total Owed: ৳<?= number_format($totalDue, 2) ?></h5>
  <table class="table table-bordered bg-white">
    <tr><th>Supplier</th><th>Phone</th><th>Still Owed (৳)</th></tr>
    <?php foreach ($suppliers as $s): ?>
      <tr>
        <td><?= htmlspecialchars($s['name']) ?></td>
        <td><?= htmlspecialchars($s['phone'] ?? '') ?></td>
        <td><?= number_format($dueBySupplier[$s['name']] ?? 0, 2) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>

  <h5>Invoices</h5>
  <table class="table table-bordered bg-white align-middle">
    <tr><th>Supplier</th><th>Invoice</th><th>Due Date</th><th>Total</th><th>Paid</th><th>Owed</th><th>Status</th><?php if ($canEdit): ?><th>Pay</th><?php endif; ?></tr>
    <?php foreach ($invoices as $i):
      $out = $i['total_amount'] - $i['paid'];
      if ($out <= 0) { $status = 'Paid'; }
      elseif ($i['due_date'] && $i['due_date'] < date('Y-m-d')) { $status = 'Overdue'; }
      else { $status = 'Open'; }
    ?>
      <tr>
        <td><?= htmlspecialchars($i['supplier_name']) ?></td>
        <td><?= htmlspecialchars($i['invoice_no'] ?? '') ?></td>
        <td><?= htmlspecialchars($i['due_date'] ?? '-') ?></td>
        <td><?= number_format($i['total_amount'], 2) ?></td>
        <td><?= number_format($i['paid'], 2) ?></td>
        <td><?= number_format($out, 2) ?></td>
        <td><?= $status ?></td>
        <?php if ($canEdit): ?>
        <td>
          <?php if ($out > 0): ?>
          <form method="post" class="d-flex gap-1">
            <input type="hidden" name="action" value="pay">
            <input type="hidden" name="invoice_id" value="<?= $i['id'] ?>">
            <select class="form-select form-select-sm" name="account_id">
              <?php foreach ($accounts as $a): ?>
                <option value="<?= $a['id'] ?>"><?= htmlspecialchars($a['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <input class="form-control form-control-sm" type="number" step="0.01" min="0.01" name="amount" placeholder="Amount" required>
            <button class="btn btn-sm btn-dark">Pay</button>
          </form>
          <?php endif; ?>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
  </table>

  <?php if ($canEdit): ?>
  <h5>Add Supplier</h5>
  <form method="post" class="row g-2 mb-4">
    <input type="hidden" name="action" value="add_supplier">
    <div class="col-md-3"><input class="form-control" name="name" placeholder="Supplier or factory name" required></div>
    <div class="col-md-3"><input class="form-control" name="phone" placeholder="Phone"></div>
    <div class="col-md-4"><input class="form-control" name="address" placeholder="Address"></div>
    <div class="col-md-2"><button class="btn btn-dark w-100">Add</button></div>
  </form>

  <h5>Add Invoice (a bill you owe)</h5>
  <form method="post" class="row g-2">
    <input type="hidden" name="action" value="add_invoice">
    <div class="col-md-3">
      <select class="form-select" name="supplier_id" required>
        <?php foreach ($suppliers as $s): ?>
          <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2"><input class="form-control" name="invoice_no" placeholder="Invoice no."></div>
    <div class="col-md-2"><input class="form-control" type="date" name="invoice_date" value="<?= date('Y-m-d') ?>" required></div>
    <div class="col-md-2"><input class="form-control" type="date" name="due_date" title="Due date"></div>
    <div class="col-md-2"><input class="form-control" type="number" step="0.01" min="0.01" name="total_amount" placeholder="Total" required></div>
    <div class="col-md-1"><button class="btn btn-dark w-100">Add</button></div>
  </form>
  <?php endif; ?>
</div>
</body>
</html>