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
