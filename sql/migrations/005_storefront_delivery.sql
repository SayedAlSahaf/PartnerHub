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
