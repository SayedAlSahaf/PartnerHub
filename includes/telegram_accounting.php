<?php

require_once __DIR__ . '/write.php';

function telegram_account(string $label, array $accounts): int {
    $label = mb_strtolower(trim($label));
    $label = strtr($label, ['বিকাশ' => 'bkash', 'ক্যাশ' => 'cash', 'নগদ' => 'nagad', 'ব্যাংক' => 'bank']);
    $matches = array_values(array_filter($accounts, static fn ($account) => mb_strtolower($account['name']) === $label));
    if (!$matches) {
        $matches = array_values(array_filter($accounts, static fn ($account) => $account['type'] === $label));
    }
    if (count($matches) !== 1) {
        throw new DomainException('Use the exact account name shown in PartnerHub.');
    }
    return (int) $matches[0]['id'];
}

function telegram_parse(string $command, string $text, string $today, array $accounts): array {
    $text = strtr(trim($text), ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9']);
    if (!preg_match('/^৳?\s*(\d{1,10}(?:\.\d{1,2})?)\s*(k\b|হাজার)?\s+(.+)$/iuD', $text, $parts)) {
        throw new DomainException('Start with the amount, for example /expense 2k bKash | shop rent');
    }

    $amount = input_amount(money_decimal(money_cents($parts[1]) * (empty($parts[2]) ? 1 : 1000)));
    $fields = array_map('trim', explode('|', $parts[3]));
    if (count($fields) !== 2 || in_array('', $fields, true)) {
        throw new DomainException('Use /expense 2k bKash | shop rent, /sale 3k Cash | counter sales, or /transfer 5k bKash | Bank.');
    }

    $from = telegram_account($fields[0], $accounts);
    $to = null;
    $type = ['expense' => 'expense', 'sale' => 'income', 'transfer' => 'transfer'][$command];
    $category = 'Sales';
    if ($type === 'expense') {
        $category = match (true) {
            preg_match('/\brent\b|ভাড়া|ভাড়া/iu', $fields[1]) === 1 => 'Rent',
            preg_match('/\b(delivery|courier|shipping)\b|ডেলিভারি/iu', $fields[1]) === 1 => 'Delivery',
            preg_match('/\b(packaging|packing)\b|প্যাকেজিং/iu', $fields[1]) === 1 => 'Packaging',
            preg_match('/\b(ads|advertising)\b|বিজ্ঞাপন/iu', $fields[1]) === 1 => 'Advertising',
            default => 'Other expense',
        };
    }
    if ($type === 'transfer') {
        $to = telegram_account($fields[1], $accounts);
        if ($from === $to) {
            throw new DomainException('Choose two different accounts.');
        }
        $category = 'Transfer';
    }

    $note = $type === 'transfer' ? '' : $fields[1];
    if (mb_strlen($note) > 255) {
        throw new DomainException('Use a description of up to 255 characters.');
    }
    return ['type'=>$type, 'amount'=>$amount, 'day'=>$today, 'from'=>$from, 'to'=>$to, 'category'=>$category, 'note'=>$note];
}

function telegram_resolve(PDO $pdo, string $chat, int $id, string $sender, string $action, ?int $approver): string {
    begin_posting($pdo);
    $lookup = $pdo->prepare('SELECT * FROM telegram_drafts WHERE id=? AND chat_id=? FOR UPDATE');
    $lookup->execute([$id, $chat]);
    $draft = $lookup->fetch(PDO::FETCH_ASSOC);
    if (!$draft || ($approver === null && ($action !== 'cancel' || (string) $draft['sender_id'] !== $sender))) {
        throw new DomainException('You do not have permission for this action.');
    }
    if ($draft['status'] === 'posted') {
        $pdo->commit();
        return 'Already posted as TXN-' . $draft['transaction_id'];
    }
    if ($draft['status'] === 'cancelled') {
        $pdo->commit();
        return 'Draft cancelled.';
    }
    if ($action === 'cancel') {
        $pdo->prepare("UPDATE telegram_drafts SET status='cancelled' WHERE id=?")->execute([$id]);
        $pdo->commit();
        return 'Draft cancelled.';
    }

    $entry = json_decode($draft['payload'], true, 512, JSON_THROW_ON_ERROR);
    if ($pdo->query("SHOW TABLES LIKE 'monthly_closings'")->fetchColumn()) {
        $closed = $pdo->prepare('SELECT 1 FROM monthly_closings WHERE month_start=?');
        $closed->execute([substr($entry['day'], 0, 7) . '-01']);
        if ($closed->fetchColumn()) {
            throw new DomainException('This reporting month is closed.');
        }
    }
    if ($entry['type'] !== 'income') {
        require_funds($pdo, $entry['from'], $entry['amount'], $entry['day']);
    }

    $categoryColumn = 'category';
    $categoryValue = $entry['category'];
    if ($pdo->query("SHOW COLUMNS FROM transactions LIKE 'category_id'")->fetchColumn()) {
        $categoryColumn = 'category_id';
        $categoryValue = null;
        if ($entry['type'] !== 'transfer') {
            $lookup = $pdo->prepare('SELECT id FROM categories WHERE kind=? AND name=?');
            $label = $entry['category'] === 'Advertising' ? 'Marketing' : $entry['category'];
            $lookup->execute([$entry['type'], $label]);
            $categoryValue = $lookup->fetchColumn();
            if ($categoryValue === false) {
                throw new DomainException('The matching PartnerHub category is missing.');
            }
        }
    }
    $statement = $pdo->prepare("INSERT INTO transactions (txn_date,type,amount,account_id,to_account_id,{$categoryColumn},note,created_by) VALUES (?,?,?,?,?,?,?,?)");
    $statement->execute([$entry['day'], $entry['type'], $entry['amount'], $entry['from'], $entry['to'], $categoryValue, $entry['note'], $approver]);
    $transaction = (int) $pdo->lastInsertId();
    audit_record($pdo, 'transactions', $transaction, 'create', ['telegram_draft_id'=>$id, 'entry'=>$entry], $approver);
    $pdo->prepare("UPDATE telegram_drafts SET status='posted', transaction_id=?, approved_by=? WHERE id=?")->execute([$transaction, $approver, $id]);
    $pdo->commit();
    return 'Posted as TXN-' . $transaction;
}
