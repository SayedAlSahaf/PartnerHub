<?php
// Call after begin_posting() for both staff forms and authenticated integrations.
function finance_post(PDO $pdo, string $type, string $amount, string $day, int $account,
                      string $category, string $note, int $actor): int {
    if (!in_array($type,['income','expense'],true) || $day > date('Y-m-d')) {
        throw new DomainException('Choose a valid transaction type and a date through today.');
    }
    if ($type === 'expense') {
        $closed = $pdo->prepare('SELECT 1 FROM monthly_closings WHERE month_start=?');
        $closed->execute([substr($day,0,7).'-01']);
        if ($closed->fetchColumn()) throw new DomainException('This reporting month is closed.');
        require_funds($pdo,$account,$amount,$day);
    }
    $stmt = $pdo->prepare('INSERT INTO transactions (txn_date,type,amount,account_id,category,note,created_by) VALUES (?,?,?,?,?,?,?)');
    $stmt->execute([$day,$type,$amount,$account,$category,$note,$actor]);
    $id = (int)$pdo->lastInsertId();
    audit_record($pdo,'transactions',$id,'create',[$type,$amount,$account,$day],$actor);
    return $id;
}
