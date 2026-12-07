CREATE TABLE IF NOT EXISTS telegram_drafts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  chat_id BIGINT NOT NULL,
  message_id BIGINT NOT NULL,
  sender_id BIGINT NOT NULL,
  original_text TEXT NOT NULL,
  payload JSON NOT NULL,
  status ENUM('pending','posted','cancelled') NOT NULL DEFAULT 'pending',
  transaction_id INT NULL,
  approved_by INT NULL,
  reply_message_id BIGINT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY telegram_message (chat_id, message_id),
  FOREIGN KEY (transaction_id) REFERENCES transactions(id),
  FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- Run as database administrator for the existing application account.
GRANT UPDATE (status, transaction_id, approved_by, reply_message_id) ON partnerhub.telegram_drafts TO 'partnerhub_app'@'localhost';
