-- Set a unique password before running as the setup user.
CREATE USER 'taskmate_app'@'localhost' IDENTIFIED BY 'REPLACE_WITH_A_UNIQUE_PASSWORD';
GRANT SELECT, INSERT ON taskmate.* TO 'taskmate_app'@'localhost';
GRANT UPDATE (share_percent) ON taskmate.partners TO 'taskmate_app'@'localhost';
GRANT UPDATE (id) ON taskmate.posting_lock TO 'taskmate_app'@'localhost';
GRANT EXECUTE ON PROCEDURE taskmate.record_supplier_payment TO 'taskmate_app'@'localhost';
GRANT EXECUTE ON FUNCTION taskmate.calculate_gross_profit TO 'taskmate_app'@'localhost';
GRANT UPDATE (status,booking_started_at,parcel_id,booked_at) ON taskmate.orders TO 'taskmate_app'@'localhost';
GRANT UPDATE (password_hash) ON taskmate.users TO 'taskmate_app'@'localhost';
GRANT UPDATE (used_at) ON taskmate.staff_links TO 'taskmate_app'@'localhost';
GRANT UPDATE (delivery_status,checked_at) ON taskmate.parcel_tracking TO 'taskmate_app'@'localhost';
GRANT UPDATE (attempts,attempt_token,attempted_at,delivered_at,last_error) ON taskmate.storefront_deliveries TO 'taskmate_app'@'localhost';
GRANT UPDATE (user_id,enabled) ON taskmate.telegram_staff TO 'taskmate_app'@'localhost';
GRANT UPDATE (account_id) ON taskmate.telegram_aliases TO 'taskmate_app'@'localhost';
GRANT UPDATE (reviewed_at) ON taskmate.telegram_updates TO 'taskmate_app'@'localhost';
GRANT UPDATE (reference_no,collected,fees,settled,settled_on,recorded_by,income_id,fee_id,revision) ON taskmate.cod_settlements TO 'taskmate_app'@'localhost';
GRANT UPDATE (reviewed_at) ON taskmate.website_import_failures TO 'taskmate_app'@'localhost';
SHOW GRANTS FOR 'taskmate_app'@'localhost';
GRANT UPDATE ON taskmate.parcel_targets TO 'taskmate_app'@'localhost';
