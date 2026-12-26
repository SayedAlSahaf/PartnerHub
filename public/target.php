<?php
require __DIR__.'/../includes/auth.php';
require __DIR__.'/../config/db.php';
require __DIR__.'/../includes/staff.php';
require_write_access($_SERVER['REQUEST_METHOD']==='POST' && staff_owner($pdo));
$goal=filter_input(INPUT_POST,'goal',FILTER_VALIDATE_INT);
if(!$goal||$goal<1||$goal>1000000){http_response_code(422);exit('Invalid goal');}
$pdo->prepare('INSERT INTO parcel_targets(month_start,goal,updated_by) VALUES(?,?,?) ON DUPLICATE KEY UPDATE goal=?,updated_by=?')->execute([date('Y-m-01'),$goal,$_SESSION['user_id'],$goal,$_SESSION['user_id']]);
header('Location: dashboard.php',true,303);
