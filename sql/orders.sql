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

