<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/inventory.php';

$canEdit = in_array($_SESSION['role'], ['admin','finance'], true);
$channels = ['website' => 'Website', 'offline' => 'Offline', 'social' => 'Social media'];
$actions = ['return' => 'Customer return', 'damage' => 'Remove damaged stock', 'adjust_in' => 'Stock correction (+)', 'adjust_out' => 'Stock correction (-)'];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canEdit) {
        http_response_code(403);
        exit('Only finance users can update inventory.');
    }
    try {
        begin_posting($pdo);
        switch ($_POST['action'] ?? '') {
            case 'create':
                $product = inventory_text($_POST['product'] ?? null, 120, 'product name');
                $variantsToAdd = inventory_colour_rows($_POST);
                $check = $pdo->prepare('SELECT id FROM inventory_variants WHERE sku=? OR (product_name=? AND colour=? AND size=?)');
                $insert = $pdo->prepare('INSERT INTO inventory_variants (sku,product_name,colour,size,reorder_level) VALUES (?,?,?,?,?)');
                foreach ($variantsToAdd as [$colour,$value,$code,$count,$threshold]) {
                    $size = inventory_text($value, 32, 'size');
                    if ($code === '') {
                        $label = inventory_sku($product, $colour, $size);
                    } else {
                        $label = strtoupper(inventory_text($code, 64, 'SKU'));
                    }
                    $reorder = inventory_number($threshold, 0);
                    $opening = inventory_number($count, 0);
                    $check->execute([$label,$product,$colour,$size]);
                    if ($check->fetchColumn()) {
                        throw new DomainException('The SKU or variant for ' . $colour . ' / ' . $size . ' already exists. No sizes were added.');
                    }
                    $insert->execute([$label,$product,$colour,$size,$reorder]);
                    $variant = (int)$pdo->lastInsertId();
                    audit_record($pdo,'inventory_variants',$variant,'create',['sku'=>$label]);
                    if ($opening > 0) post_inventory($pdo,$variant,'opening','internal','Opening count',$opening);
                }
                break;
            case 'movement':
                $kind = $_POST['kind'] ?? '';
                if (!is_string($kind) || !isset($actions[$kind])) {
                    throw new DomainException('Choose a stock action.');
                }
                $channel = $kind === 'return' ? ($_POST['channel'] ?? '') : 'internal';
                if ($channel !== 'internal' && (!is_string($channel) || !isset($channels[$channel]))) {
                    throw new DomainException('Choose a sales channel.');
                }
                $ref = inventory_text($_POST['reference'] ?? null, $kind === 'damage' ? 92 : 100, 'order or adjustment reference');
                if ($kind === 'return' && preg_match('/^PH-ORDER-[0-9]+$/iD',$ref)) {
                    throw new DomainException('Open the order to record and inspect this return.');
                }
                if ($kind === 'damage') {
                    $kind = 'adjust_out';
                    $ref = 'Damage: '.$ref;
                } elseif ($channel === 'internal' && preg_match('/^(PH-RETURN-[0-9]+$|Damage: )/iD',$ref)) {
                    throw new DomainException('Use a different adjustment reference or choose Remove damaged stock.');
                }
                $quantity = inventory_number($_POST['quantity'] ?? null);
                $variant = filter_var($_POST['variant'] ?? null, FILTER_VALIDATE_INT);
                $delta = $kind === 'adjust_out' ? -$quantity : $quantity;
                post_inventory($pdo, (int) $variant, $kind, $channel, $ref, $delta);
                break;
            case 'receipt':
                $item = filter_var($_POST['item'] ?? null, FILTER_VALIDATE_INT);
                $variant = filter_var($_POST['variant'] ?? null, FILTER_VALIDATE_INT);
                $stmt = $pdo->prepare('SELECT l.id,l.quantity FROM purchase_invoice_items l LEFT JOIN inventory_movements m ON m.invoice_item_id=l.id WHERE l.id=? AND m.id IS NULL');
                $stmt->execute([$item]);
                $line = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$line) {
                    throw new DomainException('Choose an invoice line that has not been received.');
                }
                post_inventory($pdo, (int) $variant, 'receipt', 'supplier', 'Invoice line ' . $line['id'], (int) $line['quantity'], (int) $line['id']);
                break;
            default:
                throw new DomainException('Choose an inventory action.');
        }
        $pdo->commit();
        header('Location: inventory.php?saved=1', true, 303);
        exit;
    } catch (Throwable $e) {
        $error = db_error($pdo, $e);
    }
}

$variants = $pdo->query('SELECT * FROM v_inventory_available ORDER BY product_name,colour,size,sku')->fetchAll(PDO::FETCH_ASSOC);
$stockGroups = [];
foreach ($variants as $variant) {
    $stockGroups[$variant['product_name']][$variant['colour']][$variant['size']] = $variant;
}
$lowStock = count(array_filter($variants, static fn($v) => $v['available'] > 0 && $v['available'] <= $v['reorder_level']));
$outOfStock = count(array_filter($variants, static fn($v) => $v['available'] <= 0));
$history = $pdo->query('SELECT m.*,v.sku FROM inventory_movements m JOIN inventory_variants v ON v.id=m.variant_id ORDER BY m.id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
$receivable = $canEdit ? $pdo->query('SELECT l.id,l.description,l.quantity,i.invoice_no,s.name FROM purchase_invoice_items l JOIN purchase_invoices i ON i.id=l.invoice_id JOIN suppliers s ON s.id=i.supplier_id LEFT JOIN inventory_movements m ON m.invoice_item_id=l.id WHERE m.id IS NULL ORDER BY l.id DESC')->fetchAll(PDO::FETCH_ASSOC) : [];
$labels = $actions + ['sale'=>'Sale','opening'=>'Opening stock','receipt'=>'Supplier receipt'];
$channelNames = $channels + ['supplier'=>'Supplier','internal'=>'Internal'];
$colourOptions = array_unique(array_merge(['Black','White'],array_column($variants,'colour')));
$colourDrafts = [['colour'=>'','rows'=>[['M',0,0,''],['L',0,0,''],['XL',0,0,'']]]];
if ($error && ($_POST['action'] ?? '') === 'create' && is_array($_POST['colour'] ?? null)) {
    $postedDrafts = [];
    foreach (array_slice($_POST['colour'],0,20,true) as $key => $colour) {
        $rows = [];
        foreach (array_slice((array)($_POST['size'][$key] ?? []),0,40,true) as $row => $size) {
            $values = [$size,$_POST['opening'][$key][$row] ?? 0,$_POST['reorder'][$key][$row] ?? 0,$_POST['sku'][$key][$row] ?? ''];
            $rows[] = array_map(static fn($value) => is_scalar($value) ? $value : '',$values);
        }
        if ($rows) $postedDrafts[] = ['colour'=>is_string($colour) ? $colour : '', 'rows'=>$rows];
    }
    if ($postedDrafts) $colourDrafts = $postedDrafts;
}
function inventory_escape($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function inventory_variant_options(array $variants): void {
    foreach ($variants as $v) {
        printf('<option value="%d">%s</option>', $v['id'], inventory_escape($v['sku'] . ' / ' . $v['product_name'] . ' / ' . $v['colour'] . ' / ' . $v['size']));
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Master Inventory - PartnerHub</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<main class="container py-4 inventory-page">
  <header class="overview-hero">
    <div><h1>Master inventory</h1><p>See available stock by product, colour and size.</p></div>
    <?php if ($canEdit): ?><div class="d-flex flex-wrap gap-2"><a class="hero-action" href="#stock-actions">Update stock <?= ui_icon('arrow') ?></a><a class="hero-action" href="orders.php">Orders <?= ui_icon('arrow') ?></a></div><?php endif; ?>
  </header>
  <?php if ($error): ?><p class="alert alert-danger mt-3" role="alert"><?= inventory_escape($error) ?></p><?php elseif (isset($_GET['saved'])): ?><p class="alert alert-success mt-3" role="status">Inventory saved.</p><?php endif; ?>
  <section class="metric-grid" aria-label="Stock summary">
    <div class="metric"><span class="metric-label">On hand</span><strong><?= array_sum(array_column($variants,'on_hand')) ?></strong></div>
    <div class="metric"><span class="metric-label">Available</span><strong><?= array_sum(array_column($variants,'available')) ?></strong></div>
    <div class="metric"><span class="metric-label">Low-stock variants</span><strong><?= $lowStock ?></strong></div>
    <div class="metric"><span class="metric-label">Out-of-stock variants</span><strong><?= $outOfStock ?></strong></div>
  </section>
  <section class="data-panel my-3">
    <header><h2>Stock overview</h2><span><?= count($stockGroups) ?> products &middot; <?= count($variants) ?> variants</span></header>
    <?php if (!$variants): ?><p class="px-3">Add your first product colour and its opening counts by size.</p><?php else: ?>
      <div class="stock-filter px-3 pb-3">
        <label>Search products <input type="search" class="form-control" id="stock-search" placeholder="Product name"></label>
        <label>Stock status <select class="form-select" id="stock-filter"><option value="">All stock</option><option value="low">Low stock</option><option value="out">Out of stock</option></select></label>
      </div>
      <p class="form-hint px-3 pb-2">Cells show units available. Amber means low stock, red means out of stock.</p>
      <div class="stock-matrices">
      <?php foreach ($stockGroups as $product => $colours):
        $sizes = array_unique(array_merge(...array_map('array_keys',array_values($colours))));
        $sizeOrder = ['XS'=>0,'S'=>1,'M'=>2,'L'=>3,'XL'=>4,'XXL'=>5,'2XL'=>5,'XXXL'=>6,'3XL'=>6];
        usort($sizes, static fn($a,$b) =>
            (($sizeOrder[strtoupper((string)$a)] ?? 99) <=> ($sizeOrder[strtoupper((string)$b)] ?? 99))
            ?: strnatcasecmp((string)$a,(string)$b));
        $productVariants = array_merge(...array_map('array_values',array_values($colours)));
      ?>
        <article class="stock-matrix" data-stock-product="<?= inventory_escape($product) ?>">
          <header><h3><?= inventory_escape($product) ?></h3><small><?= array_sum(array_column($productVariants,'available')) ?> available</small></header>
          <div class="table-scroll"><table class="table inventory-table">
            <thead><tr><th scope="col">Colour</th><?php foreach ($sizes as $size): ?><th scope="col"><?= inventory_escape($size) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ($colours as $colour => $sizeVariants): ?>
              <tr><th scope="row"><?= inventory_escape($colour) ?></th>
              <?php foreach ($sizes as $size):
                  $v = $sizeVariants[$size] ?? null;
                  $status = $v === null ? '' : ($v['available'] <= 0 ? 'out' : ($v['available'] <= $v['reorder_level'] ? 'low' : ''));
              ?>
                <td><?php if ($v): ?><span class="stock-count" data-stock-status="<?= $status ?>" <?= $status ? 'aria-label="' . (int)$v['available'] . ' available, ' . ($status === 'low' ? 'low stock' : 'out of stock') . '"' : '' ?>><?= (int)$v['available'] ?></span><?php else: ?><span aria-label="Size unavailable">&mdash;</span><?php endif; ?></td>
              <?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        </article>
      <?php endforeach; ?>
      </div>
      <p id="stock-no-match" class="px-3" hidden>No products match your filters.</p>
      <details class="m-3"><summary>View SKUs and stock counts</summary>
         <div class="table-scroll mt-2"><table class="table inventory-table">
           <thead><tr><th>SKU</th><th>Product</th><th>Colour</th><th>Size</th><th>On hand</th><th>Held</th><th>Available</th></tr></thead>
           <tbody><?php foreach ($variants as $v): ?>
             <tr><th scope="row"><?= inventory_escape($v['sku']) ?></th><td><?= inventory_escape($v['product_name']) ?></td><td><?= inventory_escape($v['colour']) ?></td><td><?= inventory_escape($v['size']) ?></td><td><?= (int)$v['on_hand'] ?></td><td><?= (int)$v['reserved'] ?></td><td><?= (int)$v['available'] ?></td></tr>
           <?php endforeach; ?></tbody>
         </table></div>
      </details>
    <?php endif; ?>
  </section>

  <?php if ($canEdit): ?>
  <div id="stock-actions" class="inventory-actions">
    <section class="data-panel stock-setup"><header><h2>Add product sizes</h2></header>
      <form method="post" class="inventory-form"><?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <label>Product <input class="form-control" name="product" maxlength="120" value="<?= inventory_escape(is_string($_POST['product'] ?? null) ? $_POST['product'] : '') ?>" required></label>
        <div class="order-lines" id="stock-colours">
          <?php foreach ($colourDrafts as $index => $draft): ?>
          <fieldset class="stock-colour">
            <legend>Colour variant</legend>
            <div class="d-flex flex-wrap align-items-end gap-2 mb-2">
              <label>Colour <input class="form-control" name="colour[<?= $index ?>]" list="stock-colour-options" maxlength="48" value="<?= inventory_escape($draft['colour']) ?>" placeholder="Select or type a colour" required></label>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-remove-colour>Remove colour</button>
              <output class="stock-colour-total" aria-live="polite"></output>
            </div>
            <div class="stock-size-rows">
              <?php foreach ($draft['rows'] as [$size,$opening,$reorder,$sku]): ?>
              <div class="stock-size-row">
                <label>Size <input class="form-control" name="size[<?= $index ?>][]" maxlength="32" value="<?= inventory_escape($size) ?>" required></label>
                <label>Opening stock <input class="form-control" name="opening[<?= $index ?>][]" type="number" min="0" max="1000000" value="<?= inventory_escape($opening) ?>" required></label>
                <label>Low-stock alert at <input class="form-control" name="reorder[<?= $index ?>][]" type="number" min="0" max="1000000" value="<?= inventory_escape($reorder) ?>" required></label>
                <label>SKU (optional) <input class="form-control" name="sku[<?= $index ?>][]" maxlength="64" value="<?= inventory_escape($sku) ?>"></label>
                <button type="button" class="btn btn-outline-secondary" data-remove-size aria-label="Remove size">&times;</button>
              </div>
              <?php endforeach; ?>
            </div>
            <button type="button" class="btn btn-outline-primary btn-sm" data-add-size>+ Add size</button>
          </fieldset>
          <?php endforeach; ?>
        </div>
        <datalist id="stock-colour-options">
          <?php foreach ($colourOptions as $option): ?><option value="<?= inventory_escape($option) ?>"><?php endforeach; ?>
        </datalist>
        <div class="order-lines d-flex flex-wrap align-items-center gap-3">
          <button type="button" class="btn btn-outline-primary" id="add-stock-colour">+ Add colour</button>
          <output id="stock-total" aria-live="polite"></output>
        </div>
        <p class="form-hint">Leave SKU blank to generate it, or enter the existing website SKU for that variant.</p>
        <button class="btn btn-dark" type="submit">Save product variants</button>
      </form>
    </section>
    <?php if ($variants): ?>
    <section class="data-panel"><header><h2>Returns, damage and stock corrections</h2></header>
      <form method="post" class="inventory-form"><?= csrf_field() ?>
        <input type="hidden" name="action" value="movement">
        <label>SKU <select class="form-select" name="variant" required><option value="">Select a SKU</option><?php inventory_variant_options($variants); ?></select></label>
        <label>Action <select class="form-select" name="kind"><?php foreach ($actions as $value => $label): ?><option value="<?= $value ?>"><?= $label ?></option><?php endforeach; ?></select></label>
        <label>Sales channel <select class="form-select" name="channel"><?php foreach ($channels as $value => $label): ?><option value="<?= $value ?>"><?= $label ?></option><?php endforeach; ?></select></label>
        <label>Quantity <input class="form-control" name="quantity" type="number" min="1" max="1000000" required></label>
        <label>Reference <input class="form-control" name="reference" maxlength="100" required></label>
        <p class="form-hint">Record current sales and returns in Orders. For earlier manual sales, use the reference and channel from stock history.</p>
        <button class="btn btn-dark" type="submit">Save stock change</button>
      </form>
    </section>
    <section class="data-panel"><header><h2>Receive supplier stock</h2><a href="suppliers.php#supplier-invoice">Add invoice <?= ui_icon('arrow') ?></a></header>
      <?php if (!$receivable): ?><p class="px-3">Add a supplier invoice with item lines to receive stock.</p><?php else: ?>
      <form method="post" class="inventory-form"><?= csrf_field() ?>
        <input type="hidden" name="action" value="receipt">
        <label>Invoice line <select class="form-select" name="item" required><option value="">Select a line</option>
          <?php foreach ($receivable as $line): ?><option value="<?= $line['id'] ?>"><?= inventory_escape($line['name'] . ' / ' . $line['invoice_no'] . ' / ' . $line['description'] . ' / ' . $line['quantity'] . ' units') ?></option><?php endforeach; ?>
        </select></label>
        <label>SKU <select class="form-select" name="variant" required><option value="">Select a SKU</option><?php inventory_variant_options($variants); ?></select></label>
        <p class="form-hint">Record a receipt when all units on this invoice line have arrived. Use one invoice line per SKU.</p>
        <button class="btn btn-dark" type="submit">Receive stock</button>
      </form>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <section class="data-panel mt-3">
    <header><h2>Recent stock movements</h2><span>Latest 50</span></header>
    <?php if (!$history): ?><p class="px-3">No movements recorded yet.</p><?php else: ?>
      <div class="table-scroll"><table class="table inventory-table">
        <thead><tr><th>Date</th><th>SKU</th><th>Action</th><th>Channel</th><th>Reference</th><th>Units</th></tr></thead>
        <tbody><?php foreach ($history as $m):
          $movementLabel = $m['kind'] === 'adjust_out' && str_starts_with($m['reference_no'],'Damage: ') ? 'Damaged stock removed' : $labels[$m['kind']]; ?>
          <tr><td><?= inventory_escape($m['created_at']) ?></td><td><?= inventory_escape($m['sku']) ?></td><td><?= $movementLabel ?></td><td><?= $channelNames[$m['channel']] ?></td><td><?= inventory_escape($m['reference_no']) ?></td><td><?= sprintf('%+d', $m['quantity_delta']) ?></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
    <?php endif; ?>
  </section>
</main>
<script src="inventory-sizes.js?v=3" defer></script>
</body>
</html>

