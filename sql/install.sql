CREATE DATABASE taskmate CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE taskmate;
CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(150) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','partner','finance') NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE partners (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  name VARCHAR(100) NOT NULL,
  share_percent DECIMAL(5,2) NOT NULL,
  status ENUM('active','inactive') DEFAULT 'active',
  FOREIGN KEY (user_id) REFERENCES users(id)
);

CREATE TABLE financial_accounts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  type ENUM('cash','bank','bkash','nagad','other') NOT NULL,
  opening_balance DECIMAL(12,2) NOT NULL DEFAULT 0.00
);

CREATE TABLE suppliers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  phone VARCHAR(30),
  address VARCHAR(255)
);

CREATE TABLE transactions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  txn_date DATE NOT NULL,
  type ENUM('income','expense','transfer','capital','withdrawal','supplier_payment') NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  account_id INT NOT NULL,
  to_account_id INT NULL,
  partner_id INT NULL,
  supplier_id INT NULL,
  category VARCHAR(100),
  note VARCHAR(255),
  status ENUM('active','voided') DEFAULT 'active',
  created_by INT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (account_id) REFERENCES financial_accounts(id),
  FOREIGN KEY (to_account_id) REFERENCES financial_accounts(id),
  FOREIGN KEY (partner_id) REFERENCES partners(id),
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id),
  FOREIGN KEY (created_by) REFERENCES users(id)
);

CREATE TABLE purchase_invoices (
  id INT AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT NOT NULL,
  invoice_no VARCHAR(50),
  invoice_date DATE NOT NULL,
  due_date DATE,
  total_amount DECIMAL(12,2) NOT NULL,
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id)
);
CREATE TABLE supplier_payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT NOT NULL,
  transaction_id INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  payment_date DATE NOT NULL,
  FOREIGN KEY (invoice_id) REFERENCES purchase_invoices(id),
  FOREIGN KEY (transaction_id) REFERENCES transactions(id)
);

CREATE TABLE audit_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  action VARCHAR(50) NOT NULL,
  table_name VARCHAR(50) NOT NULL,
  record_id INT NOT NULL,
  old_value TEXT NULL,
  new_value TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id)
);
CREATE TABLE sales_summaries (
  id INT AUTO_INCREMENT PRIMARY KEY,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  delivered_revenue DECIMAL(12,2) NOT NULL,
  returns_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  cogs DECIMAL(12,2) NOT NULL,
  note VARCHAR(255),
  status ENUM('active','voided') DEFAULT 'active',
  created_by INT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id)
);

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




CREATE TABLE IF NOT EXISTS inventory_variants (
  id INT AUTO_INCREMENT PRIMARY KEY,
  sku VARCHAR(64) NOT NULL UNIQUE,
  product_name VARCHAR(120) NOT NULL,
  colour VARCHAR(48) NOT NULL,
  size VARCHAR(32) NOT NULL,
  reorder_level INT NOT NULL DEFAULT 0 CHECK (reorder_level >= 0),
  UNIQUE (product_name, colour, size)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS inventory_movements (
  id INT AUTO_INCREMENT PRIMARY KEY,
  variant_id INT NOT NULL,
  kind ENUM('opening','receipt','sale','return','adjust_in','adjust_out') NOT NULL,
  channel ENUM('internal','supplier','website','offline','social') NOT NULL,
  reference_no VARCHAR(100) NOT NULL,
  quantity_delta INT NOT NULL,
  invoice_item_id INT UNIQUE,
  created_by INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (variant_id, kind, channel, reference_no),
  INDEX (channel, created_at),
  FOREIGN KEY (variant_id) REFERENCES inventory_variants(id),
  FOREIGN KEY (invoice_item_id) REFERENCES purchase_invoice_items(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  CHECK ((kind IN ('sale','adjust_out') AND quantity_delta < 0)
      OR (kind IN ('opening','receipt','return','adjust_in') AND quantity_delta > 0)),
  CHECK ((kind = 'receipt' AND channel = 'supplier' AND invoice_item_id IS NOT NULL)
      OR (kind IN ('sale','return') AND channel IN ('website','offline','social') AND invoice_item_id IS NULL)
      OR (kind IN ('opening','adjust_in','adjust_out') AND channel = 'internal' AND invoice_item_id IS NULL))
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW v_inventory_stock AS
SELECT v.id, v.sku, v.product_name, v.colour, v.size, v.reorder_level,
       COALESCE(SUM(m.quantity_delta), 0) AS on_hand
FROM inventory_variants v
LEFT JOIN inventory_movements m ON m.variant_id = v.id
GROUP BY v.id, v.sku, v.product_name, v.colour, v.size, v.reorder_level;

CREATE OR REPLACE VIEW v_supplier_ageing AS
SELECT supplier_id,
       SUM(CASE WHEN due_date IS NULL THEN outstanding ELSE 0 END) AS undated,
       SUM(CASE WHEN DATEDIFF(CURRENT_DATE, due_date) <= 0 THEN outstanding ELSE 0 END) AS current_due,
       SUM(CASE WHEN DATEDIFF(CURRENT_DATE, due_date) BETWEEN 1 AND 30 THEN outstanding ELSE 0 END) AS overdue_1_30,
       SUM(CASE WHEN DATEDIFF(CURRENT_DATE, due_date) BETWEEN 31 AND 60 THEN outstanding ELSE 0 END) AS overdue_31_60,
       SUM(CASE WHEN DATEDIFF(CURRENT_DATE, due_date) > 60 THEN outstanding ELSE 0 END) AS overdue_61_plus
FROM v_invoice_dues WHERE outstanding > 0 GROUP BY supplier_id;



CREATE TABLE IF NOT EXISTS orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  channel ENUM('website','social','offline') NOT NULL,
  reference_no VARCHAR(80) NOT NULL,
  customer_name VARCHAR(100) NOT NULL,
  phone VARCHAR(30) NOT NULL,
  address VARCHAR(255) NOT NULL,
  note VARCHAR(500) NOT NULL DEFAULT '',
  cod_amount DECIMAL(12,2) NOT NULL CHECK (cod_amount >= 0),
  status ENUM('pending_confirmation','ready','booking','booked','cancelled') NOT NULL,
  parcel_id VARCHAR(100) UNIQUE,
  booked_at DATETIME,
  booking_started_at DATETIME,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (channel,reference_no),
  INDEX (status,id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS order_items (
  order_id INT NOT NULL,
  variant_id INT NOT NULL,
  quantity INT NOT NULL CHECK (quantity > 0),
  PRIMARY KEY (order_id,variant_id),
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (variant_id) REFERENCES inventory_variants(id)
) ENGINE=InnoDB;
CREATE OR REPLACE VIEW v_inventory_available AS
SELECT s.*, COALESCE(r.reserved,0) AS reserved, s.on_hand-COALESCE(r.reserved,0) AS available
FROM v_inventory_stock s LEFT JOIN (
  SELECT i.variant_id,SUM(i.quantity) AS reserved
  FROM order_items i JOIN orders o ON o.id=i.order_id
  WHERE o.status='booking' GROUP BY i.variant_id
) r ON r.variant_id=s.id;



CREATE OR REPLACE VIEW v_inventory_available AS
SELECT s.*, COALESCE(r.reserved,0) AS reserved, s.on_hand-COALESCE(r.reserved,0) AS available
FROM v_inventory_stock s LEFT JOIN (
  SELECT i.variant_id,SUM(i.quantity) AS reserved
  FROM order_items i JOIN orders o ON o.id=i.order_id
  LEFT JOIN inventory_movements m ON m.variant_id=i.variant_id AND m.kind='sale'
    AND m.channel=o.channel AND m.reference_no=CONCAT('PH-ORDER-',o.id)
  WHERE o.status='booking' AND m.id IS NULL GROUP BY i.variant_id
) r ON r.variant_id=s.id;


CREATE TABLE IF NOT EXISTS staff_links (
  token_hash BINARY(32) PRIMARY KEY,
  purpose ENUM('invite','reset') NOT NULL,
  email VARCHAR(150) NOT NULL,
  user_id INT NULL,
  staff_name VARCHAR(100) NULL,
  staff_role ENUM('partner','finance') NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  INDEX (email,purpose,created_at),
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;


CREATE TABLE IF NOT EXISTS parcel_tracking (
  order_id INT PRIMARY KEY,
  delivery_status VARCHAR(80) NOT NULL,
  checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS website_import_failures (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  reason ENUM('invalid_payload','unmatched_sku','rejected_order','storage_error') NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;


CREATE TABLE IF NOT EXISTS order_returns (
  id INT AUTO_INCREMENT PRIMARY KEY,
  request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
  order_id INT NOT NULL,
  variant_id INT NOT NULL,
  quantity INT NOT NULL CHECK (quantity > 0),
  disposition ENUM('sellable','damaged') NOT NULL,
  replacement_variant_id INT NULL,
  created_by INT NOT NULL,
  received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id,variant_id) REFERENCES order_items(order_id,variant_id),
  FOREIGN KEY (replacement_variant_id) REFERENCES inventory_variants(id),
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS cod_settlements (
  income_id INT UNIQUE, fee_id INT UNIQUE, FOREIGN KEY(income_id) REFERENCES transactions(id), FOREIGN KEY(fee_id) REFERENCES transactions(id),
  order_id INT PRIMARY KEY,
  reference_no VARCHAR(80) NOT NULL,
  collected DECIMAL(12,2) NOT NULL CHECK (collected >= 0),
  fees DECIMAL(12,2) NOT NULL CHECK (fees >= 0),
  settled DECIMAL(12,2) NOT NULL CHECK (settled >= 0),
  settled_on DATE NOT NULL,
  recorded_by INT NOT NULL,
  INDEX (reference_no),
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW v_cod_reconciliation AS
SELECT c.*, o.cod_amount AS expected,
       c.collected-o.cod_amount AS collection_difference,
       c.settled-(c.collected-c.fees) AS settlement_difference
FROM cod_settlements c JOIN orders o ON o.id=c.order_id;


CREATE TABLE IF NOT EXISTS storefront_deliveries (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  topic ENUM('order.changed','inventory.changed') NOT NULL,
  payload JSON NOT NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  attempt_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  attempted_at DATETIME NULL,
  delivered_at DATETIME NULL,
  last_error VARCHAR(80) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (delivered_at,id)
) ENGINE=InnoDB;


CREATE TABLE IF NOT EXISTS telegram_staff (
  telegram_id BIGINT PRIMARY KEY,
  user_id INT NOT NULL,
  enabled BOOLEAN NOT NULL DEFAULT TRUE,
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS telegram_aliases (
  alias VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  account_id INT NOT NULL,
  FOREIGN KEY (account_id) REFERENCES financial_accounts(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS telegram_updates (
  update_id BIGINT PRIMARY KEY,
  telegram_id BIGINT NOT NULL,
  transaction_id INT NULL UNIQUE,
  outcome ENUM('posted','clarify','rejected') NOT NULL,
  reply VARCHAR(255) NOT NULL,
  reviewed_at DATETIME NULL,
  received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (reviewed_at,outcome,update_id),
  FOREIGN KEY (telegram_id) REFERENCES telegram_staff(telegram_id),
  FOREIGN KEY (transaction_id) REFERENCES transactions(id)
) ENGINE=InnoDB;


ALTER TABLE cod_settlements ADD COLUMN revision INT UNSIGNED NOT NULL DEFAULT 1;

CREATE OR REPLACE VIEW v_cod_reconciliation AS
SELECT c.*, o.cod_amount AS expected,
       c.collected-o.cod_amount AS collection_difference,
       c.settled-(c.collected-c.fees) AS settlement_difference
FROM cod_settlements c JOIN orders o ON o.id=c.order_id;


ALTER TABLE website_import_failures
  ADD COLUMN reviewed_at DATETIME NULL,
  ADD INDEX (reviewed_at,id);


CREATE TABLE customers (
 id INT AUTO_INCREMENT PRIMARY KEY,
 mobile VARCHAR(11) UNIQUE,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
ALTER TABLE orders ADD customer_id INT NOT NULL, ADD FOREIGN KEY(customer_id) REFERENCES customers(id);
CREATE TABLE parcel_targets (
 month_start DATE PRIMARY KEY,
 goal INT NOT NULL CHECK(goal BETWEEN 1 AND 1000000),
 updated_by INT NOT NULL,
 FOREIGN KEY(updated_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE VIEW v_customer_history AS
SELECT c.id,c.mobile,MAX(o.id) latest_id,COUNT(*) placed,
 SUM(o.status='booked') booked,SUM(o.status='cancelled') cancelled,
 SUM(CASE WHEN o.status='booked' THEN o.cod_amount ELSE 0 END) booked_value,
 SUM(COALESCE(s.collected,0)) collected,
 SUM(t.delivery_status='delivered') delivered,
 SUM(EXISTS(SELECT 1 FROM order_returns r WHERE r.order_id=o.id)) returned
FROM customers c JOIN orders o ON o.customer_id=c.id
LEFT JOIN cod_settlements s ON s.order_id=o.id LEFT JOIN parcel_tracking t ON t.order_id=o.id
GROUP BY c.id,c.mobile;


