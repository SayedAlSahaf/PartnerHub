<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/balance.php';
require __DIR__ . '/../config/db.php';

$canEdit = in_array($_SESSION['role'], ['admin', 'finance']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  require_write_access($canEdit);
  try {
    $action = $_POST['action'] ?? '';
    if ($action === 'pay') {
      $stmt = $pdo->prepare('CALL record_supplier_payment(?,?,?,?,?)');
      $stmt->execute([(int) ($_POST['invoice_id'] ?? 0), (int) ($_POST['account_id'] ?? 0),
        input_amount($_POST['amount'] ?? ''), date('Y-m-d'), $_SESSION['user_id']]);
      $stmt->closeCursor();
    } elseif ($action === 'add_supplier') {
      $name = trim($_POST['name'] ?? '');
      if ($name === '') throw new DomainException('Enter the supplier name.');
      begin_posting($pdo);
      $stmt = $pdo->prepare('INSERT INTO suppliers (name,phone,address) VALUES (?,?,?)');
      $stmt->execute([$name, $_POST['phone'] ?? '', $_POST['address'] ?? '']);
      audit_record($pdo,'suppliers',(int) $pdo->lastInsertId(),'create',[$name]);
      $pdo->commit();
    } elseif ($action === 'add_invoice') {
      $day = input_date($_POST['invoice_date'] ?? '');
      $due = empty($_POST['due_date']) ? null : input_date($_POST['due_date']);
      $supplier = (int) ($_POST['supplier_id'] ?? 0);
      $ref = trim($_POST['invoice_no'] ?? '');
      if ($day > date('Y-m-d') || ($due && $due < $day) || $ref === '') {
        throw new DomainException('Enter an invoice reference and valid invoice and due dates.');
      }
      $lines = [];
      $total = 0;
      foreach (($_POST['description'] ?? []) as $index => $description) {
        $description = trim($description);
        $quantityInput = $_POST['quantity'][$index] ?? '';
        $costInput = $_POST['unit_cost'][$index] ?? '';
        if ($description === '' && $quantityInput === '' && $costInput === '') continue;
        $quantity = filter_var($quantityInput, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>1000000]]);
        if ($description === '' || !$quantity) throw new DomainException('Each line needs a description and a positive quantity.');
        $cost = input_amount($costInput);
        $total += $quantity * money_cents($cost);
        $lines[] = [$description, $quantity, $cost];
      }
      $amount = input_amount(money_decimal($total));
      begin_posting($pdo);
      $check = $pdo->prepare('SELECT id FROM purchase_invoices WHERE supplier_id=? AND invoice_no=?');
      $check->execute([$supplier,$ref]);
      if ($check->fetchColumn()) throw new DomainException('This supplier invoice reference already exists.');
      $stmt = $pdo->prepare('INSERT INTO purchase_invoices (supplier_id,invoice_no,invoice_date,due_date,total_amount) VALUES (?,?,?,?,?)');
      $stmt->execute([$supplier,$ref,$day,$due,$amount]);
      $id = (int) $pdo->lastInsertId();
      $stmt = $pdo->prepare('INSERT INTO purchase_invoice_items (invoice_id,description,quantity,unit_cost) VALUES (?,?,?,?)');
      foreach ($lines as $line) $stmt->execute([$id,...$line]);
      audit_record($pdo,'purchase_invoices',$id,'create',[$ref,$amount,$lines]);
      $pdo->commit();
    }
    header('Location: suppliers.php');
    exit;
  } catch (Throwable $e) {
    $error = db_error($pdo,$e);
  }
}

$suppliers = $pdo->query("SELECT * FROM suppliers ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$accounts = $pdo->query("SELECT id, name FROM financial_accounts ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$invoices = $pdo->query("SELECT i.*, s.name AS supplier_name
  FROM v_invoice_dues i JOIN suppliers s ON s.id=i.supplier_id
  ORDER BY i.due_date IS NULL,i.due_date,i.id")->fetchAll(PDO::FETCH_ASSOC);
$totalDue = $pdo->query('SELECT COALESCE(SUM(outstanding),0) FROM v_invoice_dues')->fetchColumn();
$dueBySupplier = $pdo->query('SELECT supplier_id, SUM(outstanding) FROM v_invoice_dues GROUP BY supplier_id')
  ->fetchAll(PDO::FETCH_KEY_PAIR);
$ageing = $pdo->query('SELECT s.name, a.* FROM v_supplier_ageing a JOIN suppliers s ON s.id=a.supplier_id ORDER BY s.name')->fetchAll(PDO::FETCH_ASSOC);
$history = $pdo->query("SELECT p.payment_date,i.invoice_no,s.name,t.amount,a.name AS account,t.status
  FROM supplier_payments p JOIN purchase_invoices i ON i.id=p.invoice_id JOIN suppliers s ON s.id=i.supplier_id
  JOIN transactions t ON t.id=p.transaction_id JOIN financial_accounts a ON a.id=t.account_id
  ORDER BY p.payment_date DESC,p.id DESC")->fetchAll(PDO::FETCH_ASSOC);
$items = $pdo->query("SELECT i.invoice_no,s.name,l.description,l.quantity,l.unit_cost,COALESCE(v.sku, '') AS received_sku
  FROM purchase_invoice_items l JOIN purchase_invoices i ON i.id=l.invoice_id JOIN suppliers s ON s.id=i.supplier_id
  LEFT JOIN inventory_movements m ON m.invoice_item_id=l.id LEFT JOIN inventory_variants v ON v.id=m.variant_id
  ORDER BY l.id DESC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  
  <title>Suppliers & Dues</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<div class="container py-4">
  <header class="overview-hero mb-3"><div><h1>Suppliers &amp; dues</h1><p>Invoices, outstanding balances and supplier payments.</p></div><a class="hero-action" href="inventory.php#stock-actions">Receive stock <?= ui_icon('arrow') ?></a></header>
  <nav class="d-flex flex-wrap gap-3 mb-3" aria-label="Supplier sections"><a href="#supplier-ageing">Ageing</a><a href="#supplier-invoices">Invoices</a><?php if ($canEdit): ?><a href="#supplier-invoice">Add invoice</a><?php endif; ?><a href="#payment-history">Payment history</a></nav>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

  <h5>Total Owed: ৳<?= number_format($totalDue, 2) ?></h5>
  <div class="table-scroll"><table class="table table-bordered bg-white">
    <tr><th>Supplier</th><th>Phone</th><th>Still Owed (৳)</th></tr>
    <?php foreach ($suppliers as $s): ?>
      <tr>
        <td><?= htmlspecialchars($s['name']) ?></td>
        <td><?= htmlspecialchars($s['phone'] ?? '') ?></td>
        <td><?= number_format($dueBySupplier[$s['id']] ?? 0, 2) ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>

  <section id="supplier-ageing" class="data-panel mb-3">
    <header><h2>Supplier ageing (BDT)</h2></header>
    <?php if (!$ageing): ?><p class="px-3">No outstanding supplier invoices.</p><?php else: ?>
    <div class="table-scroll"><table class="table">
      <thead><tr><th>Supplier</th><th>Not yet overdue</th><th>1-30 days</th><th>31-60 days</th><th>61+ days</th><th>No due date</th></tr></thead>
      <tbody><?php foreach ($ageing as $row): ?>
        <tr><th scope="row"><?= htmlspecialchars($row['name']) ?></th>
          <?php foreach (['current_due','overdue_1_30','overdue_31_60','overdue_61_plus','undated'] as $bucket): ?>
            <td><?= number_format($row[$bucket], 2) ?></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
  </section>
  <h5 id="supplier-invoices">Invoices</h5>
  <div class="table-scroll"><table class="table table-bordered bg-white align-middle">
    <tr><th>Supplier</th><th>Invoice</th><th>Due Date</th><th>Total</th><th>Paid</th><th>Owed</th><th>Status</th><?php if ($canEdit): ?><th>Pay</th><?php endif; ?></tr>
    <?php foreach ($invoices as $i):
      $out = $i['outstanding'];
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
    <?= csrf_field() ?>
            <input type="hidden" name="action" value="pay">
            <input type="hidden" name="invoice_id" value="<?= $i['id'] ?>">
            <select class="form-select form-select-sm" name="account_id" aria-label="Payment account">
              <?php foreach ($accounts as $a): ?>
                <option value="<?= $a['id'] ?>"><?= htmlspecialchars($a['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <input class="form-control form-control-sm" type="number" step="0.01" min="0.01" name="amount" placeholder="Amount" aria-label="Payment amount in BDT" required>
            <button class="btn btn-sm btn-dark">Pay</button>
          </form>
          <?php endif; ?>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
  </table></div>

  <?php if ($canEdit): ?>
  <h5>Add Supplier</h5>
  <form method="post" class="row g-2 mb-4">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_supplier">
    <div class="col-md-3"><label class="form-label" for="supplier-name">Supplier or factory name</label><input id="supplier-name" class="form-control" name="name" required></div>
    <div class="col-md-3"><label class="form-label" for="supplier-phone">Phone</label><input id="supplier-phone" class="form-control" name="phone" type="tel"></div>
    <div class="col-md-4"><label class="form-label" for="supplier-address">Address</label><input id="supplier-address" class="form-control" name="address"></div>
    <div class="col-md-2"><button class="btn btn-dark w-100">Add</button></div>
  </form>

  <h5 id="supplier-invoice">Add supplier invoice</h5>
  <p>For stock purchases, enter one invoice line per SKU. Then receive the delivered units in Master Inventory.</p>
  <form method="post" class="row g-2">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_invoice">
    <div class="col-md-3">
      <label class="form-label" for="invoice-supplier">Supplier</label>
      <select id="invoice-supplier" class="form-select" name="supplier_id" required>
        <?php foreach ($suppliers as $s): ?>
          <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2"><label class="form-label" for="invoice-no">Invoice no.</label><input id="invoice-no" class="form-control" name="invoice_no"></div>
    <div class="col-md-2"><label class="form-label" for="invoice-date">Invoice date</label><input id="invoice-date" class="form-control" type="date" name="invoice_date" value="<?= date('Y-m-d') ?>" required></div>
    <div class="col-md-2"><label class="form-label" for="invoice-due">Due date</label><input id="invoice-due" class="form-control" type="date" name="due_date"></div>
    <div id="invoice-lines" class="col-12">
      <div class="invoice-line row g-2 mb-2">
        <div class="col"><label class="w-100">Item description <input class="form-control" name="description[]" required></label></div>
        <div class="col"><label class="w-100">Quantity <input class="form-control" name="quantity[]" type="number" min="1" required></label></div>
        <div class="col"><label class="w-100">Unit cost <input class="form-control" name="unit_cost[]" type="number" min="0.01" step="0.01" required></label></div>
        <div class="col-auto"><button class="btn btn-outline-secondary remove-line" type="button" disabled>Remove</button></div>
      </div>
    </div>
    <div class="col-auto"><button id="add-line" class="btn btn-outline-secondary" type="button">Add line</button></div>
    <div class="col-auto"><button class="btn btn-dark">Save invoice</button></div>
  </form>
  <?php endif; ?>
  <?php foreach (['Invoice items'=>$items,'Payment history'=>$history] as $title=>$records): ?>
    <h5 class="mt-4" id="<?= $title === 'Payment history' ? 'payment-history' : 'invoice-items' ?>"><?= $title ?></h5>
    <?php if (!$records): ?><p>No records yet.</p><?php else: ?>
    <div class="table-scroll"><table class="table table-bordered bg-white">
      <tr><?php foreach (array_keys($records[0]) as $key): ?><th><?= htmlspecialchars(ucfirst(str_replace('_',' ',$key))) ?></th><?php endforeach; ?></tr>
      <?php foreach ($records as $record): ?><tr><?php foreach ($record as $value): ?><td><?= htmlspecialchars((string) $value) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
    </table></div>
    <?php endif; ?>
  <?php endforeach; ?>
</div>
<script>
const lines = document.querySelector('#invoice-lines');
if (lines) {
  document.querySelector('#add-line').addEventListener('click', () => {
    const row = lines.firstElementChild.cloneNode(true);
    row.querySelectorAll('input').forEach(input => input.value = '');
    row.querySelector('button').disabled = false;
    lines.append(row);
  });
  lines.addEventListener('click', event => {
    if (event.target.matches('.remove-line') && !event.target.disabled) event.target.closest('.invoice-line').remove();
  });
}
</script>
</body>
</html>
