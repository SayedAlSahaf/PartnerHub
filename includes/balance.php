<?php
function account_balance(PDO $pdo, int $id): float {
  $stmt = $pdo->prepare(
    "SELECT a.opening_balance
     + COALESCE((SELECT SUM(amount) FROM transactions WHERE account_id=a.id AND status='active' AND type IN ('income','capital')),0)
     - COALESCE((SELECT SUM(amount) FROM transactions WHERE account_id=a.id AND status='active' AND type IN ('expense','withdrawal','supplier_payment','transfer')),0)
     + COALESCE((SELECT SUM(amount) FROM transactions WHERE to_account_id=a.id AND status='active' AND type='transfer'),0)
     FROM financial_accounts a WHERE a.id = ?"
  );
  $stmt->execute([$id]);
  return (float) $stmt->fetchColumn();
}