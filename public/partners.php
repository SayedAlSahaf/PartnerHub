<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../config/db.php';

$isAdmin = $_SESSION['role'] === 'admin';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdmin) {
  $name = trim($_POST['name'] ?? '');
  $share = (float) ($_POST['share_percent'] ?? 0);
  $userId = (int) ($_POST['user_id'] ?? 0);
  $currentTotal = (float) $pdo->query(
    "SELECT COALESCE(SUM(share_percent),0) FROM partners WHERE status='active'"
  )->fetchColumn();

  if ($name === '' || $share <= 0) {
    $error = 'Enter a name and a share above 0.';
  } elseif ($currentTotal + $share > 100) {
    $error = 'Total shares cannot go above 100%.';
  } elseif ($userId === 0 && (empty($_POST['email']) || strlen($_POST['password'] ?? '') < 8)) {
    $error = 'A new login needs an email and a password of at least 8 characters.';
  } else {
    try {
      $pdo->beginTransaction();
      if ($userId === 0) {
        $stmt = $pdo->prepare(
          "INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, 'partner')"
        );
        $stmt->execute([$name, $_POST['email'], password_hash($_POST['password'], PASSWORD_DEFAULT)]);
        $userId = (int) $pdo->lastInsertId();
      }
      $stmt = $pdo->prepare("INSERT INTO partners (user_id, name, share_percent) VALUES (?, ?, ?)");
      $stmt->execute([$userId, $name, $share]);
      $id = $pdo->lastInsertId();
      $log = $pdo->prepare(
        "INSERT INTO audit_logs (user_id, action, table_name, record_id, new_value)
         VALUES (?, 'create', 'partners', ?, ?)"
      );
      $log->execute([
        $_SESSION['user_id'], $id,
        json_encode(['name' => $name, 'share_percent' => $share, 'user_id' => $userId])
      ]);
      $pdo->commit();
      header('Location: partners.php');
      exit;
    } catch (Exception $e) {
      $pdo->rollBack();
      $error = 'Could not save. The email may already be used.';
    }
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
  <title>Partners</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
  <a href="dashboard.php">&larr; Dashboard</a>
  <h3 class="my-3">Partners</h3>

  <table class="table table-bordered bg-white">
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
  </table>

  <?php if ($isAdmin): ?>
  <h5>Add Partner</h5>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="post" class="row g-2">
    <div class="col-md-3"><input class="form-control" name="name" placeholder="Partner name" required></div>
    <div class="col-md-2"><input class="form-control" type="number" step="0.01" min="0.01" max="100" name="share_percent" placeholder="Share %" required></div>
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
    <div class="col-md-4"><input class="form-control" type="password" name="password" placeholder="Temporary password (8+ characters)"></div>
    <div class="col-md-4"><button class="btn btn-dark w-100">Add Partner</button></div>
  </form>
  <p class="text-muted mt-2">Choose "Use existing" for your own admin account. Choose "Create a new login" for the other partners.</p>
  <?php endif; ?>
</div>
</body>
</html>