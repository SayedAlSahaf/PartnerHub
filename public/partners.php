<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../config/db.php';

$isAdmin = $_SESSION['role'] === 'admin';
require_once __DIR__.'/../includes/staff.php';
$owner=staff_owner($pdo);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  require_write_access($isAdmin);
  try {
    $create=($_POST['action']??'')==='new_login';
    if($create) require_write_access($owner);
    begin_posting($pdo);
    if (($_POST['action'] ?? '') === 'shares') {
      $current = $pdo->query("SELECT id,share_percent FROM partners WHERE status='active'")->fetchAll(PDO::FETCH_KEY_PAIR);
      $shares = [];
      foreach ($current as $id=>$old) $shares[$id] = input_amount($_POST['shares'][$id] ?? '',true);
      if (array_sum(array_map('money_cents',$shares)) > 10000) throw new DomainException('Partner shares cannot exceed 100%.');
      $stmt = $pdo->prepare('UPDATE partners SET share_percent=? WHERE id=?');
      foreach ($shares as $id=>$share) {
        if (money_cents($current[$id]) === money_cents($share)) continue;
        $stmt->execute([$share,$id]);
        audit_record($pdo,'partners',(int) $id,'update_share',['previous'=>$current[$id],'new'=>$share]);
      }
    } else {
      $name = trim($_POST['name'] ?? '');
      $share = input_amount($_POST['share_percent'] ?? '',true);
      $user = (int) ($_POST['user_id'] ?? 0);
      $current = $pdo->query("SELECT COALESCE(SUM(share_percent),0) FROM partners WHERE status='active'")->fetchColumn();
      if ($name === '' || money_cents($current)+money_cents($share)>10000) throw new DomainException('Enter a name and keep total shares at 100% or less.');
      if($create){
        $email=staff_email(trim($_POST['email']??''));
        if(strlen($name)>100) throw new DomainException('Name too long.');
        $check=$pdo->prepare('SELECT id FROM users WHERE email=?');
        $check->execute([$email]);
        if($check->fetchColumn()) throw new DomainException('Email already registered. Use the existing login option if eligible.');
        $pdo->prepare("INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,'partner')")->execute([$name,$email,password_hash(bin2hex(random_bytes(30)),PASSWORD_DEFAULT)]);
        $user=(int)$pdo->lastInsertId();
        $token=staff_issue($pdo,'reset',$email,$user);
        if(!$token) throw new DomainException('Try again in a minute.');
      }
      if (!$user) throw new DomainException('Select an existing login. The workspace owner can invite new partners from Staff access.');
      $stmt = $pdo->prepare('SELECT 1 FROM partners WHERE user_id=?');
      $stmt->execute([$user]);
      if ($stmt->fetchColumn()) throw new DomainException('This user already has a partner profile.');
      $stmt = $pdo->prepare('INSERT INTO partners (user_id,name,share_percent) VALUES (?,?,?)');
      $stmt->execute([$user,$name,$share]);
      audit_record($pdo,'partners',(int) $pdo->lastInsertId(),'create',[$user,$name,$share]);
    }
    $pdo->commit();
    if($create) $_SESSION['activation']=$token;
    header('Location: partners.php');
    exit;
  } catch (Throwable $e) {
    $error = db_error($pdo,$e);
  }
}

$partners = $pdo->query(
  "SELECT p.*, u.email FROM partners p JOIN users u ON u.id = p.user_id ORDER BY p.id"
)->fetchAll(PDO::FETCH_ASSOC);
$total = array_sum(array_map(
  fn($p) => $p['status'] === 'active' ? $p['share_percent'] : 0, $partners
));
$freeUsers = $pdo->query(
  "SELECT id, name FROM users WHERE id NOT IN (SELECT user_id FROM partners)"
)->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  
  <title>Partners</title>
  <link href="bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<div class="container py-4">
  <header class="overview-hero mb-4"><div><h1>Partners</h1><p>Manage partner profiles and profit shares.</p></div></header>

  <?php if($owner): ?>
  <section class="data-panel mb-3"><h2>Create partner login</h2>
  <?php if(isset($_SESSION['activation'])): ?>
  <div class="alert alert-success">Account created. Share this private link with the partner only. It works once for 30 minutes.
  <input readonly class="form-control" id="activation" onclick="this.select()">
  <script>document.querySelector('#activation').value=new URL('password.php?set=1#<?=htmlspecialchars($_SESSION['activation'])?>',location.href).href</script></div>
  <?php unset($_SESSION['activation']); endif ?>
  <form method="post" class="row g-2"><?=csrf_field()?><input type="hidden" name="action" value="new_login">
  <label class="col-md-3">Full name<input required name="name" class="form-control" maxlength="100"></label>
  <label class="col-md-4">Email<input required type="email" name="email" class="form-control" maxlength="150"></label>
  <label class="col-md-2">Share %<input class="form-control" required type="number" name="share_percent" min="0" max="100" step=".01"></label>
  <div class="col-md-3 align-self-end"><button class="btn btn-dark">Create login</button></div></form></section>
  <?php endif ?>
  <div class="table-scroll"><table class="table table-bordered bg-white">
    <tr><th>Name</th><th>Login Email</th><th>Share %</th><th>Status</th></tr>
    <?php foreach ($partners as $p): ?>
      <tr>
        <td><?= htmlspecialchars($p['name']) ?></td>
        <td><?= htmlspecialchars($p['email']) ?></td>
        <td><?= number_format($p['share_percent'], 2) ?></td>
        <td><?= htmlspecialchars($p['status']) ?></td>
      </tr>
    <?php endforeach; ?>
    <tr class="table-secondary">
      <th colspan="2">Total partner share</th>
      <th colspan="2"><?= number_format($total, 2) ?>% (reserve: <?= number_format(100 - $total, 2) ?>%)</th>
    </tr>
  </table></div>

  <?php if ($isAdmin): ?>
  <?php if ($partners): ?>
  <h5>Update shares for future closings</h5>
  <form method="post" class="row g-2 mb-3">
    <?= csrf_field() ?><input type="hidden" name="action" value="shares">
    <?php foreach ($partners as $partner): if ($partner['status'] !== 'active') continue; ?>
      <div class="col-auto"><label><?= htmlspecialchars($partner['name']) ?>
        <input class="form-control" name="shares[<?= $partner['id'] ?>]" type="number" min="0" max="100" step="0.01" value="<?= $partner['share_percent'] ?>" required>
      </label></div>
    <?php endforeach; ?>
    <div class="col-12"><button class="btn btn-outline-dark">Save shares</button></div>
  </form>
  <?php endif; ?>
  <h5>Add Partner</h5>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="post" class="row g-2">
    <?= csrf_field() ?>
    <div class="col-md-3"><label class="form-label" for="partner-name">Partner name</label><input id="partner-name" class="form-control" name="name" required></div>
    <div class="col-md-2"><label class="form-label" for="partner-share">Share (%)</label><input id="partner-share" class="form-control" type="number" step="0.01" min="0" max="100" name="share_percent" required></div>
    <div class="col-md-3">
      <label class="form-label" for="partner-user">Existing login</label>
      <select id="partner-user" class="form-select" name="user_id" required>
        <option value="">Choose a login</option>
        <?php foreach ($freeUsers as $u): ?>
          <option value="<?= $u['id'] ?>"><?= htmlspecialchars($u['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-4 align-self-end"><button class="btn btn-dark w-100">Add partner</button></div>
  </form>
  <?php if (staff_owner($pdo)): ?><p class="mt-3"><a href="staff.php">Invite a partner</a></p><?php endif; ?>
  <?php endif; ?>
</div>
</body>
</html>
