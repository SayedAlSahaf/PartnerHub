<?php
require_once __DIR__ . '/finance.php';

function telegram_finance(PDO $pdo, array $update): ?array {
    $id = $update['update_id'] ?? null;
    $message = $update['message'] ?? [];
    $sender = $message['from']['id'] ?? null;
    $chat = $message['chat'] ?? [];
    $text = $message['text'] ?? null;
    if (!is_int($id) || $id < 0 || !is_int($sender) || $sender < 1 || ($chat['id'] ?? null) !== $sender
        || ($chat['type'] ?? null) !== 'private' || !is_string($text)
        || !preg_match('/^\/?(?:income|expense)\b/i',trim($text))) return null;
    $stmt = $pdo->prepare("SELECT u.id FROM telegram_staff s JOIN users u ON u.id=s.user_id
      WHERE s.telegram_id=? AND s.enabled=1 AND u.role IN ('admin','finance')");
    $stmt->execute([$sender]);
    $actor = (int)$stmt->fetchColumn();
    if (!$actor) return null;
    $stmt = $pdo->prepare('SELECT telegram_id,reply FROM telegram_updates WHERE update_id=?');
    $stmt->execute([$id]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        return (int)$existing['telegram_id'] === $sender ? ['method'=>'sendMessage','chat_id'=>$sender,'text'=>$existing['reply']] : null;
    }
    $transaction = null;
    $outcome = 'clarify';
    $reply = 'Send the type, exact amount and one account alias, for example income 500 cash.';
    if (preg_match('/^\/?(income|expense)[ \t]+(\d{1,10}(?:\.\d{1,2})?)[ \t]+([a-z][a-z0-9_-]{0,31})$/iD',trim($text),$parts)) {
        $stmt = $pdo->prepare('SELECT a.id,a.name FROM telegram_aliases t JOIN financial_accounts a ON a.id=t.account_id WHERE t.alias=?');
        $stmt->execute([strtolower($parts[3])]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$account) {
            $reply = 'Which account should I use? Resend the entry with one approved account alias.';
        } else {
            try {
                $type = strtolower($parts[1]);
                $amount = input_amount($parts[2]);
                $transaction = finance_post($pdo,$type,$amount,date('Y-m-d'),(int)$account['id'],'Telegram','',$actor);
                $outcome = 'posted';
                $reply = "Recorded $type of BDT $amount in {$account['name']}.";
            } catch (DomainException $e) {
                $outcome = 'rejected';
                $reply = $e->getMessage();
            }
        }
    }
    $stmt = $pdo->prepare('INSERT INTO telegram_updates (update_id,telegram_id,transaction_id,outcome,reply) VALUES (?,?,?,?,?)');
    $stmt->execute([$id,$sender,$transaction,$outcome,$reply]);
    return ['method'=>'sendMessage','chat_id'=>$sender,'text'=>$reply];
}
