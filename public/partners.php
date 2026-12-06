<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../config/db.php';

$isAdmin = $_SESSION['role'] === 'admin';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdmin) {
  try {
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
      if (!$user) {
        $email = $_POST['email'] ?? '';
        $password = $_POST['password'] ?? '';
        if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($password)<12) throw new DomainException('Enter a valid email and a password of at least 12 characters.');
        $stmt = $pdo->prepare("INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,'partner')");
        $stmt->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);
        $user = (int) $pdo->lastInsertId();
      }
      $stmt = $pdo->prepare('SELECT 1 FROM partners WHERE user_id=?');
      $stmt->execute([$user]);
      if ($stmt->fetchColumn()) throw new DomainException('This user already has a partner profile.');
      $stmt = $pdo->prepare('INSERT INTO partners (user_id,name,share_percent) VALUES (?,?,?)');
      $stmt->execute([$user,$name,$share]);
      audit_record($pdo,'partners',(int) $pdo->lastInsertId(),'create',[$user,$name,$share]);
    }
    $pdo->commit();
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
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<div class="container py-4">
  <h3 class="my-3">Partners</h3>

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
    <div class="col-md-3"><input class="form-control" name="name" placeholder="Partner name" required></div>
    <div class="col-md-2"><input class="form-control" type="number" step="0.01" min="0" max="100" name="share_percent" placeholder="Share %" required></div>
    <div class="col-md-3">
      <select class="form-select" name="user_id">
        <option value="0">Create a new login</option>
        <?php foreach ($freeUsers as $u): ?>
          <option value="<?= $u['id'] ?>">Use existing: <?= htmlspecialchars($u['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-4"></div>
    <div class="col-md-4"><input class="form-control" type="email" name="email" placeholder="New login email"></div>
    <div class="col-md-4"><input class="form-control" type="password" name="password" placeholder="Temporary password (12+ characters)"></div>
    <div class="col-md-4"><button class="btn btn-dark w-100">Add Partner</button></div>
  </form>
  <p class="text-muted mt-2">Choose "Use existing" for your own admin account. Choose "Create a new login" for the other partners.</p>
  <?php endif; ?>
</div>
</body>
</html>