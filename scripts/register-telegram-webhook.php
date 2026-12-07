<?php
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../includes/telegram_updates.php';

try {
    telegram_load_private_config();
    [$chat, $submitters, $approvers] = telegram_group_settings();
    $url = $argv[1] ?? '';
    $secret = getenv('PH_TELEGRAM_WEBHOOK_SECRET') ?: '';
    if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
        || !preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $secret)) {
        throw new DomainException('Provide the HTTPS webhook URL and a configured webhook secret.');
    }
    require __DIR__ . '/../config/db.php';
    $pdo->query('SELECT id FROM telegram_drafts LIMIT 0');
    $check = $pdo->prepare('SELECT 1 FROM users WHERE id=?');
    foreach ($approvers as $userId) {
        $check->execute([$userId]);
        if (!$check->fetchColumn()) {
            throw new DomainException('An approver does not exist in the hosted PartnerHub database.');
        }
    }
    $bot = telegram_api('getMe', []);
    if (strcasecmp($bot['username'] ?? '', getenv('PH_TELEGRAM_USERNAME')) !== 0) {
        throw new DomainException('The token belongs to a different Telegram bot.');
    }
    telegram_api('setWebhook', [
        'url'=>$url, 'secret_token'=>$secret, 'max_connections'=>1,
        'allowed_updates'=>['message','callback_query'],
    ]);
    $info = telegram_api('getWebhookInfo', []);
    if (($info['url'] ?? '') !== $url) {
        throw new RuntimeException('Telegram did not report the expected webhook URL.');
    }
    echo "Webhook registered. Send a test message to your Telegram group.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
