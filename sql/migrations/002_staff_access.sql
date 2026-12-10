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
