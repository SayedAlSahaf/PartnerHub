<?php
require_once __DIR__ . '/storefront.php';

function inventory_text($value, int $limit, string $label): string {
    if (!is_string($value) || trim($value) === '' || strlen(trim($value)) > $limit) {
        throw new DomainException("Enter a valid $label (up to $limit bytes).");
    }
    return trim($value);
}

function inventory_number($value, int $minimum = 1): int {
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum, 'max_range' => 1000000]]);
    if ($number === false) {
        throw new DomainException("Enter a whole number between $minimum and 1,000,000.");
    }
    return $number;
}

// Call inside a transaction after begin_posting() so competing sales see the latest committed stock.
function post_inventory(PDO $pdo, int $variant, string $kind, string $channel, string $ref, int $delta, ?int $item = null): void {
    $stock = $pdo->prepare('SELECT available FROM v_inventory_available WHERE id = ?');
    $stock->execute([$variant]);
    $onHand = $stock->fetchColumn();
    if ($onHand === false) {
        throw new DomainException('Choose an existing SKU.');
    }
    $duplicate = $pdo->prepare('SELECT id FROM inventory_movements WHERE variant_id=? AND kind=? AND channel=? AND reference_no=?');
    $duplicate->execute([$variant, $kind, $channel, $ref]);
    if ($duplicate->fetchColumn()) {
        throw new DomainException('This SKU and reference have already been recorded for that action and channel.');
    }
    if ((int) $onHand + $delta < 0) {
        throw new DomainException('Insufficient stock. Available quantity: ' . $onHand . '.');
    }
    if ($kind === 'return') {
        $sale = $pdo->prepare("SELECT -quantity_delta FROM inventory_movements WHERE variant_id=? AND kind='sale' AND channel=? AND reference_no=?");
        $sale->execute([$variant, $channel, $ref]);
        if ((int) $sale->fetchColumn() < $delta) {
            throw new DomainException('The return must match an existing sale and cannot exceed its quantity.');
        }
    }
    $stmt = $pdo->prepare('INSERT INTO inventory_movements (variant_id,kind,channel,reference_no,quantity_delta,invoice_item_id,created_by) VALUES (?,?,?,?,?,?,?)');
    $stmt->execute([$variant,$kind,$channel,$ref,$delta,$item,$_SESSION['user_id']]);
    audit_record($pdo, 'inventory_movements', (int) $pdo->lastInsertId(), 'create',
        ['variant_id' => $variant, 'kind' => $kind, 'channel' => $channel, 'reference' => $ref, 'quantity_delta' => $delta]);
    if (getenv('PH_STOREFRONT_WEBHOOK_URL')) {
        $stmt = $pdo->prepare('SELECT sku,on_hand FROM v_inventory_stock WHERE id=?');
        $stmt->execute([$variant]);
        $snapshot = $stmt->fetch(PDO::FETCH_ASSOC);
        storefront_enqueue($pdo,'inventory.changed',['sku'=>$snapshot['sku'],'on_hand'=>(int)$snapshot['on_hand']]);
    }
}


// Keep generated codes stable across environments while allowing names in any script.
function inventory_sku(string $product, string $colour, string $size): string {
    $parts = implode('-',[$product,$colour,$size]);
    $readable = trim(preg_replace('/[^A-Z0-9]+/','-',strtoupper($parts)),'-');
    $suffix = strtoupper(substr(hash('sha256',json_encode([$product,$colour,$size],JSON_THROW_ON_ERROR)),0,10));
    return ($readable === '' ? 'SKU' : substr($readable,0,52)) . '-' . $suffix;
}


// Flatten the colour groups before any inventory records are inserted.
function inventory_colour_rows(array $form): array {
    $colours = $form['colour'] ?? [];
    if (is_string($colours)) {
        $colours = [$colours];
        foreach (['size','opening','reorder','sku'] as $field) $form[$field] = [$form[$field] ?? []];
    }
    if (!is_array($colours) || !$colours || count($colours) > 20) {
        throw new DomainException('Enter between 1 and 20 colours.');
    }
    $rows = [];
    foreach ($colours as $index => $value) {
        $colour = inventory_text($value,48,'colour');
        $sizes = $form['size'][$index] ?? [];
        if (!is_array($sizes) || !$sizes || count($rows) + count($sizes) > 40) {
            throw new DomainException('Add at least one size per colour, up to 40 size rows in total.');
        }
        foreach ($sizes as $row => $size) {
            $rows[] = [$colour,$size,$form['sku'][$index][$row] ?? '',$form['opening'][$index][$row] ?? null,$form['reorder'][$index][$row] ?? null];
        }
    }
    return $rows;
}

