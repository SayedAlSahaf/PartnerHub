<?php
require __DIR__ . '/../../includes/telegram_updates.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}

try {
    telegram_load_private_config();
    $secret = getenv('PH_TELEGRAM_WEBHOOK_SECRET') ?: '';
    if (!preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $secret)) {
        throw new RuntimeException('Telegram webhook secret is not configured.');
    }
    if (!hash_equals($secret, $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '')) {
        http_response_code(403);
        exit;
    }

    $body = file_get_contents('php://input', false, null, 0, 131073);
    if ($body === false || strlen($body) > 131072) {
        http_response_code(413);
        exit;
    }
    $update = json_decode($body, true);
    if (!is_array($update) || !is_int($update['update_id'] ?? null)) {
        http_response_code(400);
        exit;
    }

    [$chat, $submitters, $approvers] = telegram_group_settings();
    require __DIR__ . '/../../config/db.php';
    telegram_worker_update($pdo, $update, $chat, $submitters, $approvers);
    http_response_code(204);
} catch (Throwable $error) {
    error_log('HushMan webhook failed: ' . $error->getMessage());
    http_response_code(503);
}
