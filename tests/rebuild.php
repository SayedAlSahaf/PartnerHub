<?php
require __DIR__ . '/../includes/write.php';
require __DIR__ . '/../includes/inventory.php';
require __DIR__ . '/../includes/orders.php';
require __DIR__ . '/../includes/order-service.php';
require __DIR__ . '/../includes/staff.php';
require __DIR__ . '/../includes/telegram.php';

if (PHP_SAPI !== 'cli' || getenv('PH_DB_HOST') !== '127.0.0.1' || !str_starts_with(getenv('PH_DB_NAME') ?: '', 'partnerhub_rebuild_')) {
    fwrite(STDERR,"Use a disposable local partnerhub_rebuild_* database.\n");
    exit(1);
}
require __DIR__ . '/../config/db.example.php';

function expect_equal($actual, $expected, string $label): void {
    if ($actual !== $expected) throw new RuntimeException($label . ': ' . var_export($actual,true));
    echo "PASS $label\n";
}

function stock(PDO $pdo, int $id): int {
    return (int)$pdo->query('SELECT available FROM v_inventory_available WHERE id=' . $id)->fetchColumn();
}

function fixture_order(string $reference, int $quantity): array {
    return ['reference'=>$reference,'customer_name'=>'Test Customer','phone'=>'01700000000','address'=>'Sample address',
        'cod_amount'=>'500.00','items'=>[['sku'=>'TEST-M','quantity'=>$quantity]]];
}

try {
    echo 'Server ' . $pdo->query('SELECT VERSION()')->fetchColumn() . "\n";
    if (($argv[1] ?? '') === 'seed') {
        begin_posting($pdo);
        $stmt = $pdo->prepare("INSERT INTO users (name,email,password_hash,role) VALUES ('Test Owner','owner@example.test',?,'admin')");
        $stmt->execute([password_hash('LocalFixturePassword!',PASSWORD_DEFAULT)]);
        $_SESSION['user_id'] = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO financial_accounts (name,type,opening_balance) VALUES ('Test cash','cash',1000)");
        $pdo->exec("INSERT INTO suppliers (name) VALUES ('Test supplier')");
        $pdo->exec("INSERT INTO purchase_invoices (supplier_id,invoice_no,invoice_date,total_amount) VALUES (1,'FIXTURE',CURRENT_DATE,120)");
        $pdo->exec("INSERT INTO inventory_variants (sku,product_name,colour,size) VALUES ('TEST-M','Test Shirt','Black','M'),('TEST-L','Test Shirt','Black','L')");
        post_inventory($pdo,1,'opening','internal','Fixture',10);
        post_inventory($pdo,2,'opening','internal','Fixture',8);
        $legacy = order_create($pdo,'website',fixture_order('Legacy booked',2));
        order_status($pdo,$legacy,'ready');
        order_reserve($pdo,order_get($pdo,$legacy));
        order_finalize($pdo,order_get($pdo,$legacy),'900001');
        $pdo->commit();
        expect_equal(stock($pdo,1),8,'pre-migration stock');
        exit;
    }

    $_SESSION['user_id'] = 1;
    expect_equal(order_get($pdo,1)['parcel_id'],'900001','historical parcel preserved');
    expect_equal(stock($pdo,1),8,'historical stock preserved');
    expect_equal((string)$pdo->query('SELECT balance FROM v_account_balances WHERE id=1')->fetchColumn(),'1000.00','historical balance preserved');
    expect_equal((string)$pdo->query('SELECT outstanding FROM v_invoice_dues WHERE id=1')->fetchColumn(),'120.00','historical supplier due preserved');
    if (($argv[1] ?? '') === 'history') exit;

    begin_posting($pdo);
    $website = fixture_order('Website confirmation',3);
    $id = order_create($pdo,'website',$website);
    expect_equal(order_create($pdo,'website',$website),$id,'duplicate website intake');
    expect_equal(stock($pdo,1),8,'pending website order leaves stock available');
    order_post_stock($pdo,order_get($pdo,$id));
    order_status($pdo,$id,'ready');
    order_post_stock($pdo,order_get($pdo,$id));
    expect_equal(stock($pdo,1),5,'website confirmation posts exactly once');
    order_reserve($pdo,order_get($pdo,$id));
    expect_equal(stock($pdo,1),5,'already deducted website order does not double-hold');
    order_finalize($pdo,order_get($pdo,$id),'900002');
    expect_equal(stock($pdo,1),5,'website booking does not deduct again');
    $return = ['return_key'=>str_repeat('a',32),'variant_id'=>1,'quantity'=>1,'disposition'=>'sellable','replacement_id'=>2];
    order_receive_return($pdo,order_get($pdo,$id),$return);
    order_receive_return($pdo,order_get($pdo,$id),$return);
    expect_equal(stock($pdo,1),6,'inspected return restocks exactly once');
    expect_equal(stock($pdo,2),7,'size exchange deducts replacement');
    order_receive_return($pdo,order_get($pdo,$id),['return_key'=>str_repeat('b',32),'variant_id'=>1,'quantity'=>1,'disposition'=>'damaged']);
    expect_equal(stock($pdo,1),6,'damaged return stays outside sellable stock');
    order_record_settlement($pdo,order_get($pdo,$id),['settlement_reference'=>'TEST','collected'=>'450','fees'=>'20','settled'=>'420','settled_on'=>date('Y-m-d')]);
    $mismatch = $pdo->query('SELECT collection_difference,settlement_difference FROM v_cod_reconciliation WHERE order_id=' . $id)->fetch(PDO::FETCH_NUM);
    expect_equal(array_map('strval',$mismatch),['-50.00','-10.00'],'COD collection and payout mismatch');

    $manual = order_create($pdo,'social',fixture_order('Manual booking',2));
    expect_equal(stock($pdo,1),6,'manual order leaves stock available until booking starts');
    order_reserve($pdo,order_get($pdo,$manual));
    expect_equal(stock($pdo,1),4,'uncertain manual booking holds stock');
    expect_equal((int)$pdo->query('SELECT on_hand FROM v_inventory_stock WHERE id=1')->fetchColumn(),6,'hold does not post a sale');
    order_finalize($pdo,order_get($pdo,$manual),'900003');
    order_finalize($pdo,order_get($pdo,$manual),'900003');
    expect_equal(stock($pdo,1),4,'manual parcel recovery posts exactly once');
    $cancelled = order_create($pdo,'website',fixture_order('Website cancellation',1));
    order_post_stock($pdo,order_get($pdo,$cancelled));
    order_status($pdo,$cancelled,'ready');
    expect_equal(stock($pdo,1),3,'confirmed website order consumes sellable stock');
    order_cancel($pdo,order_get($pdo,$cancelled));
    expect_equal(stock($pdo,1),4,'pre-booking website cancellation restores stock');

    $invite = staff_issue($pdo,'invite','finance@example.test',null,'Test Finance','finance');
    staff_redeem($pdo,$invite,'LocalFinancePassword1');
    $finance = $pdo->query("SELECT id,role,password_hash FROM users WHERE email='finance@example.test'")->fetch(PDO::FETCH_ASSOC);
    expect_equal($finance['role'],'finance','invitation keeps assigned role');
    try {
        staff_redeem($pdo,$invite,'LocalFinancePassword1');
        throw new RuntimeException('Consumed invitation was accepted.');
    } catch (DomainException $e) {
        echo "PASS invitation is single use\n";
    }
    $reset = staff_issue($pdo,'reset','finance@example.test',(int)$finance['id']);
    staff_redeem($pdo,$reset,'LocalFinancePassword2');
    $updated = $pdo->query("SELECT password_hash FROM users WHERE email='finance@example.test'")->fetchColumn();
    expect_equal(password_verify('LocalFinancePassword2',$updated),true,'password reset updates login hash');
    $pdo->exec("UPDATE staff_links SET created_at=CURRENT_TIMESTAMP - INTERVAL 2 MINUTE WHERE purpose='reset'");
    $expired = staff_issue($pdo,'reset','finance@example.test',(int)$finance['id']);
    $pdo->exec("UPDATE staff_links SET expires_at=CURRENT_TIMESTAMP - INTERVAL 1 SECOND WHERE used_at IS NULL");
    try {
        staff_redeem($pdo,$expired,'LocalFinancePassword3');
        throw new RuntimeException('Expired reset was accepted.');
    } catch (DomainException $e) {
        echo "PASS expired reset is rejected\n";
    }

    $pdo->exec("INSERT INTO telegram_staff (telegram_id,user_id) VALUES (101,1)");
    $pdo->exec("INSERT INTO telegram_aliases (alias,account_id) VALUES ('cash',1)");
    $update = ['update_id'=>1,'message'=>['from'=>['id'=>101],'chat'=>['id'=>101,'type'=>'private'],'text'=>'income 25 cash']];
    $reply = telegram_finance($pdo,$update);
    expect_equal($reply['text'],'Recorded income of BDT 25.00 in Test cash.','Telegram posts against mapped account');
    expect_equal(telegram_finance($pdo,$update),$reply,'Telegram retry returns original reply');
    expect_equal((int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE category='Telegram'")->fetchColumn(),1,'Telegram retry creates one finance entry');
    $update['update_id'] = 2;
    $update['message']['text'] = 'income 25 unknown';
    expect_equal(telegram_finance($pdo,$update)['text'],'Which account should I use? Resend the entry with one approved account alias.','Telegram asks for an unknown alias');
    $update['update_id'] = 3;
    $update['message']['from']['id'] = $update['message']['chat']['id'] = 102;
    expect_equal(telegram_finance($pdo,$update),null,'Telegram ignores unapproved senders');
    $pdo->rollBack();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
}
