<?php
require __DIR__ . '/../includes/session.php';
require __DIR__ . '/../config/db.php';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
  $stmt->execute([is_string($_POST['email'] ?? null) ? $_POST['email'] : '']);
  $user = $stmt->fetch(PDO::FETCH_ASSOC);
  if ($user && is_string($_POST['password'] ?? null) && password_verify($_POST['password'], $user['password_hash'])) {
    audit_record($pdo,'users',(int)$user['id'],'login',[],(int)$user['id']);
    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['name'] = $user['name'];
    $_SESSION['role'] = $user['role'];
    header('Location: dashboard.php');
    exit;
  }
  $error = 'Wrong email or password';
}
?>
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  
  <title>PartnerHub Login</title>
  <link href="bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="app.css">
</head>
<body class="login-page">
<div class="login-card">
  <span class="brand-mark" aria-hidden="true">P</span><h1>PartnerHub</h1><p>Sign in to your workspace</p>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <?php if (($_GET['password'] ?? '') === 'updated'): ?><p class="alert alert-success" role="status">Password saved. Sign in to continue.</p><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <label class="form-label" for="login-email">Email address</label>
    <input id="login-email" class="form-control mb-2" type="email" name="email" autocomplete="username" required>
    <label class="form-label" for="login-password">Password</label>
    <input id="login-password" class="form-control mb-3" type="password" name="password" autocomplete="current-password" required>
    <button class="btn btn-dark w-100">Sign in</button>
  </form>
  <?php if(strlen(getenv('PH_SETUP_KEY') ?: '')>=24 && getenv('PH_OWNER_EMAIL') && !$pdo->query('SELECT 1 FROM users LIMIT 1')->fetchColumn()): ?>
  <a class="btn btn-outline-dark w-100 mt-3" href="register.php">Register business</a><?php endif ?>
  <a class="d-inline-block mt-3" href="password.php?forgot=1">Forgot password</a>
</div>
</body>
</html>
