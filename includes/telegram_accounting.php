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

function telegram_parse_sentence(string $text, string $today, array $accounts): ?array {
    $text = trim($text);
    $normalized = strtr($text, ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9']);
    $expense = preg_match('/\b(paid|spent|sent|expense|cost|dilam|pay korlam)\b|দিলাম|দিয়েছি|খরচ|পরিশোধ/iu', $text);
    $receipt = preg_match('/\b(received|recoved|recieved|got|collected|credited|paisi)\b|পেলাম|পেয়েছি|পেয়েছি|জমা/iu', $text);
    $sale = preg_match('/\b(new sale|counter sale|cash sale|new sales|counter sales)\b|নতুন বিক্রি/iu', $text);
    $transfer = preg_match('/\b(transfer(?:red)?|moved)\b|ট্রান্সফার/iu', $text);
    if (!$expense && !$receipt && !$sale && !$transfer) {
        return null;
    }

    preg_match_all('/(?<![\p{L}\d.,])(?:৳\s*)?(\d{1,3}(?:,\d{3})+|\d{1,10})(\.\d{1,2})?\s*(k\b|হাজার)?(?![\p{L}\d.,])/iu', $normalized, $amounts, PREG_SET_ORDER);
    if (count($amounts) !== 1) {
        throw new DomainException('Include one amount, for example “Paid 2k shop rent from bKash”.');
    }
    $amount = str_replace(',', '', $amounts[0][1]) . ($amounts[0][2] ?? '') . (empty($amounts[0][3]) ? '' : 'k');
    if ($transfer) {
        if (!preg_match('/\bfrom\s+(.+?)\s+to\s+(.+?)[.!]?$/iu', $text, $route)) {
            throw new DomainException('For a transfer, write “Transferred 2k from bKash to City Bank”.');
        }
        return telegram_parse('transfer', "{$amount} {$route[1]} | {$route[2]}", $today, $accounts);
    }
    $aliases = ['বিকাশ'=>'bkash', 'ক্যাশ'=>'cash', 'নগদ'=>'nagad', 'ব্যাংক'=>'bank', 'cash'=>'cash', 'bkash'=>'bkash', 'nagad'=>'nagad', 'bank'=>'bank'];
    $mentioned = [];
    foreach (array_unique(array_merge(array_column($accounts, 'name'), array_keys($aliases))) as $label) {
        if (!preg_match('/(?<![\p{L}\d])' . preg_quote($label, '/') . '(?![\p{L}\d])/iu', $text)) {
            continue;
        }
        $id = telegram_account($aliases[$label] ?? $label, $accounts);
        $mentioned[$id] = $id;
    }
    if (count($mentioned) !== 1) {
        throw new DomainException('Tell me which PartnerHub account the money went into or came out of.');
    }
    $names = array_column($accounts, 'name', 'id');
    $account = $names[reset($mentioned)];
    if (preg_match('/\b(steadfast|invoice|loan|capital|refund|payout|settlement)\b/iu', $text) || ($receipt && !$sale)) {
        $total = preg_replace('/k$/i', '', $amount);
        $total = input_amount(money_decimal(money_cents($total) * (str_ends_with($amount, 'k') ? 1000 : 1)));
        throw new DomainException("I found ৳{$total} and {$account}. What was the payment for? If it was a new sale, send “Received {$amount} in {$account} for a new sale”. If it settles a sale or invoice you already recorded, the bot needs the original record before it can account for the payout.");
    }
    if ($expense && $sale) {
        throw new DomainException('Please send the expense and sale as separate messages.');
    }
    return telegram_parse($expense ? 'expense' : 'sale', "{$amount} {$account} | {$text}", $today, $accounts);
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
