<?php

require_once __DIR__ . '/telegram_accounting.php';

function telegram_load_private_config(): void {
    $path = __DIR__ . '/../config/telegram.php';
    if (is_file($path)) {
        require $path;
    }
}

function telegram_group_settings(): array {
    $chat = getenv('PH_TELEGRAM_CHAT_ID') ?: '';
    $submitters = array_filter(array_map('trim', explode(',', getenv('PH_TELEGRAM_SUBMITTERS') ?: '')));
    $approvers = json_decode(getenv('PH_TELEGRAM_APPROVERS') ?: '{}', true, 512, JSON_THROW_ON_ERROR);
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', getenv('PH_TELEGRAM_TOKEN') ?: '')
        || !preg_match('/^-[1-9]\d*$/D', $chat)
        || !preg_match('/^[a-zA-Z0-9_]+$/D', getenv('PH_TELEGRAM_USERNAME') ?: '')
        || !is_array($approvers) || !$approvers) {
        throw new DomainException('Set the token, bot username, group chat ID and approver mapping.');
    }
    foreach ($approvers as $sender => $user) {
        if (!ctype_digit((string) $sender) || !is_int($user) || $user < 1) {
            throw new DomainException('Approvers must map Telegram IDs to integer PartnerHub user IDs.');
        }
    }
    return [$chat, $submitters, $approvers];
}

function telegram_api(string $method, array $payload): array|bool {
    $token = getenv('PH_TELEGRAM_TOKEN');
    $request = curl_init("https://api.telegram.org/bot{$token}/{$method}");
    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode((object) $payload, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 35,
    ]);
    $response = curl_exec($request);
    $result = is_string($response) ? json_decode($response, true) : null;
    if (!($result['ok'] ?? false)) {
        throw new RuntimeException("Telegram request failed: {$method}.");
    }
    return $result['result'];
}

function telegram_answer_callback(array $callback, string $message): void {
    try {
        telegram_api('answerCallbackQuery', [
            'callback_query_id'=>$callback['id'],
            'text'=>mb_substr($message, 0, 190),
            'show_alert'=>true,
        ]);
    } catch (RuntimeException $error) {
        // Callback acknowledgements expire. Their failure must not replay a database action.
        error_log('Could not acknowledge a Telegram button press. Continuing with the next update.');
    }
}

function telegram_worker_update(PDO $pdo, array $update, string $chat, array $submitters, array $approvers): void {
    $callback = $update['callback_query'] ?? null;
    $message = $callback['message'] ?? $update['message'] ?? [];
    if ((string) ($message['chat']['id'] ?? '') !== $chat) {
        return;
    }

    $sender = (string) ($callback['from']['id'] ?? $message['from']['id'] ?? '');
    if (!in_array($sender, $submitters, true) && !isset($approvers[$sender])) {
        if ($callback) {
            telegram_answer_callback($callback, 'Access denied.');
        }
        return;
    }

    if ($callback) {
        if (!preg_match('/^(approve|cancel):(\d+)$/D', $callback['data'] ?? '', $action)) {
            return;
        }
        try {
            $result = telegram_resolve($pdo, $chat, (int) $action[2], $sender, $action[1], $approvers[$sender] ?? null);
        } catch (Throwable $error) {
            $result = db_error($pdo, $error);
        }
        telegram_answer_callback($callback, $result);
        if (preg_match('/^(?:Already posted as TXN-\d+|Posted as TXN-\d+|Draft cancelled\.)$/D', $result)) {
            $draftText = $message['text'] ?? '';
            $status = preg_replace('/^Already posted as /', 'Posted as ', $result);
            if (!str_ends_with($draftText, "\n\n" . $status)) {
                try {
                    telegram_api('editMessageText', [
                        'chat_id'=>$chat,
                        'message_id'=>$message['message_id'],
                        'text'=>$draftText . "\n\n" . $status,
                        'reply_markup'=>['inline_keyboard'=>[]],
                    ]);
                } catch (RuntimeException $error) {
                    error_log('Could not update the Telegram draft message. Its database status was saved.');
                }
            }
        }
        return;
    }

    $text = trim($message['text'] ?? '');
    $isCommand = preg_match('/^\/(expense|sale|transfer|entry)(?:@([a-z0-9_]+))?(?:\s+(.+))?$/iuD', $text, $command);
    if ($text === '' || (str_starts_with($text, '/') && !$isCommand)) {
        return;
    }
    if (!empty($command[2]) && strcasecmp($command[2], getenv('PH_TELEGRAM_USERNAME')) !== 0) {
        return;
    }

    $reply = ['chat_id'=>$chat, 'reply_parameters'=>['message_id'=>$message['message_id']]];
    try {
        $accounts = $pdo->query('SELECT id,name,type FROM financial_accounts')->fetchAll(PDO::FETCH_ASSOC);
        $kind = strtolower($command[1] ?? 'entry');
        $entry = $kind === 'entry'
            ? telegram_parse_sentence($isCommand ? ($command[3] ?? '') : $text, date('Y-m-d'), $accounts)
            : telegram_parse($kind, $command[3] ?? '', date('Y-m-d'), $accounts);
        if ($entry === null) {
            if ($isCommand) {
                telegram_api('sendMessage', $reply + ['text'=>'Tell me what happened, for example “Paid 2k shop rent from bKash”.']);
            }
            return;
        }
        $lookup = $pdo->prepare('SELECT id,payload,status,reply_message_id FROM telegram_drafts WHERE chat_id=? AND message_id=?');
        $lookup->execute([$chat, $message['message_id']]);
        $draft = $lookup->fetch(PDO::FETCH_ASSOC);
        if ($draft && ($draft['reply_message_id'] !== null || $draft['status'] !== 'pending')) {
            return;
        }
        if ($draft) {
            $id = $draft['id'];
            $entry = json_decode($draft['payload'], true, 512, JSON_THROW_ON_ERROR);
        } else {
            $save = $pdo->prepare('INSERT INTO telegram_drafts (chat_id,message_id,sender_id,original_text,payload) VALUES (?,?,?,?,?)');
            $save->execute([$chat,$message['message_id'],$sender,$message['text'],json_encode($entry, JSON_THROW_ON_ERROR)]);
            $id = $pdo->lastInsertId();
        }
        $names = array_column($accounts, 'name', 'id');
        $account = $names[$entry['from']];
        if ($entry['to'] !== null) {
            $account .= ' → ' . $names[$entry['to']];
        }
        $reply['text'] = "{$entry['day']} | ৳{$entry['amount']} | {$entry['category']}\n{$account}\n{$entry['note']}";
        $reply['reply_markup'] = ['inline_keyboard'=>[[
            ['text'=>'Approve', 'callback_data'=>"approve:{$id}"],
            ['text'=>'Cancel', 'callback_data'=>"cancel:{$id}"],
        ]]];
    } catch (DomainException $error) {
        $reply['text'] = $error->getMessage();
    }
    $sent = telegram_api('sendMessage', $reply);
    if (isset($id)) {
        $pdo->prepare('UPDATE telegram_drafts SET reply_message_id=? WHERE id=?')->execute([$sent['message_id'], $id]);
    }
}
