<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/staff.php';
require __DIR__ . '/../includes/orders.php';
require __DIR__ . '/../config/db.php';
if (!staff_owner($pdo)) { http_response_code(403); exit('Owner access required.'); }
header('Cache-Control: no-store');
$message = $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($_POST['action'] ?? '') === 'test') {
            $result = parcel_bridge_request(['action'=>'test']);
            if (($result['ok'] ?? false) !== true) throw new DomainException('The bridge could not verify Steadfast credentials.');
            $message = 'Steadfast accepted the connection test.';
        } elseif (($_POST['action'] ?? '') === 'configure_steadfast') {
            $key = $_POST['api_key'] ?? '';
            $secret = $_POST['secret_key'] ?? '';
            if (!is_string($key) || !is_string($secret) || !preg_match('/^[!-~]{1,256}$/D',$key) || !preg_match('/^[!-~]{1,256}$/D',$secret)) {
                throw new DomainException('Enter both courier credentials.');
            }
            $result = parcel_bridge_request(['action'=>'configure','api_key'=>$key,'secret_key'=>$secret]);
            if (($result['ok'] ?? false) !== true) throw new DomainException('The bridge could not verify the new courier credentials.');
            $message = 'Steadfast credentials verified and saved in the bridge.';
        } elseif (($_POST['action'] ?? '') === 'send') {
            if (!storefront_deliver($pdo,(int)($_POST['delivery_id'] ?? 0))) throw new DomainException('The storefront did not accept the event.');
            $message = 'Storefront accepted the event.';
        } elseif (($_POST['action'] ?? '') === 'review_import') {
            $stmt = $pdo->prepare('UPDATE website_import_failures SET reviewed_at=CURRENT_TIMESTAMP WHERE id=? AND reviewed_at IS NULL');
            $stmt->execute([(int)($_POST['import_id'] ?? 0)]);
            $message = 'Website import marked reviewed.';
        } elseif (($_POST['action'] ?? '') === 'telegram_alias') {
            $alias = is_string($_POST['alias'] ?? null) ? strtolower(trim($_POST['alias'])) : '';
            $account = filter_var($_POST['account_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!preg_match('/^[a-z][a-z0-9_-]{0,31}$/D',$alias) || !$account) {
                throw new DomainException('Enter an alias and choose a finance account.');
            }
            $stmt = $pdo->prepare('INSERT INTO telegram_aliases (alias,account_id) VALUES (?,?) ON DUPLICATE KEY UPDATE account_id=?');
            $stmt->execute([$alias,$account,$account]);
            $message = 'Telegram account alias saved.';
        } elseif (($_POST['action'] ?? '') === 'telegram_staff') {
            $id = filter_var($_POST['telegram_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $user = filter_var($_POST['user_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id || !$user) throw new DomainException('Enter a Telegram user ID and choose a finance user.');
            $stmt = $pdo->prepare("INSERT INTO telegram_staff (telegram_id,user_id) SELECT ?,id FROM users
              WHERE id=? AND role IN ('admin','finance') ON DUPLICATE KEY UPDATE user_id=?,enabled=1");
            $stmt->execute([$id,$user,$user]);
            $message = 'Telegram approval saved.';
        } elseif (($_POST['action'] ?? '') === 'telegram_revoke') {
            $stmt = $pdo->prepare('UPDATE telegram_staff SET enabled=0 WHERE telegram_id=?');
            $stmt->execute([(int)($_POST['telegram_id'] ?? 0)]);
            $message = 'Telegram approval revoked.';
        } elseif (($_POST['action'] ?? '') === 'telegram_review') {
            $stmt = $pdo->prepare("UPDATE telegram_updates SET reviewed_at=CURRENT_TIMESTAMP WHERE update_id=? AND outcome='clarify'");
            $stmt->execute([(int)($_POST['update_id'] ?? -1)]);
            $message = 'Clarification marked reviewed.';
        } else {
            throw new DomainException('Choose an integration action.');
        }
    } catch (Throwable $e) { $error = db_error($pdo,$e); }
}
$failures = $pdo->query('SELECT id,reason,created_at,reviewed_at FROM website_import_failures
    ORDER BY reviewed_at IS NOT NULL,id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
$deliveries = $pdo->query('SELECT id,topic,attempts,last_error,attempted_at FROM storefront_deliveries
    WHERE delivered_at IS NULL ORDER BY id LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
$failureLabels = ['invalid_payload'=>'Invalid payload','unmatched_sku'=>'Unmatched SKU','rejected_order'=>'Rejected order','storage_error'=>'Storage error'];
$accounts = $pdo->query('SELECT id,name FROM financial_accounts ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$financeUsers = $pdo->query("SELECT id,name FROM users WHERE role IN ('admin','finance') ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$aliases = $pdo->query('SELECT t.alias,a.name FROM telegram_aliases t JOIN financial_accounts a ON a.id=t.account_id ORDER BY t.alias')->fetchAll(PDO::FETCH_ASSOC);
$approvals = $pdo->query('SELECT t.telegram_id,u.name FROM telegram_staff t JOIN users u ON u.id=t.user_id WHERE t.enabled=1 ORDER BY u.name')->fetchAll(PDO::FETCH_ASSOC);
$clarifications = $pdo->query("SELECT update_id,telegram_id,received_at,reply FROM telegram_updates
    WHERE outcome='clarify' AND reviewed_at IS NULL ORDER BY update_id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Integrations · PartnerHub</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="app.css">
</head>
<body class="workspace">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<main class="container py-4">
  <header class="overview-hero mb-4"><div><h1>Integrations</h1><p>Check courier connectivity and review storefront import failures.</p></div></header>
  <?php if ($error): ?><p class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
  <?php if ($message): ?><p class="alert alert-success" role="status"><?= htmlspecialchars($message) ?></p><?php endif; ?>
  <section class="data-panel mb-3">
    <header><h2>Steadfast</h2><span><?= getenv('PH_PARCEL_BRIDGE_URL') && strlen(getenv('PH_PARCEL_BRIDGE_TOKEN') ?: '') >= 32 ? 'Bridge configured' : 'Setup required' ?></span></header>
    <form method="post" class="px-3 pb-3">
      <?= csrf_field() ?>
      <button class="btn btn-dark" name="action" value="test">Test connection</button>
    </form>
    <form method="post" class="inventory-form" autocomplete="off"><?= csrf_field() ?>
      <label>Replace API key <input class="form-control" name="api_key" type="password" maxlength="256" autocomplete="new-password" required></label>
      <label>Replace secret key <input class="form-control" name="secret_key" type="password" maxlength="256" autocomplete="new-password" required></label>
      <div><button class="btn btn-outline-primary" name="action" value="configure_steadfast">Verify and save credentials</button></div>
    </form>
  </section>
  <section class="data-panel mt-3">
    <header><h2>Pending storefront deliveries</h2></header>
    <?php if (!$deliveries): ?><p class="px-3 pb-3">No pending deliveries.</p><?php else: ?>
    <div class="table-scroll"><table class="table">
      <thead><tr><th scope="col">Event</th><th scope="col">Attempts</th><th scope="col">Last result</th><th scope="col">Action</th></tr></thead>
      <tbody><?php foreach ($deliveries as $delivery): ?>
        <tr><th scope="row">#<?= (int)$delivery['id'] ?> <?= htmlspecialchars($delivery['topic']) ?></th>
          <td><?= (int)$delivery['attempts'] ?></td><td><?= htmlspecialchars($delivery['last_error'] ?? ($delivery['attempted_at'] ? 'Awaiting result' : 'Queued')) ?></td>
          <td><form method="post"><?= csrf_field() ?><input type="hidden" name="delivery_id" value="<?= (int)$delivery['id'] ?>">
            <button class="btn btn-outline-primary btn-sm" name="action" value="send"><?= $delivery['attempts'] ? 'Retry' : 'Send' ?></button>
          </form></td>
        </tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
  </section>
  <section class="data-panel" id="website-imports">
    <header><h2>Website import failures</h2><span><?= strlen(getenv('PH_WEBSITE_ORDER_TOKEN') ?: '') >= 32 ? 'Intake configured' : 'Setup required' ?></span></header>
    <?php if (!$failures): ?><p class="px-3 pb-3">No failed website imports.</p><?php else: ?>
    <div class="table-scroll"><table class="table">
      <thead><tr><th scope="col">Attempt</th><th scope="col">Reason</th><th scope="col">Received</th><th scope="col">Review</th></tr></thead>
      <tbody><?php foreach ($failures as $failure): ?>
        <tr><th scope="row"><?= (int)$failure['id'] ?></th><td><?= $failureLabels[$failure['reason']] ?></td><td><?= htmlspecialchars($failure['created_at']) ?></td>
          <td><?php if ($failure['reviewed_at']): ?>Reviewed<?php else: ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="import_id" value="<?= (int)$failure['id'] ?>">
              <button class="btn btn-outline-secondary btn-sm" name="action" value="review_import">Mark reviewed</button>
            </form>
          <?php endif; ?></td>
        </tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
  </section>
  <section class="data-panel mt-3" id="telegram">
    <header><h2>Telegram finance</h2><span><?= strlen(getenv('PH_TELEGRAM_WEBHOOK_SECRET') ?: '') >= 32 ? 'Receiver configured' : 'Setup required' ?></span></header>
    <form method="post" class="inventory-form"><?= csrf_field() ?>
      <label>Account alias <input class="form-control" name="alias" maxlength="32" required></label>
      <label>Finance account <select class="form-select" name="account_id" required>
        <option value="">Select account</option><?php foreach ($accounts as $account): ?><option value="<?= (int)$account['id'] ?>"><?= htmlspecialchars($account['name']) ?></option><?php endforeach; ?>
      </select></label>
      <div><button class="btn btn-dark" name="action" value="telegram_alias">Save alias</button></div>
    </form>
    <?php if ($aliases): ?><ul><?php foreach ($aliases as $alias): ?><li><?= htmlspecialchars($alias['alias']) ?> · <?= htmlspecialchars($alias['name']) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <form method="post" class="inventory-form"><?= csrf_field() ?>
      <label>Telegram user ID <input class="form-control" name="telegram_id" inputmode="numeric" pattern="[0-9]+" maxlength="16" required></label>
      <label>PartnerHub finance user <select class="form-select" name="user_id" required>
        <option value="">Select user</option><?php foreach ($financeUsers as $user): ?><option value="<?= (int)$user['id'] ?>"><?= htmlspecialchars($user['name']) ?></option><?php endforeach; ?>
      </select></label>
      <div><button class="btn btn-dark" name="action" value="telegram_staff">Approve user</button></div>
    </form>
    <?php if ($approvals): ?><div class="px-3 pb-3"><?php foreach ($approvals as $approval): ?>
      <form method="post" class="d-flex align-items-center gap-2 my-2"><?= csrf_field() ?>
        <input type="hidden" name="telegram_id" value="<?= (int)$approval['telegram_id'] ?>">
        <span><?= htmlspecialchars($approval['name']) ?> · <?= (int)$approval['telegram_id'] ?></span>
        <button class="btn btn-outline-secondary btn-sm" name="action" value="telegram_revoke">Revoke</button>
      </form>
    <?php endforeach; ?></div><?php endif; ?>
  </section>
  <section class="data-panel mt-3" id="telegram-clarifications">
    <header><h2>Telegram entries to clarify</h2></header>
    <?php if (!$clarifications): ?><p class="px-3 pb-3">No entries need clarification.</p><?php else: ?>
      <div class="px-3 pb-3"><?php foreach ($clarifications as $entry): ?>
        <form method="post" class="my-3"><?= csrf_field() ?>
          <input type="hidden" name="update_id" value="<?= (int)$entry['update_id'] ?>">
          <p>Update #<?= (int)$entry['update_id'] ?> · <?= htmlspecialchars($entry['received_at']) ?><br><?= htmlspecialchars($entry['reply']) ?></p>
          <button class="btn btn-outline-secondary" name="action" value="telegram_review">Mark reviewed</button>
        </form>
      <?php endforeach; ?></div>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
