<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/staff.php';
require __DIR__ . '/../config/db.php';
if (!staff_owner($pdo)) { http_response_code(403); exit('Owner access required.'); }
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
        $pdo->commit();
        if ($token === null) throw new DomainException('Wait a minute before sending another invitation to this address.');
        if (!staff_send($email,$token,'invite')) throw new DomainException('The mail server could not accept the invitation.');
        $message = 'Invitation sent. The link expires in 24 hours.';
    } catch (Throwable $e) { $error = db_error($pdo,$e); }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Staff · PartnerHub</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<main class="container py-4">
  <header class="overview-hero mb-4"><div><h1>Staff access</h1><p>Invite someone to the HushMan workspace.</p></div></header>
  <?php if ($error): ?><p class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
  <?php if ($message): ?><p class="alert alert-success" role="status"><?= htmlspecialchars($message) ?></p><?php endif; ?>
  <section class="data-panel">
    <header><h2>Invite staff</h2></header>
    <form method="post" class="inventory-form">
      <?= csrf_field() ?>
      <label>Name <input class="form-control" name="name" maxlength="100" required></label>
      <label>Email <input class="form-control" name="email" type="email" maxlength="150" required></label>
      <label>Role <select class="form-select" name="role" required><option value="">Select role</option><option value="finance">Finance</option><option value="partner">Partner</option></select></label>
      <div class="align-self-end"><button class="btn btn-dark">Send invitation</button></div>
    </form>
  </section>
</main>
</body>
</html>
