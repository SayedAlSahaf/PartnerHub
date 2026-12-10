<?php
function money_cents($value): int {
    if (!is_scalar($value) || !preg_match('/^(-?)(\d{1,16})(?:\.(\d{1,2}))?$/D', (string) $value, $parts)) {
        throw new DomainException('Enter a valid amount with up to two decimal places.');
    }
    $cents = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');
    return $parts[1] === '-' ? -$cents : $cents;
}

function money_decimal(int $cents): string {
    return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . '.' . str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
}

function input_amount($value, bool $allowZero = false): string {
    $cents = money_cents($value);
    if ($cents < ($allowZero ? 0 : 1) || $cents > 999999999999) {
        throw new DomainException('Enter an amount within the allowed range.');
    }
    return money_decimal($cents);
}

function input_date($value): string {
    $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
    if (!$date || $date->format('Y-m-d') !== $value || $value < '1000-01-01') {
        throw new DomainException('Enter a valid date.');
    }
    return $value;
}

function begin_posting(PDO $pdo): void {
    $pdo->beginTransaction();
    $pdo->query('SELECT id FROM posting_lock WHERE id = 1 FOR UPDATE')->fetchColumn();
}

function require_funds(PDO $pdo, int $account, string $amount, string $day): void {
    $stmt = $pdo->prepare("SELECT MIN(points.balance) FROM (
      SELECT a.opening_balance + COALESCE(SUM(m.movement),0) AS balance
      FROM financial_accounts a LEFT JOIN v_account_movements m ON m.account_id=a.id AND m.txn_date<=?
      WHERE a.id=? GROUP BY a.id,a.opening_balance
      UNION ALL
      SELECT a.opening_balance + COALESCE(SUM(m.movement),0)
      FROM financial_accounts a JOIN (
        SELECT DISTINCT txn_date FROM v_account_movements WHERE account_id=? AND txn_date>?
      ) days LEFT JOIN v_account_movements m ON m.account_id=a.id AND m.txn_date<=days.txn_date
      WHERE a.id=? GROUP BY a.id,a.opening_balance,days.txn_date
    ) points");
    $stmt->execute([$day, $account, $account, $day, $account]);
    $available = $stmt->fetchColumn();
    if ($available === null || money_cents($available) < money_cents($amount)) {
        throw new DomainException('That account has insufficient funds on the posting date or a later date.');
    }
}

function audit_record(PDO $pdo, string $table, int $id, string $action, array $data, ?int $actor = null): void {
    $stmt = $pdo->prepare('INSERT INTO audit_logs (user_id, action, table_name, record_id, new_value) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$actor ?? $_SESSION['user_id'], $action, $table, $id, json_encode($data, JSON_THROW_ON_ERROR)]);
}

function db_error(PDO $pdo, Throwable $error): string {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($error instanceof DomainException) {
        return $error->getMessage();
    }
    if ($error instanceof PDOException && ($error->errorInfo[0] ?? '') === '45000') {
        return $error->errorInfo[2];
    }
    error_log('PartnerHub write failed (' . get_class($error) . ').');
    return 'Could not save the record. Check the details and try again.';
}

