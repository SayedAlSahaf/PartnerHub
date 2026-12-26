<?php
require __DIR__.'/../includes/auth.php';
require __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/office.php';
require_once __DIR__.'/../includes/staff.php';
require_write_access(in_array($_SESSION['role'],['admin','finance'],true));
header('Cache-Control: no-store');
$base='SELECT h.*,o.customer_name,o.phone,o.address FROM v_customer_history h JOIN orders o ON o.id=h.latest_id ';
if(isset($_GET['lookup'])){
 header('Content-Type: application/json');
 $st=$pdo->prepare('SELECT h.id,h.placed,o.customer_name FROM v_customer_history h JOIN orders o ON o.id=h.latest_id WHERE mobile=?');
 $st->execute([office_mobile($_POST['phone']??'')]);echo json_encode($st->fetch(PDO::FETCH_ASSOC));exit;
}
$q=trim($_GET['q']??'');$id=(int)($_GET['id']??0);
$st=$pdo->prepare($base.'WHERE (?=0 OR h.id=?) AND EXISTS(SELECT 1 FROM orders x WHERE x.customer_id=h.id AND (LOCATE(?,CONCAT_WS(" ",x.customer_name,x.phone,x.address,x.reference_no)) OR h.mobile=?)) ORDER BY latest_id DESC');
$st->execute([$id,$id,$q,office_mobile($q)]);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Customers • PartnerHub</title>
<link rel="stylesheet" href="bootstrap.min.css"><link rel="stylesheet" href="app.css">
<body><?php require __DIR__.'/../includes/sidebar.php';?>
<main class="container py-4"><small>HUSHMAN / CUSTOMER DIRECTORY</small><h1>Customers</h1>
<p><?=count($rows)?> contacts · <?=count(array_filter($rows,fn($r)=>$r['booked']>1))?> repeat buyers with multiple bookings</p>
<form class="d-flex gap-2 mb-3"><input class="form-control" name="q" value="<?=office_h($q)?>" placeholder="Name, mobile, invoice or address"><button class="btn btn-dark">Search</button><a class="btn btn-light" href="customers.php">All</a></form>
<?php if(staff_owner($pdo)):?><button id="export" class="btn btn-success mb-3">Export results to Excel</button><?php endif?>
<div class="table-responsive"><table id="contacts" class="table"><thead><tr><th>Customer</th><th>Mobile</th><th>Orders</th><th>Booked</th><th>Delivered</th><th>Returned</th><th>Booked COD</th><th>Collected</th></tr></thead><tbody>
<?php foreach($rows as $r):?><tr><td><a href="?id=<?=$r['id']?>"><?=office_h($r['customer_name'])?></a></td><td><?=office_h($r['mobile']??$r['phone'])?></td>
<?php foreach(['placed','booked','delivered','returned','booked_value','collected'] as $k):?><td><?=$r[$k]??0?></td><?php endforeach?></tr><?php endforeach?></tbody></table></div>
<p>Click a name to see order history. Collected amounts come from COD settlements. Delivery counts require courier updates.</p>
<?php if($id&&$rows):$st=$pdo->prepare('SELECT * FROM orders WHERE customer_id=? ORDER BY id DESC');$st->execute([$id]);?>
<h2>Order history</h2><?php foreach($st as $o):?><section class="card p-3 mb-2"><a href="orders.php?order=<?=$o['id']?>"><?=office_h($o['reference_no'])?> · BDT <?=$o['cod_amount']?></a><?=office_h($o['created_at'].' · '.$o['status'].' · '.$o['address'])?></section><?php endforeach;endif?>
</main><script src="excel.js"></script></body></html>
