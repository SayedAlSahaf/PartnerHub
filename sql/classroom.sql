USE partnerhub_lab;
SELECT DATABASE(), VERSION();
SHOW FULL TABLES;
SELECT table_type,COUNT(*) AS objects FROM information_schema.tables
WHERE table_schema=DATABASE() GROUP BY table_type;
SELECT table_name,column_name,referenced_table_name,referenced_column_name
FROM information_schema.key_column_usage
WHERE table_schema=DATABASE() AND referenced_table_name IS NOT NULL
ORDER BY table_name,constraint_name,ordinal_position;
SHOW CREATE TABLE transactions;
SELECT id,name,role FROM users;
SELECT u.name,u.role,p.share_percent FROM users u
LEFT JOIN partners p ON u.id=p.user_id;
SELECT user_id,action,created_at FROM audit_logs WHERE action='login' ORDER BY id DESC LIMIT 5;
SELECT * FROM v_account_balances;
SELECT * FROM v_invoice_dues;
SHOW CREATE PROCEDURE record_supplier_payment;
SHOW CREATE FUNCTION calculate_gross_profit;
