<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../includes/telegram_updates.php';

if (($argv[1] ?? '') === '--ids') {
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', getenv('PH_TELEGRAM_TOKEN') ?: '')) {
        exit("Set PH_TELEGRAM_TOKEN first.\n");
    }
    foreach (telegram_api('getUpdates', ['allowed_updates'=>['message','callback_query']]) as $update) {
        $message = $update['message'] ?? [];
        if (preg_match('/^\/setup(?:@[a-z0-9_]+)?$/iD', $message['text'] ?? '') && isset($message['from']['id'])) {
            printf("Chat ID: %s | Sender ID: %s\n", $message['chat']['id'], $message['from']['id']);
        }
    }
    exit;
}

try {
    [$chat, $submitters, $approvers] = telegram_group_settings();
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
require __DIR__ . '/../config/db.php';
$pdo->query('SELECT id FROM telegram_drafts LIMIT 0');
$findUser = $pdo->prepare('SELECT id FROM users WHERE id=?');
foreach ($approvers as $user) {
    $findUser->execute([$user]);
    if (!$findUser->fetchColumn()) {
        exit("Every approver must map to an existing PartnerHub user.\n");
    }
}
$lock = $pdo->query("SELECT GET_LOCK('partnerhub_telegram_worker', 0)")->fetchColumn();
if ((int) $lock !== 1) {
    exit("A Telegram worker is already running.\n");
}

$offset = 0;
fwrite(STDOUT, "HushMan is running. Send a command in your Telegram group.\n");
while (true) {
    try {
        $updates = telegram_api('getUpdates', ['offset'=>$offset, 'timeout'=>25, 'allowed_updates'=>['message','callback_query']]);
        foreach ($updates as $update) {
            telegram_worker_update($pdo, $update, $chat, $submitters, $approvers);
            $offset = $update['update_id'] + 1;
        }
    } catch (Throwable $error) {
        error_log($error->getMessage());
        sleep(3);
    }
}
