-- Set a unique password before running as the setup user.
CREATE USER 'partnerhub_app'@'localhost' IDENTIFIED BY 'REPLACE_WITH_A_UNIQUE_PASSWORD';
GRANT SELECT, INSERT ON partnerhub.* TO 'partnerhub_app'@'localhost';
GRANT UPDATE (share_percent) ON partnerhub.partners TO 'partnerhub_app'@'localhost';
GRANT UPDATE (id) ON partnerhub.posting_lock TO 'partnerhub_app'@'localhost';
GRANT EXECUTE ON PROCEDURE partnerhub.record_supplier_payment TO 'partnerhub_app'@'localhost';
GRANT EXECUTE ON FUNCTION partnerhub.calculate_gross_profit TO 'partnerhub_app'@'localhost';
SHOW GRANTS FOR 'partnerhub_app'@'localhost';

GRANT UPDATE (status,booking_started_at,parcel_id,booked_at) ON partnerhub.orders TO 'partnerhub_app'@'localhost';

-- Apply only after sql/telegram.sql when the bot uses this application account.
GRANT UPDATE (status, transaction_id, approved_by, reply_message_id) ON partnerhub.telegram_drafts TO 'partnerhub_app'@'localhost';
