<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/staff.php';
require __DIR__ . '/../config/db.php';
if (!staff_owner($pdo)) { http_response_code(403); exit('Owner access required.'); }
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$inviteUrl='';
$phUser=trim(getenv('PH_SMTP_USER') ?: '');
$phPass=getenv('PH_SMTP_PASSWORD') ?: '';
$phHost=getenv('PH_SMTP_HOST') ?: 'smtp.gmail.com';
$phSender=$phUser ?: trim(getenv('PH_MAIL_FROM') ?: '');
$phReady=$phUser && $phPass;
function phInviteSend($host,$user,$pass,$sender,$email,$url){
    $subject='Your PartnerHub invitation';
    $body="Your PartnerHub workspace owner invited you to create a login.\r\nOpen this private link within 24 hours to choose your password:\r\n\r\n$url\r\n\r\nIf you did not expect this invitation, ignore this email.";
    if(!filter_var($sender,FILTER_VALIDATE_EMAIL))return 'No valid sender configured.';
    if(!$user && !$pass){
        if(!function_exists('mail') || !@mail($email,$subject,$body,['From'=>$sender]))
            return 'PHP mail did not accept this message. Configure authenticated SMTP.';
        return '';
    }
    if(!$user || !$pass)return 'SMTP configuration incomplete.';
    if(!in_array($host,['smtp.gmail.com','smtp.hostinger.com'],true))return 'Unsupported SMTP host.';
    $stage='connection';
    $socket=null;
    try{
        $context=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$host]]);
        $socket=@stream_socket_client('ssl://'.$host.':465',$errno,$reason,7,STREAM_CLIENT_CONNECT,$context);
        if(!$socket)throw new RuntimeException();
        stream_set_timeout($socket,8);
        $exchange=function($command,$ok)use($socket){
            if($command!==null){
                $line=$command."\r\n";
                if(@fwrite($socket,$line)!==strlen($line))throw new RuntimeException();
            }
            do{
                $reply=@fgets($socket,2048);
                if(!$reply||!in_array((int)substr($reply,0,3),$ok,true))throw new RuntimeException();
            }while(($reply[3]??'')==='-');
        };
        $exchange(null,[220]);
        $exchange('EHLO accounts.hushmanbd.com',[250]);
        $stage='authentication';
        $exchange('AUTH LOGIN',[334]);
        $exchange(base64_encode($user),[334]);
        $exchange(base64_encode($pass),[235]);
        $stage='sender';
        $exchange("MAIL FROM:<$sender>",[250]);
        $stage='recipient';
        $exchange("RCPT TO:<$email>",[250,251]);
        $stage='message submission';
        $exchange('DATA',[354]);
        $message="From: PartnerHub <$sender>\r\nTo: <$email>\r\nSubject: $subject\r\nDate: ".date(DATE_RFC2822)."\r\nMessage-ID: <".bin2hex(random_bytes(16))."@accounts.hushmanbd.com>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n$body\r\n.";
        $exchange($message,[250]);
        @fwrite($socket,"QUIT\r\n");
        return '';
    }catch(Throwable $e){return 'SMTP failed during '.$stage.'.';}
    finally{if(is_resource($socket))fclose($socket);}
}

$error = $message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $email = staff_email($_POST['email'] ?? null);
        $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
        $role = $_POST['role'] ?? '';
        if ($name === '' || strlen($name) > 100 || !in_array($role,['partner','finance'],true)) {
            throw new DomainException('Enter a name and select a staff role.');
        }
        begin_posting($pdo);
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email=?');
        $stmt->execute([$email]);
        if ($stmt->fetchColumn()) throw new DomainException('This email already has an account.');
        $token = staff_issue($pdo,'invite',$email,null,$name,$role);
        if ($token === null) throw new DomainException('Wait 60 seconds after the previous invitation before trying again.');
        $pdo->prepare("UPDATE staff_links SET used_at=CURRENT_TIMESTAMP WHERE email=? AND purpose='invite' AND used_at IS NULL AND token_hash<>UNHEX(?)")->execute([$email,hash('sha256',$token)]);
        $pdo->commit();
        $inviteUrl=rtrim(getenv('PH_BASE_URL')?:'http://127.0.0.1:8091','/').'/password.php?set=1#'.$token;
        if(($_POST['method']??'')==='email'){
            $error=phInviteSend($phHost,$phUser,$phPass,$phSender,$email,$inviteUrl);
            if(!$error)$message='Mail accepted for delivery. Check the inbox and spam folder.';
        }else $message='Private invitation created. No email was sent.';
    } catch (Throwable $e) { $error = db_error($pdo,$e); }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Staff · PartnerHub</title>
  <link href="bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<main class="container py-4">
  <header class="overview-hero mb-4"><div><h1>Staff access</h1><p>Invite someone to the HushMan workspace.</p></div></header>
  <?php if ($error): ?><p class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
  <?php if ($message): ?><p class="alert alert-success" role="status"><?= htmlspecialchars($message) ?></p><?php endif; ?>
  <?php if($inviteUrl): ?>
  <section class="alert alert-info">
  <strong>Private invitation for <?=htmlspecialchars($email)?></strong>
  <p>Share only with this person. Valid once for 24 hours. Creating another invitation replaces this link.</p>
  <input id="inviteURL" type="password" class="form-control" readonly autocomplete="off" value="<?=htmlspecialchars($inviteUrl)?>">
  <button type="button" id="copyInvite" class="btn btn-dark mt-2">Copy invitation link</button>
  <button type="button" class="btn btn-light mt-2" onclick="const el=document.getElementById('inviteURL');el.type=el.type==='text'?'password':'text';el.select()">Show / hide</button>
  <script>document.getElementById('copyInvite').onclick=async function(){try{await navigator.clipboard.writeText(document.getElementById('inviteURL').value);this.textContent='Copied'}catch{this.textContent='Use Show and copy manually'}}</script>
  </section>
  <?php endif ?>
  <p class="small"><?= $phReady?'SMTP settings present.':($phSender?'PHP mail or incomplete SMTP settings.':'Email sender missing. Use a private link or configure SMTP.') ?></p>
  <section class="data-panel">
    <header><h2>Invite staff</h2></header>
    <form method="post" class="inventory-form">
      <?= csrf_field() ?>
      <label>Name <input class="form-control" name="name" maxlength="100" required></label>
      <label>Email <input class="form-control" name="email" type="email" maxlength="150" required></label>
      <label>Role <select class="form-select" name="role" required><option value="">Select role</option><option value="finance">Finance</option><option value="partner">Partner</option></select></label>
      <div class="align-self-end"><button class="btn btn-dark" name="method" value="email">Send email</button> <button class="btn btn-outline-dark" name="method" value="link">Create private link</button></div>
    </form>
  </section>
</main>
</body>
</html>
