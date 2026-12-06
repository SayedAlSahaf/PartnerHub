CREATE TABLE purchase_invoice_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT NOT NULL,
  description VARCHAR(150) NOT NULL,
  quantity INT NOT NULL CHECK (quantity > 0),
  unit_cost DECIMAL(12,2) NOT NULL CHECK (unit_cost > 0),
  FOREIGN KEY (invoice_id) REFERENCES purchase_invoices(id)
);

CREATE TABLE monthly_closings (
  month_start DATE PRIMARY KEY,
  revenue DECIMAL(18,2) NOT NULL,
  returns_amount DECIMAL(18,2) NOT NULL,
  cogs DECIMAL(18,2) NOT NULL,
  expenses DECIMAL(18,2) NOT NULL,
  reserve_amount DECIMAL(18,2) NOT NULL DEFAULT 0,
  closed_by INT NOT NULL,
  closed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (closed_by) REFERENCES users(id)
);

CREATE TABLE profit_allocations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  month_start DATE NOT NULL,
  partner_id INT NOT NULL,
  share_percent DECIMAL(5,2) NOT NULL CHECK (share_percent BETWEEN 0 AND 100),
  entitlement DECIMAL(18,2) NOT NULL CHECK (entitlement >= 0),
  UNIQUE (month_start, partner_id),
  FOREIGN KEY (month_start) REFERENCES monthly_closings(month_start),
  FOREIGN KEY (partner_id) REFERENCES partners(id)
);

CREATE TABLE profit_payouts (
  transaction_id INT PRIMARY KEY,
  allocation_id INT NOT NULL,
  FOREIGN KEY (transaction_id) REFERENCES transactions(id),
  FOREIGN KEY (allocation_id) REFERENCES profit_allocations(id)
);

CREATE TABLE posting_lock (id INT PRIMARY KEY);
INSERT INTO posting_lock VALUES (1);
CREATE INDEX ix_transaction_date ON transactions(txn_date, status, type);

CREATE VIEW v_account_movements AS
SELECT account_id, txn_date,
       CASE WHEN type IN ('income', 'capital') THEN amount ELSE -amount END AS movement
FROM transactions WHERE status = 'active'
UNION ALL
SELECT to_account_id, txn_date, amount
FROM transactions WHERE status = 'active' AND type = 'transfer';

CREATE VIEW v_account_balances AS
SELECT a.id, a.name, a.type, a.opening_balance,
       a.opening_balance + COALESCE(SUM(m.movement), 0) AS balance
FROM financial_accounts a LEFT JOIN v_account_movements m ON m.account_id = a.id
GROUP BY a.id, a.name, a.type, a.opening_balance;

CREATE VIEW v_invoice_dues AS
SELECT i.id, i.supplier_id, i.invoice_no, i.invoice_date, i.due_date, i.total_amount,
       COALESCE(SUM(CASE WHEN t.status = 'active' THEN p.amount END), 0) AS paid,
       i.total_amount - COALESCE(SUM(CASE WHEN t.status = 'active' THEN p.amount END), 0) AS outstanding
FROM purchase_invoices i
LEFT JOIN supplier_payments p ON p.invoice_id = i.id
LEFT JOIN transactions t ON t.id = p.transaction_id
GROUP BY i.id, i.supplier_id, i.invoice_no, i.invoice_date, i.due_date, i.total_amount;

CREATE VIEW v_profit_entitlements AS
SELECT a.id, a.month_start, a.partner_id, a.share_percent, a.entitlement,
       COALESCE(p.paid, 0) AS paid, a.entitlement - COALESCE(p.paid, 0) AS unpaid
FROM profit_allocations a
LEFT JOIN (
  SELECT pp.allocation_id, SUM(t.amount) AS paid
  FROM profit_payouts pp JOIN transactions t ON t.id = pp.transaction_id
  WHERE t.status = 'active' GROUP BY pp.allocation_id
) p ON p.allocation_id = a.id;

DELIMITER //
CREATE FUNCTION calculate_gross_profit(
    revenue DECIMAL(18,2), refunds DECIMAL(18,2), cogs DECIMAL(18,2)
) RETURNS DECIMAL(18,2)
DETERMINISTIC NO SQL
RETURN revenue - refunds - cogs//

CREATE PROCEDURE record_supplier_payment(
    IN invoice INT, IN account INT, IN payment DECIMAL(12,2),
    IN payment_day DATE, IN actor INT
)
SQL SECURITY INVOKER
BEGIN
  DECLARE supplier INT;
  DECLARE txn INT;
  DECLARE payment_id INT;
  DECLARE amount_due DECIMAL(18,2);
  DECLARE available DECIMAL(18,2);
  DECLARE locked INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION
  BEGIN
    ROLLBACK;
    RESIGNAL;
  END;

  START TRANSACTION;
  SELECT id INTO locked FROM posting_lock WHERE id = 1 FOR UPDATE;
  IF NOT EXISTS (SELECT 1 FROM users WHERE id = actor AND role IN ('admin','finance')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only finance users can record payments.';
  END IF;
  SELECT supplier_id, outstanding INTO supplier, amount_due FROM v_invoice_dues
    WHERE id = invoice AND invoice_date <= payment_day;
  SELECT balance INTO available FROM v_account_balances WHERE id = account;
  IF payment_day IS NULL OR payment_day > CURRENT_DATE
      OR payment IS NULL OR payment <= 0 OR supplier IS NULL OR available IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Check the invoice, account, date, and payment amount.';
  END IF;
  IF payment > amount_due OR payment > available THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment exceeds the invoice due or the available account balance.';
  END IF;
  INSERT INTO transactions (txn_date, type, amount, account_id, supplier_id, category, created_by)
    VALUES (payment_day, 'supplier_payment', payment, account, supplier, 'Supplier payment', actor);
  SET txn = LAST_INSERT_ID();
  INSERT INTO supplier_payments (invoice_id, transaction_id, amount, payment_date)
    VALUES (invoice, txn, payment, payment_day);
  SET payment_id = LAST_INSERT_ID();
  INSERT INTO audit_logs (user_id, action, table_name, record_id, new_value)
    VALUES (actor, 'create', 'supplier_payments', payment_id,
            JSON_OBJECT('invoice_id', invoice, 'amount', payment, 'account_id', account));
  COMMIT;
END//
DELIMITER ;

