-- Set a unique password before running as the setup user.
CREATE USER 'partnerhub_app'@'localhost' IDENTIFIED BY 'REPLACE_WITH_A_UNIQUE_PASSWORD';
GRANT SELECT, INSERT ON partnerhub.* TO 'partnerhub_app'@'localhost';
GRANT UPDATE (share_percent) ON partnerhub.partners TO 'partnerhub_app'@'localhost';
GRANT UPDATE (id) ON partnerhub.posting_lock TO 'partnerhub_app'@'localhost';
GRANT EXECUTE ON PROCEDURE partnerhub.record_supplier_payment TO 'partnerhub_app'@'localhost';
GRANT EXECUTE ON FUNCTION partnerhub.calculate_gross_profit TO 'partnerhub_app'@'localhost';
GRANT UPDATE (status,booking_started_at,parcel_id,booked_at) ON partnerhub.orders TO 'partnerhub_app'@'localhost';
GRANT UPDATE (password_hash) ON partnerhub.users TO 'partnerhub_app'@'localhost';
GRANT UPDATE (used_at) ON partnerhub.staff_links TO 'partnerhub_app'@'localhost';
GRANT UPDATE (delivery_status,checked_at) ON partnerhub.parcel_tracking TO 'partnerhub_app'@'localhost';
GRANT UPDATE (attempts,attempt_token,attempted_at,delivered_at,last_error) ON partnerhub.storefront_deliveries TO 'partnerhub_app'@'localhost';
GRANT UPDATE (user_id,enabled) ON partnerhub.telegram_staff TO 'partnerhub_app'@'localhost';
GRANT UPDATE (account_id) ON partnerhub.telegram_aliases TO 'partnerhub_app'@'localhost';
GRANT UPDATE (reviewed_at) ON partnerhub.telegram_updates TO 'partnerhub_app'@'localhost';
GRANT UPDATE (reference_no,collected,fees,settled,settled_on,recorded_by,revision) ON partnerhub.cod_settlements TO 'partnerhub_app'@'localhost';
GRANT UPDATE (reviewed_at) ON partnerhub.website_import_failures TO 'partnerhub_app'@'localhost';
SHOW GRANTS FOR 'partnerhub_app'@'localhost';
