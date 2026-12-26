<?php
require_once __DIR__ . '/storefront.php';

require_once __DIR__.'/office.php';
function order_create(PDO $pdo, string $channel, array $input): int {
    $ref = inventory_text($input['reference'] ?? null, 80, 'order reference');
    $name = inventory_text($input['customer_name'] ?? null, 100, 'customer name');
    $phone = inventory_text($input['phone'] ?? null, 30, 'phone number');
    $address = inventory_text($input['address'] ?? null, 255, 'delivery address');
    $note = ($input['note'] ?? '') === '' ? '' : inventory_text($input['note'], 500, 'order note');
    $cod = input_amount($input['cod_amount'] ?? null, true);
    $items = $input['items'] ?? null;
    if (!is_array($items) || !$items || count($items) > 100) {
        throw new DomainException('Enter between 1 and 100 SKU lines.');
    }
    $find = $pdo->prepare('SELECT id FROM inventory_variants WHERE sku=?');
    $lines = [];
    foreach ($items as $item) {
        if (!is_array($item)) throw new DomainException('Enter a SKU and quantity for each line.');
        $sku = inventory_text($item['sku'] ?? null, 64, 'SKU');
        $quantity = inventory_number($item['quantity'] ?? null);
        $find->execute([$sku]);
        $id = $find->fetchColumn();
        if (!$id) throw new DomainException('Unknown SKU: ' . $sku);
        if (isset($lines[$id])) throw new DomainException('Enter each SKU once per order.');
        $lines[$id] = $quantity;
    }
    ksort($lines);
    $existing = $pdo->prepare('SELECT * FROM orders WHERE channel=? AND reference_no=?');
    $existing->execute([$channel,$ref]);
    $order = $existing->fetch(PDO::FETCH_ASSOC);
    if ($order) {
        $saved = order_items($pdo, (int) $order['id']);
        $savedLines = array_map('intval',array_column($saved,'quantity','variant_id'));
        if ($savedLines !== $lines || [$order['customer_name'],$order['phone'],$order['address'],$order['cod_amount'],$order['note']] !== [$name,$phone,$address,$cod,$note]) {
            throw new DomainException('That order reference is already used with different details.');
        }
        return (int) $order['id'];
    }
    $status = $channel === 'website' ? 'pending_confirmation' : 'ready';
    $mobile = office_mobile($phone);
    $contact = $pdo->prepare('SELECT id FROM customers WHERE mobile=?');
    $contact->execute([$mobile]);
    $customer = $contact->fetchColumn();
    if (!$customer) {
        $pdo->prepare('INSERT INTO customers(mobile) VALUES (?)')->execute([$mobile]);
        $customer = $pdo->lastInsertId();
    }
    $stmt = $pdo->prepare('INSERT INTO orders (customer_id,channel,reference_no,customer_name,phone,address,cod_amount,status,note) VALUES (?,?,?,?,?,?,?,?,?)');
    $stmt->execute([$customer,$channel,$ref,$name,$phone,$address,$cod,$status,$note]);
    $id = (int) $pdo->lastInsertId();
    $insert = $pdo->prepare('INSERT INTO order_items (order_id,variant_id,quantity) VALUES (?,?,?)');
    foreach ($lines as $variant => $quantity) $insert->execute([$id,$variant,$quantity]);
    storefront_order_changed($pdo,$id,$status);
    return $id;
}

function order_items(PDO $pdo, int $id): array {
    $stmt = $pdo->prepare("SELECT i.variant_id,i.quantity,v.sku,m.id AS sale_id
        FROM order_items i JOIN inventory_variants v ON v.id=i.variant_id
        JOIN orders o ON o.id=i.order_id
        LEFT JOIN inventory_movements m ON m.variant_id=i.variant_id AND m.kind='sale'
          AND m.channel=o.channel AND m.reference_no=CONCAT('PH-ORDER-',o.id)
        WHERE i.order_id=? ORDER BY i.variant_id");
    $stmt->execute([$id]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function order_get(PDO $pdo, int $id): array {
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE id=?');
    $stmt->execute([$id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) throw new DomainException('Order was not found.');
    return $order;
}

function order_status(PDO $pdo, int $id, string $status): void {
    $stmt = $pdo->prepare('UPDATE orders SET status=? WHERE id=?');
    $stmt->execute([$status,$id]);
    storefront_order_changed($pdo,$id,$status);
}

function order_post_stock(PDO $pdo, array $order): void {
    $id = (int)$order['id'];
    foreach (order_items($pdo,$id) as $item) {
        if ($item['sale_id'] === null) {
            post_inventory($pdo,(int)$item['variant_id'],'sale',$order['channel'],'PH-ORDER-'.$id,-(int)$item['quantity']);
        }
    }
}

function order_cancel(PDO $pdo, array $order): void {
    $id = (int)$order['id'];
    foreach (order_items($pdo,$id) as $item) {
        if ($item['sale_id'] !== null) {
            post_inventory($pdo,(int)$item['variant_id'],'return',$order['channel'],'PH-ORDER-'.$id,(int)$item['quantity']);
        }
    }
    order_status($pdo,$id,'cancelled');
    audit_record($pdo,'orders',$id,'update',['status'=>'cancelled']);
}

function order_reserve(PDO $pdo, array $order): void {
    if ($order['status'] !== 'ready') throw new DomainException('Only a ready order can start booking.');
    $stock = $pdo->prepare('SELECT available FROM v_inventory_available WHERE id=?');
    foreach (order_items($pdo,(int)$order['id']) as $item) {
        if ($item['sale_id'] !== null) continue;
        $stock->execute([$item['variant_id']]);
        if ((int)$stock->fetchColumn() < (int)$item['quantity']) throw new DomainException('Insufficient available stock for ' . $item['sku'] . '.');
    }
    $stmt = $pdo->prepare("UPDATE orders SET status='booking',booking_started_at=CURRENT_TIMESTAMP WHERE id=?");
    $stmt->execute([$order['id']]);
    storefront_order_changed($pdo,(int)$order['id'],'booking');
}

function order_finalize(PDO $pdo, array $order, string $parcel): void {
    if ($order['status'] === 'booked' && $order['parcel_id'] === $parcel) return;
    if ($order['status'] !== 'booking') throw new DomainException('Only a booking in progress can receive a parcel ID.');
    $id = (int)$order['id'];
    $check = $pdo->prepare('SELECT id FROM orders WHERE parcel_id=?');
    $check->execute([$parcel]);
    if ($check->fetchColumn()) throw new DomainException('This parcel ID is already linked to another order.');
    $stmt = $pdo->prepare("UPDATE orders SET status='booked', parcel_id=?, booked_at=CURRENT_TIMESTAMP WHERE id=?");
    $stmt->execute([$parcel,$id]);
    order_post_stock($pdo,$order);
    audit_record($pdo,'orders',$id,'update',['status'=>'booked','parcel_id'=>$parcel]);
    storefront_order_changed($pdo,$id,'booked');
}


// The configured bridge must deduplicate the stable booking key and return its real courier parcel ID.
function order_send_to_bridge(array $order, bool $statusOnly = false): string {
    $key = 'PH-ORDER-'.$order['id'];
    $result = parcel_bridge_request([
        'booking_key'=>$key, 'invoice'=>$key, 'status_only'=>$statusOnly,
        'recipient_name'=>$order['customer_name'], 'recipient_phone'=>$order['phone'],
        'recipient_address'=>$order['address'], 'cod_amount'=>$order['cod_amount'],
    ]);
    if (($result['booking_key'] ?? null) !== $key || ($result['ok'] ?? null) !== true) {
        throw new DomainException('Courier booking could not be verified. Stock is held where applicable. Check Steadfast before recording the parcel or releasing the hold.');
    }
    return inventory_text($result['parcel_id'] ?? null,100,'parcel ID');
}

function parcel_bridge_request(array $payload): array {
    $url = getenv('PH_PARCEL_BRIDGE_URL');
    $token = getenv('PH_PARCEL_BRIDGE_TOKEN');
    if (!$url || parse_url($url,PHP_URL_SCHEME) !== 'https' || !$token || strlen($token) < 32) {
        throw new DomainException('The Apps Script booking bridge is not configured.');
    }
    $payload['token'] = $token;
    // Apps Script can redirect its response to a Google content host. Follow it as a GET, without the payload.
    $context = stream_context_create(['http'=>[
        'method'=>'POST','header'=>"Content-Type: application/json\r\n",'content'=>json_encode($payload,JSON_THROW_ON_ERROR),
        'timeout'=>12,'follow_location'=>0,'ignore_errors'=>true,
    ]]);
    $body = @file_get_contents($url,false,$context,0,65537);
    $status = $http_response_header[0] ?? '';
    if (preg_match('/^HTTP\/\S+ (302|303)\b/',$status)) {
        foreach ($http_response_header as $header) {
            if (stripos($header,'Location: ') !== 0) continue;
            $location = trim(substr($header,10));
            if (parse_url($location,PHP_URL_SCHEME) !== 'https' || parse_url($location,PHP_URL_HOST) !== 'script.googleusercontent.com') break;
            $get = stream_context_create(['http'=>['timeout'=>12,'follow_location'=>0]]);
            $body = @file_get_contents($location,false,$get,0,65537);
            break;
        }
    }
    $result = $body && strlen($body) <= 65536 ? json_decode($body,true) : null;
    return is_array($result) ? $result : [];
}

