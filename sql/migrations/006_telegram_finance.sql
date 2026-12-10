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
