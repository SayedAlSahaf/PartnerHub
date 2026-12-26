<?php
header('Content-Type: application/json');header('Cache-Control: no-store');
function reply($result,$code=200){http_response_code($code);echo json_encode($result);exit;}
$sheet=($_GET['op']??'')==='sheet';
$key=getenv($sheet?'PH_SHEET_TOKEN':'PH_HOOK_TOKEN')?:'';
$auth=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
if(strlen($key)<32||!hash_equals('Bearer '.$key,$auth))reply(['error'=>'Unauthorized'],401);
require __DIR__.'/../../config/db.php';
if($sheet){
 if($_SERVER['REQUEST_METHOD']!=='GET')reply([],405);
 reply($pdo->query("SELECT o.reference_no,o.channel,o.created_at,o.cod_amount,o.status,o.parcel_id,t.delivery_status,s.settled FROM orders o LEFT JOIN parcel_tracking t ON t.order_id=o.id LEFT JOIN cod_settlements s ON s.order_id=o.id ORDER BY o.id")->fetchAll(PDO::FETCH_NUM));
}
if($_SERVER['REQUEST_METHOD']!=='POST')reply([],405);
$p=json_decode(file_get_contents('php://input',false,null,0,65536),true);
$cid=(string)($p['consignment_id']??'');
if(!$cid)reply([],422);
$st=$pdo->prepare("SELECT id FROM orders WHERE parcel_id=? AND status='booked'");
$st->execute([$cid]);$id=$st->fetchColumn();
if(!$id||(!empty($p['invoice'])&&$p['invoice']!=='PH-ORDER-'.$id))reply(['error'=>'Unmatched parcel'],404);
if(($p['notification_type']??'delivery_status')==='delivery_status'){
 $status=strtolower(trim($p['status']??$p['delivery_status']??''));
 if(!preg_match('/^[a-z_ -]{2,60}$/D',$status))reply([],422);
 $pdo->prepare("INSERT INTO parcel_tracking(order_id,delivery_status) VALUES (?,?) ON DUPLICATE KEY UPDATE delivery_status=IF(delivery_status IN ('delivered','cancelled','returned'),delivery_status,?),checked_at=CURRENT_TIMESTAMP")->execute([$id,$status,$status]);
}
reply(['success'=>true,'status'=>'success','message'=>'Webhook received successfully.']);
