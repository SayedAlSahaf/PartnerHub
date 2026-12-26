<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/inventory.php';
require __DIR__ . '/../includes/orders.php';
require __DIR__ . '/../includes/order-service.php';

$canEdit = in_array($_SESSION['role'],['admin','finance'],true);
$bridgeReady = parse_url(getenv('PH_PARCEL_BRIDGE_URL') ?: '',PHP_URL_SCHEME) === 'https'
    && strlen(getenv('PH_PARCEL_BRIDGE_TOKEN') ?: '') >= 32;
$error = '';
$notice = $_SESSION['order_notice'] ?? '';
unset($_SESSION['order_notice']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canEdit) { http_response_code(403); exit('Only finance users can manage orders.'); }
    try {
        $action = $_POST['action'] ?? '';
        begin_posting($pdo);
        if ($action === 'create') {
            $channel = $_POST['channel'] ?? '';
            if (!in_array($channel,['social','offline','website'],true)) throw new DomainException('Choose an order channel.');
            $input = $_POST;
            $skus = $_POST['sku'] ?? [];
            $quantities = $_POST['quantity'] ?? [];
            if (!is_array($skus) || !is_array($quantities) || !$skus || count($skus) > 100 || array_keys($skus) !== array_keys($quantities)) {
                throw new DomainException('Add between 1 and 100 complete item rows.');
            }
            $input['items'] = [];
            foreach ($skus as $index => $sku) {
                $input['items'][] = ['sku'=>$sku,'quantity'=>$quantities[$index]];
            }
            if (($input['reference'] ?? '') === '') {
                $draft = $_POST['draft'] ?? '';
                if (!is_string($draft) || !preg_match('/^HM-[A-F0-9]{16}$/D',$draft)) {
                    throw new DomainException('Reload the order form and try again.');
                }
                $input['reference'] = $draft;
            }
            $id = order_create($pdo,$channel,$input);
        } else {
            $id = (int)($_POST['order_id'] ?? 0);
            $order = order_get($pdo,$id);
            if ($action === 'confirm' && $order['status'] === 'pending_confirmation') {
                order_post_stock($pdo,$order);
                order_status($pdo,$id,'ready');
                audit_record($pdo,'orders',$id,'update',['status'=>'ready']);
            } elseif ($action === 'cancel' && in_array($order['status'],['pending_confirmation','ready'],true)) {
                order_cancel($pdo,$order);
            } elseif ($action === 'book' && $bridgeReady) {
                order_reserve($pdo,$order);
                $pdo->commit();
                $parcel = order_send_to_bridge($order);
                begin_posting($pdo);
                order_finalize($pdo,order_get($pdo,$id),$parcel);
            } elseif ($action === 'check_booking' && $bridgeReady && $order['status'] === 'booking') {
                $pdo->commit();
                $parcel = order_send_to_bridge($order,true);
                begin_posting($pdo);
                order_finalize($pdo,order_get($pdo,$id),$parcel);
            } elseif ($action === 'track' && $bridgeReady && $order['status'] === 'booked') {
                $pdo->commit();
                $result = parcel_bridge_request(['action'=>'tracking','parcel_id'=>$order['parcel_id']]);
                if (($result['ok'] ?? false) !== true || ($result['parcel_id'] ?? null) !== $order['parcel_id']) {
                    throw new DomainException('Steadfast tracking could not be refreshed.');
                }
                $deliveryStatus = inventory_text($result['delivery_status'] ?? null,80,'delivery status');
                begin_posting($pdo);
                $stmt = $pdo->prepare('INSERT INTO parcel_tracking (order_id,delivery_status) VALUES (?,?)
                    ON DUPLICATE KEY UPDATE delivery_status=?,checked_at=CURRENT_TIMESTAMP');
                $stmt->execute([$id,$deliveryStatus,$deliveryStatus]);
            } elseif ($action === 'parcel') {
                $parcel = inventory_text($_POST['parcel_id'] ?? null,100,'Steadfast parcel ID');
                if ($order['status'] === 'ready') {
                    order_reserve($pdo,$order);
                    $order = order_get($pdo,$id);
                }
                order_finalize($pdo,$order,$parcel);
            } elseif ($action === 'receive_return') {
                order_receive_return($pdo,$order,$_POST);
            } elseif ($action === 'deposit') {
                office_deposit($pdo,$id,(int)$_POST['account'],(int)$_POST['revision']);
            } elseif ($action === 'settlement') {
                order_record_settlement($pdo,$order,$_POST);
            } elseif ($action === 'release' && $order['status'] === 'booking' && ($_POST['checked_courier'] ?? '') === '1') {
                $hold = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, booking_started_at, CURRENT_TIMESTAMP) FROM orders WHERE id=?");
                $hold->execute([$id]);
                if ((int)$hold->fetchColumn() < 120) throw new DomainException('Wait two minutes before reconciling an uncertain booking.');
                order_status($pdo,$id,'ready');
                audit_record($pdo,'orders',$id,'update',['status'=>'ready','reason'=>'Operator verified no courier parcel']);
            } else {
                throw new DomainException('That action is unavailable for the current order status.');
            }
        }
        $pdo->commit();
        $_SESSION['order_notice'] = match ($action) {
            'create' => 'Order saved.',
            'confirm' => 'Website order confirmed and stock deducted.',
            'cancel' => 'Order cancelled.',
            'book', 'check_booking', 'parcel' => 'Parcel recorded.',
            'track' => 'Courier tracking refreshed.',
            'receive_return' => 'Inspected return recorded.',
            'deposit'=>'COD posted to Finance.', 'settlement' => 'Settlement saved.',
            'release' => 'Booking marked ready.',
        };
        header('Location: orders.php?order='.$id,true,303);
        exit;
    } catch (Throwable $e) { $error = db_error($pdo,$e); }
}
$statuses = ['pending_confirmation'=>'Awaiting confirmation','ready'=>'Ready to book','booking'=>'Check courier','booked'=>'Booked','cancelled'=>'Cancelled'];
$channels = ['website'=>'Website','social'=>'Social media','offline'=>'Offline'];
$filter = $_GET['status'] ?? '';
$filter = is_string($filter) && isset($statuses[$filter]) ? $filter : '';
$list = $pdo->prepare('SELECT id,reference_no,channel,customer_name,cod_amount,status,parcel_id FROM orders WHERE (? = \'\' OR status=?) ORDER BY id DESC LIMIT 50');
$list->execute([$filter,$filter]);
$orders = $list->fetchAll(PDO::FETCH_ASSOC);
$selected = null;
$tracking = null;
$settlement = null;
$returnHistory = [];
if (isset($_GET['order']) || isset($id)) {
    try { $selected = order_get($pdo,(int)($id ?? $_GET['order'])); } catch (DomainException $e) { $error = $e->getMessage(); }
}
if ($selected && $selected['status'] === 'booked') {
    $stmt = $pdo->prepare('SELECT delivery_status,checked_at FROM parcel_tracking WHERE order_id=?');
    $stmt->execute([$selected['id']]);
    $tracking = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare('SELECT * FROM v_cod_reconciliation WHERE order_id=?');
    $stmt->execute([$selected['id']]);
    $settlement = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare('SELECT r.*,v.sku,replacement.sku AS replacement_sku FROM order_returns r
      JOIN inventory_variants v ON v.id=r.variant_id
      LEFT JOIN inventory_variants replacement ON replacement.id=r.replacement_variant_id
      WHERE r.order_id=? ORDER BY r.id DESC');
    $stmt->execute([$selected['id']]);
    $returnHistory = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
$catalog = $canEdit ? $pdo->query('SELECT id, sku, product_name AS product, colour, size, available FROM v_inventory_available ORDER BY product_name,colour,size')->fetchAll(PDO::FETCH_ASSOC) : [];
$previousItems = [];
if (isset($skus) && is_array($skus) && is_array($quantities ?? null)) {
    foreach (array_slice($skus,0,100,true) as $index => $sku) {
        $previousItems[] = ['sku'=>is_string($sku) ? $sku : '', 'quantity'=>is_scalar($quantities[$index] ?? null) ? (string)$quantities[$index] : '1'];
    }
}
$draft = isset($draft) && is_string($draft) && preg_match('/^HM-[A-F0-9]{16}$/D',$draft)
    ? $draft : 'HM-'.strtoupper(bin2hex(random_bytes(8)));
$items = $selected ? order_items($pdo,(int)$selected['id']) : [];
function order_escape($value): string { return htmlspecialchars(is_scalar($value) ? (string)$value : '',ENT_QUOTES,'UTF-8'); }
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Orders - PartnerHub</title>
  <link href="bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<main class="container py-4">
  <header class="overview-hero"><div><h1>Orders</h1><p>Manage customer orders and parcel bookings in one place.</p></div>
  <?php if ($canEdit): ?><a class="hero-action" href="#new-order">New order <?= ui_icon('arrow') ?></a><?php endif; ?></header>
  <?php if ($error): ?><p class="alert alert-danger mt-3" role="alert"><?= order_escape($error) ?></p><?php endif; ?>
  <?php if ($notice): ?><p class="alert alert-success mt-3" role="status"><?= order_escape($notice) ?></p><?php endif; ?>
  <p id="courier-progress" class="visually-hidden" role="status"></p>
  <?php if ($selected): ?>
  <section class="data-panel my-3">
    <header><h2><?= order_escape($selected['reference_no']) ?></h2><span class="order-status"><?= $statuses[$selected['status']] ?></span></header>
    <div class="px-3 pb-3">
      <dl class="order-details">
        <div><dt>Customer</dt><dd><?= order_escape($selected['customer_name']) ?></dd></div>
        <div><dt>Phone</dt><dd><?= order_escape($selected['phone']) ?></dd></div>
        <div><dt>Delivery address</dt><dd><?= order_escape($selected['address']) ?></dd></div>
        <div><dt>COD</dt><dd>BDT <?= number_format($selected['cod_amount'],2) ?></dd></div>
        <div><dt>Parcel ID</dt><dd><?= order_escape($selected['parcel_id'] ?? 'Pending') ?></dd></div>
        <?php if ($selected['status'] === 'booked'): ?>
          <div><dt>Courier status</dt><dd><?= order_escape($tracking['delivery_status'] ?? 'Awaiting tracking check') ?></dd></div>
          <?php if ($tracking): ?><div><dt>Last checked</dt><dd><?= order_escape($tracking['checked_at']) ?></dd></div><?php endif; ?>
        <?php endif; ?>
        <?php if ($selected['note'] !== ''): ?><div><dt>Note</dt><dd><?= order_escape($selected['note']) ?></dd></div><?php endif; ?>
      </dl>
      <ul><?php foreach ($items as $item): ?><li><?= order_escape($item['sku']) ?> &times; <?= (int)$item['quantity'] ?></li><?php endforeach; ?></ul>
      <?php if ($canEdit): ?>
      <form method="post" class="d-flex flex-wrap gap-2 align-items-end"><?= csrf_field() ?>
        <input type="hidden" name="order_id" value="<?= (int)$selected['id'] ?>">
        <?php if ($selected['status'] === 'pending_confirmation'): ?>
          <button class="btn btn-dark" name="action" value="confirm">Confirm website order</button>
        <?php endif; ?>
        <?php if (in_array($selected['status'],['pending_confirmation','ready'],true)): ?>
          <button class="btn btn-outline-secondary" name="action" value="cancel">Cancel order</button>
        <?php endif; ?>
        <?php if ($selected['status'] === 'ready' && $bridgeReady): ?>
          <button class="btn btn-dark" name="action" value="book">Book Steadfast parcel</button>
        <?php endif; ?>
        <?php if ($selected['status'] === 'booking' && $bridgeReady): ?>
          <button class="btn btn-dark" name="action" value="check_booking">Recover booked parcel</button>
        <?php endif; ?>
        <?php if ($selected['status'] === 'booked' && $bridgeReady): ?>
          <button class="btn btn-outline-primary" name="action" value="track">Refresh Steadfast tracking</button>
        <?php endif; ?>
      </form>
      <?php if (in_array($selected['status'],['ready','booking'],true)): ?>
        <?php if (!$bridgeReady): ?><p class="form-hint mt-3">Book the parcel through your usual Steadfast workflow, then enter its parcel ID here to update stock.</p><?php endif; ?>
        <form method="post" class="d-flex flex-wrap align-items-end gap-2 mt-3"><?= csrf_field() ?>
          <input type="hidden" name="order_id" value="<?= (int)$selected['id'] ?>">
          <label>Existing Steadfast parcel ID <input class="form-control" name="parcel_id" maxlength="100" required></label>
          <button class="btn btn-outline-primary" name="action" value="parcel">Record parcel</button>
        </form>
      <?php endif; ?>
      <?php if ($selected['status'] === 'booking'): ?>
        <form method="post" class="mt-3"><?= csrf_field() ?><input type="hidden" name="order_id" value="<?= (int)$selected['id'] ?>">
          <label><input type="checkbox" name="checked_courier" value="1" required> I checked Steadfast and no parcel was created.</label>
          <button class="btn btn-outline-secondary" name="action" value="release">Release stock hold</button>
        </form>
      <?php endif; endif; ?>
    </div>
  </section>
  <?php if ($selected['status'] === 'booked'): ?>
    <div class="inventory-actions my-3">
      <section class="data-panel">
        <header><h2>Returns and size exchanges</h2></header>
        <?php if (!$returnHistory): ?><p class="px-3">No inspected returns.</p><?php else: ?>
        <ul><?php foreach ($returnHistory as $entry): ?>
          <li><?= (int)$entry['quantity'] ?> × <?= order_escape($entry['sku']) ?> · <?= order_escape(ucfirst($entry['disposition'])) ?>
            <?php if ($entry['replacement_sku']): ?> · Exchanged for <?= order_escape($entry['replacement_sku']) ?><?php endif; ?></li>
        <?php endforeach; ?></ul>
        <?php endif; ?>
        <?php if ($canEdit): ?>
        <form method="post" class="inventory-form"><?= csrf_field() ?>
          <input type="hidden" name="order_id" value="<?= (int)$selected['id'] ?>">
          <input type="hidden" name="return_key" value="<?= bin2hex(random_bytes(16)) ?>">
          <label>Received SKU <select class="form-select" name="variant_id" required>
            <option value="">Select SKU</option><?php foreach ($items as $item): ?><option value="<?= (int)$item['variant_id'] ?>"><?= order_escape($item['sku']) ?></option><?php endforeach; ?>
          </select></label>
          <label>Quantity <input class="form-control" type="number" name="quantity" min="1" max="1000000" required></label>
          <label>Condition after inspection <select class="form-select" name="disposition" required>
            <option value="">Select condition</option><option value="sellable">Sellable</option><option value="damaged">Damaged</option>
          </select></label>
          <label>Replacement size <select class="form-select" name="replacement_id">
            <option value="">No exchange</option><?php foreach ($catalog as $variant): ?><option value="<?= (int)$variant['id'] ?>"><?= order_escape($variant['product'].' / '.$variant['colour'].' / '.$variant['size']) ?></option><?php endforeach; ?>
          </select></label>
          <div><button class="btn btn-dark" name="action" value="receive_return">Record inspected return</button></div>
        </form>
        <?php endif; ?>
      </section>
      <section class="data-panel" id="cod-reconciliation">
        <header><h2>COD reconciliation</h2></header>
        <?php if ($settlement): ?>
          <dl class="order-details px-3">
            <div><dt>Settlement</dt><dd><?= order_escape($settlement['reference_no']) ?> · <?= order_escape($settlement['settled_on']) ?></dd></div>
            <?php foreach (['expected'=>'Expected COD','collected'=>'Collected','fees'=>'Fees','settled'=>'Settled','collection_difference'=>'Collection difference','settlement_difference'=>'Settlement difference'] as $field=>$label): ?>
              <div><dt><?= $label ?></dt><dd>BDT <?= number_format($settlement[$field],2) ?></dd></div>
            <?php endforeach; ?>
          </dl>
          <?php if (money_cents($settlement['collection_difference']) || money_cents($settlement['settlement_difference'])): ?>
            <p class="alert alert-warning mx-3" role="status">Settlement mismatch. Check the courier statement.</p>
          <?php endif; ?>
        <?php endif; ?>
        <?php if (!empty($settlement['income_id'])): ?>
          <p class="m-3">Posted to Finance · Receipt #<?= (int)$settlement['income_id'] ?> · Settlement locked</p>
        <?php elseif ($canEdit): ?>
          <?php if($settlement): ?>
          <form method="post" class="m-3"><?=csrf_field()?>
          <input type="hidden" name="order_id" value="<?=$selected['id']?>"><input type="hidden" name="revision" value="<?=$settlement['revision']?>">
          <p>Post this receipt and courier fee once. Skip if entered manually. Posting locks the settlement.</p>
          <select name="account" required><option value="">Deposit into…</option><?php foreach($pdo->query('SELECT id,name FROM financial_accounts') as $acc):?><option value="<?=$acc['id']?>"><?=order_escape($acc['name'])?></option><?php endforeach?></select>
          <button class="btn btn-success" name="action" value="deposit">Post to Finance</button></form>
          <?php endif?>
          <?php if ($settlement): ?><details class="mx-3 mb-3"><summary class="mb-2">Correct settlement</summary><?php endif; ?>
          <form method="post" class="inventory-form"><?= csrf_field() ?>
            <input type="hidden" name="order_id" value="<?= (int)$selected['id'] ?>">
            <?php if ($settlement): ?><input type="hidden" name="revision" value="<?= (int)$settlement['revision'] ?>"><?php endif; ?>
            <label>Statement reference <input class="form-control" name="settlement_reference" maxlength="80" value="<?= order_escape($settlement['reference_no'] ?? '') ?>" required></label>
            <label>Settlement date <input class="form-control" type="date" name="settled_on" value="<?= order_escape($settlement['settled_on'] ?? '') ?>" required></label>
            <?php foreach (['collected'=>'Collected (BDT)','fees'=>'Fees (BDT)','settled'=>'Settled (BDT)'] as $field=>$label): ?>
              <label><?= $label ?> <input class="form-control" type="number" name="<?= $field ?>" min="0" max="9999999999.99" step="0.01" value="<?= order_escape($settlement[$field] ?? '') ?>" required></label>
            <?php endforeach; ?>
            <div class="align-self-end"><button class="btn btn-dark" name="action" value="settlement"><?= $settlement ? 'Save correction' : 'Record settlement' ?></button></div>
          </form>
          <?php if ($settlement): ?></details><?php endif; ?>
        <?php elseif (!$settlement): ?><p class="px-3">No settlement recorded.</p><?php endif; ?>
      </section>
    </div>
  <?php endif; ?>
  <?php endif; ?>
  <section class="data-panel my-3">
    <header><h2>Order queue</h2>
      <form method="get" class="d-flex gap-2"><select class="form-select form-select-sm" name="status" aria-label="Order status">
        <option value="">All statuses</option><?php foreach ($statuses as $value=>$label): ?><option value="<?= $value ?>" <?= $filter===$value?'selected':'' ?>><?= $label ?></option><?php endforeach; ?>
      </select><button class="btn btn-outline-secondary btn-sm">Filter</button></form>
    </header>
    <?php if (!$orders): ?><p class="px-3">No orders in this queue yet.</p><?php else: ?>
    <div class="table-scroll"><table class="table inventory-table order-queue-table" role="table">
      <thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">Reference</th><th scope="col" role="columnheader">Channel</th><th scope="col" role="columnheader">Customer</th><th scope="col" role="columnheader">Status</th><th scope="col" role="columnheader">Parcel ID</th></tr></thead>
      <tbody role="rowgroup">
      <?php foreach ($orders as $row): ?>
        <tr role="row">
          <th scope="row" role="rowheader"><a href="orders.php?order=<?= (int)$row['id'] ?>"><?= order_escape($row['reference_no']) ?></a></th>
          <td role="cell"><span class="order-column-label" aria-hidden="true">Channel</span><?= $channels[$row['channel']] ?></td>
          <td role="cell"><span class="order-column-label" aria-hidden="true">Customer</span><?= order_escape($row['customer_name']) ?></td>
          <td role="cell"><span class="order-column-label" aria-hidden="true">Status</span><?= $statuses[$row['status']] ?></td>
          <td role="cell"><span class="order-column-label" aria-hidden="true">Parcel ID</span><?= order_escape($row['parcel_id'] ?? 'Pending') ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </section>
  <?php if ($canEdit): ?>
  <section class="data-panel" id="new-order"><header><h2>New order</h2><a href="inventory.php">View SKUs <?= ui_icon('arrow') ?></a></header>
    <div class="order-intake">
      <label for="order-paste">Paste customer order text</label>
      <textarea id="order-paste" class="form-control" rows="4" maxlength="10000" placeholder="Paste the customer's Bangla or English order message"></textarea>
      <button class="btn btn-dark" id="apply-order-text" type="button">Parse order</button>
      <p id="order-paste-status" role="status" class="form-hint"></p>
    </div>
    <h3 class="order-review-title">Review and edit</h3>
    <form method="post" class="inventory-form order-form"><?= csrf_field() ?><input type="hidden" name="action" value="create">
      <input type="hidden" name="draft" value="<?= order_escape($draft) ?>">
      <label>Customer name <input class="form-control" name="customer_name" maxlength="100" value="<?= order_escape($_POST['customer_name'] ?? '') ?>" required></label>
      <label>Phone number <input class="form-control" type="tel" name="phone" maxlength="30" value="<?= order_escape($_POST['phone'] ?? '') ?>" required></label>
      <label class="order-lines">Full address <textarea class="form-control" name="address" maxlength="255" rows="2" required><?= order_escape($_POST['address'] ?? '') ?></textarea></label>
      <fieldset class="order-lines">
        <legend>Items ordered</legend>
        <div id="order-item-rows"></div>
        <?php if (!$catalog): ?><p class="form-hint">Add product variants in Master Inventory before creating an order.</p><?php endif; ?>
        <button class="btn btn-outline-primary btn-sm" type="button" id="add-order-item">+ Add item</button>
      </fieldset>
      <label>COD amount / total to collect (BDT) <input class="form-control" type="number" name="cod_amount" min="0" step="0.01" value="<?= order_escape($_POST['cod_amount'] ?? '') ?>" required></label>
      <label>Invoice no. (optional) <input class="form-control" name="reference" maxlength="80" value="<?= order_escape($_POST['reference'] ?? '') ?>"></label>
      <label>Channel <select class="form-select" name="channel"><?php foreach ($channels as $key=>$label): ?><option value="<?= $key ?>" <?= ($_POST['channel'] ?? 'social')===$key?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
      <label class="order-lines">Note (optional) <textarea class="form-control" name="note" rows="2" maxlength="500"><?= order_escape($_POST['note'] ?? '') ?></textarea></label>
      <button class="btn btn-dark" <?= !$catalog ? 'disabled' : '' ?>>Save order</button>
    </form>
    <template id="order-item-template">
      <div class="order-item-row">
        <label>Product / colour <select class="form-select order-product" required><option value="">Select product</option></select></label>
        <label>Size <select class="form-select order-size" name="sku[]" required></select></label>
        <label>Qty <input class="form-control" name="quantity[]" type="number" min="1" max="1000000" required></label>
        <button class="btn btn-outline-secondary remove-order-item" type="button" aria-label="Remove item">&times;</button>
        <small class="order-item-hint"></small>
      </div>
    </template>
    <script type="application/json" id="order-catalog"><?= json_encode($catalog, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <script type="application/json" id="order-previous-items"><?= json_encode($previousItems, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
  </section>
  <?php endif; ?>
</main>
<script src="office.js" defer></script><script src="order-paste.js?v=4" defer></script></body>
</html>

