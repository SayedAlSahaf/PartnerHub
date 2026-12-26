<?php
// Call after begin_posting(). Record inspection and any resulting stock movement together.
function order_receive_return(PDO $pdo, array $order, array $input): void {
    if ($order['status'] !== 'booked') throw new DomainException('Choose a booked order.');
    $key = $input['return_key'] ?? null;
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D',$key)) throw new DomainException('Reload the order form and retry.');
    $orderId = (int)$order['id'];
    $variant = inventory_number($input['variant_id'] ?? null);
    $quantity = inventory_number($input['quantity'] ?? null);
    $replacement = ($input['replacement_id'] ?? '') === '' ? null : inventory_number($input['replacement_id']);
    $disposition = $input['disposition'] ?? '';
    if (!in_array($disposition,['sellable','damaged'],true)) throw new DomainException('Choose the condition of the received units.');
    $saved = $pdo->prepare('SELECT order_id,variant_id,quantity,disposition,replacement_variant_id FROM order_returns WHERE request_key=?');
    $saved->execute([$key]);
    if ($prior = $saved->fetch(PDO::FETCH_ASSOC)) {
        if ((int)$prior['order_id'] === $orderId && (int)$prior['variant_id'] === $variant
            && (int)$prior['quantity'] === $quantity && $prior['disposition'] === $disposition
            && ($prior['replacement_variant_id'] === null ? null : (int)$prior['replacement_variant_id']) === $replacement) return;
        throw new DomainException('This return has already been submitted. Reload the order to record a different return.');
    }
    $lines = array_column(order_items($pdo,$orderId),null,'variant_id');
    $line = $lines[$variant] ?? null;
    if (!$line || $line['sale_id'] === null) throw new DomainException('Choose a sold SKU from this order.');
    $history = $pdo->prepare("SELECT
      COALESCE((SELECT SUM(quantity) FROM order_returns WHERE order_id=? AND variant_id=?),0)
      + COALESCE((SELECT SUM(quantity_delta) FROM inventory_movements
        WHERE variant_id=? AND channel=? AND kind='return' AND reference_no=?),0)");
    $history->execute([$orderId,$variant,$variant,$order['channel'],'PH-ORDER-'.$orderId]);
    if ((int)$history->fetchColumn() + $quantity > (int)$line['quantity']) {
        throw new DomainException('The quantity exceeds the remaining returnable units.');
    }
    if ($replacement !== null) {
        $stmt = $pdo->prepare('SELECT 1 FROM inventory_variants original JOIN inventory_variants replacement
          ON replacement.product_name=original.product_name AND replacement.colour=original.colour
          WHERE original.id=? AND replacement.id=? AND original.id<>replacement.id');
        $stmt->execute([$variant,$replacement]);
        if (!$stmt->fetchColumn()) throw new DomainException('Choose a different size of the same product and colour.');
    }
    $stmt = $pdo->prepare('INSERT INTO order_returns
      (request_key,order_id,variant_id,quantity,disposition,replacement_variant_id,created_by) VALUES (?,?,?,?,?,?,?)');
    $stmt->execute([$key,$orderId,$variant,$quantity,$disposition,$replacement,$_SESSION['user_id']]);
    $id = (int)$pdo->lastInsertId();
    $ref = 'PH-RETURN-'.$id;
    if ($disposition === 'sellable') post_inventory($pdo,$variant,'adjust_in','internal',$ref,$quantity);
    if ($replacement !== null) post_inventory($pdo,$replacement,'adjust_out','internal',$ref,-$quantity);
    audit_record($pdo,'order_returns',$id,'create',['order_id'=>$orderId,'quantity'=>$quantity,'disposition'=>$disposition]);
}

function order_record_settlement(PDO $pdo, array $order, array $input): void {
    $lock=$pdo->prepare("SELECT income_id FROM cod_settlements WHERE order_id=?");$lock->execute([$order["id"]]);if($lock->fetchColumn())throw new DomainException("Posted settlements are locked.");
    if ($order['status'] !== 'booked') throw new DomainException('Choose a booked order.');
    $id = (int)$order['id'];
    $entry = [
        'reference_no'=>inventory_text($input['settlement_reference'] ?? null,80,'settlement reference'),
        'collected'=>input_amount($input['collected'] ?? null,true),
        'fees'=>input_amount($input['fees'] ?? null,true),
        'settled'=>input_amount($input['settled'] ?? null,true),
        'settled_on'=>input_date($input['settled_on'] ?? null),
    ];
    $stmt = $pdo->prepare('SELECT reference_no,collected,fees,settled,settled_on,revision FROM cod_settlements WHERE order_id=?');
    $stmt->execute([$id]);
    if ($saved = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $revision = (int)$saved['revision'];
        unset($saved['revision']);
        if ($saved === $entry) return;
        if (!is_scalar($input['revision'] ?? null) || (string)$input['revision'] !== (string)$revision) {
            throw new DomainException('The settlement changed. Reload the order before correcting it.');
        }
        $stmt = $pdo->prepare('UPDATE cod_settlements SET reference_no=?,collected=?,fees=?,settled=?,
          settled_on=?,recorded_by=?,revision=revision+1 WHERE order_id=?');
        $stmt->execute([...array_values($entry),$_SESSION['user_id'],$id]);
        audit_record($pdo,'cod_settlements',$id,'update',['previous'=>$saved,'current'=>$entry]);
        return;
    }
    $stmt = $pdo->prepare('INSERT INTO cod_settlements
      (order_id,reference_no,collected,fees,settled,settled_on,recorded_by) VALUES (?,?,?,?,?,?,?)');
    $stmt->execute([$id,...array_values($entry),$_SESSION['user_id']]);
    audit_record($pdo,'cod_settlements',$id,'create',$entry);
}

function office_deposit(PDO $pdo,int $id,int $account,int $revision):void {
    require_once __DIR__.'/finance.php';
    $q=$pdo->prepare('SELECT * FROM v_cod_reconciliation WHERE order_id=?');
    $q->execute([$id]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||$row['income_id']||(int)$row['revision']!==$revision)throw new DomainException('Reload the settlement before posting.');
    if(money_cents($row['settlement_difference'])||money_cents($row['collection_difference'])||!money_cents($row['collected']))throw new DomainException('Reconcile the collected amount and fees before posting.');
    $day=$row['settled_on'];
    $check=$pdo->prepare('SELECT 1 FROM monthly_closings WHERE month_start=?');
    $check->execute([substr($day,0,7).'-01']);
    if($check->fetchColumn())throw new DomainException('Month already closed.');
    $actor=(int)$_SESSION['user_id'];
    $note='PH-ORDER-'.$id;
    $income=finance_post($pdo,'income',$row['collected'],$day,$account,'COD receipt',$note,$actor);
    $fee=money_cents($row['fees'])?finance_post($pdo,'expense',$row['fees'],$day,$account,'Courier fee',$note,$actor):null;
    $stmt=$pdo->prepare('UPDATE cod_settlements SET income_id=?,fee_id=?,revision=revision+1 WHERE order_id=? AND income_id IS NULL AND revision=?');
    $stmt->execute([$income,$fee,$id,$revision]);
    if($stmt->rowCount()!==1)throw new DomainException('Already posted or changed.');
}
