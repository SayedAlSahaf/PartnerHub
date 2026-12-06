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

