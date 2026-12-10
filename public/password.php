<?php
require __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/staff.php';
require __DIR__ . '/../config/db.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$reset = isset($_GET['set']);
$token = is_string($_POST['token'] ?? null) && preg_match('/^[a-f0-9]{64}$/D',$_POST['token']) ? $_POST['token'] : '';
$error = $message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if ($reset) {
            begin_posting($pdo);
            staff_redeem($pdo,$token,is_string($_POST['password'] ?? null) ? $_POST['password'] : '');
            $pdo->commit();
            unset($_SESSION['user_id'],$_SESSION['role'],$_SESSION['name']);
            session_regenerate_id(true);
            header('Location: login.php?password=updated',true,303);
            exit;
        }
        $email = staff_email($_POST['email'] ?? null);
        begin_posting($pdo);
        $stmt = $pdo->prepare('SELECT id,email FROM users WHERE email=?');
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        $token = $user ? staff_issue($pdo,'reset',$user['email'],(int)$user['id']) : null;
        $pdo->commit();
        if ($token !== null) staff_send($user['email'],$token,'reset');
        $message = 'If this email has an account, check your inbox for a password link.';
    } catch (Throwable $e) { $error = db_error($pdo,$e); }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $reset ? 'Set password' : 'Forgot password' ?> · PartnerHub</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="app.css">
</head>
<body class="login-page">
<main class="login-card">
  <h1><?= $reset ? 'Set password' : 'Forgot password' ?></h1>
  <?php if ($error): ?><p class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
  <?php if ($message): ?><p class="alert alert-success" role="status"><?= htmlspecialchars($message) ?></p><?php endif; ?>
  <form method="post" action="<?= $reset ? 'password.php?set=1' : 'password.php?forgot=1' ?>">
    <?= csrf_field() ?>
    <?php if ($reset): ?>
      <input type="hidden" id="staff-token" name="token" value="<?= $token ?>">
      <noscript><p>Enable JavaScript and reopen the link from your email.</p></noscript>
      <label class="form-label" for="new-password">New password</label>
      <input id="new-password" class="form-control mb-3" type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required>
    <?php else: ?>
      <label class="form-label" for="reset-email">Email address</label>
      <input id="reset-email" class="form-control mb-3" type="email" name="email" maxlength="150" autocomplete="email" required>
    <?php endif; ?>
    <button class="btn btn-dark w-100"><?= $reset ? 'Save password' : 'Email password link' ?></button>
  </form>
  <a class="d-inline-block mt-3" href="login.php">Back to sign in</a>
</main>
<?php if ($reset): ?>
<script>
  if (/^#[a-f0-9]{64}$/.test(location.hash)) {
    document.getElementById('staff-token').value = location.hash.slice(1);
    history.replaceState(null, '', location.pathname + location.search);
  }
</script>
<?php endif; ?>
</body>
</html>
