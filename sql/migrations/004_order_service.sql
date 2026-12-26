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
