<?php
require __DIR__.'/../includes/session.php';
require __DIR__.'/../includes/staff.php';
require __DIR__.'/../config/db.php';
$key=getenv('PH_SETUP_KEY') ?: '';
if(strlen($key)<24 || !getenv('PH_OWNER_EMAIL') || $pdo->query('SELECT 1 FROM users LIMIT 1')->fetchColumn()){
 http_response_code(403);exit('Registration closed. Ask the owner for access.');
}
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals($key,(string)($_POST['key']??''))) throw new DomainException('Invalid setup key.');
  $email=staff_email(trim($_POST['email']??''));
  $business=trim($_POST['business']??'');
  $person=trim($_POST['name']??'');
  $pw=$_POST['password']??'';
  if(strcasecmp($email,getenv('PH_OWNER_EMAIL')) || !$person || !$business || max(strlen($person),strlen($business))>100 || strlen($pw)<12 || strlen($pw)>72 || str_contains($pw,"\0"))
   throw new DomainException('Use the configured owner email, names up to 100 bytes and a 12–72 byte password.');
  begin_posting($pdo);
  if($pdo->query('SELECT 1 FROM users LIMIT 1')->fetchColumn()) throw new DomainException('Already registered.');
  $pdo->prepare("INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,'admin')")->execute([$person,$email,password_hash($pw,PASSWORD_DEFAULT)]);
  $id=(int)$pdo->lastInsertId();
  audit_record($pdo,'users',$id,'workspace_created',['business'=>$business],$id);
  $pdo->exec("INSERT INTO financial_accounts(name,type) VALUES('Cash','cash')");
  $pdo->commit();header('Location: login.php',true,303);exit;
 }catch(Throwable $e){$error=db_error($pdo,$e);}
}
?>
<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Register business · PartnerHub</title><link rel="stylesheet" href="bootstrap.min.css"><link rel="stylesheet" href="app.css">
<body class="login-page"><main class="login-card"><h1>Register business</h1><p>Create the owner login and a Cash account.</p>
<div role="alert"><?=htmlspecialchars($error)?></div>
<form method="post"><?=csrf_field()?>
<?php foreach(['business'=>'Business name','name'=>'Owner name','email'=>'Owner email','key'=>'Private setup key','password'=>'New password (12–72 bytes)'] as $k=>$label): ?>
<label class="w-100 mb-2"><?=$label?><input class="form-control" required name="<?=$k?>" type="<?=in_array($k,['key','password'])?'password':($k==='email'?'email':'text')?>" autocomplete="off"></label>
<?php endforeach ?>
<button class="btn btn-dark w-100">Create workspace</button></form></main>
