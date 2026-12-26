-- TASKMATE | read-only checks for the fresh classroom installation
USE taskmate;
-- Member 1. Explain how the account view calculates cash.
SELECT name,opening_balance,balance FROM v_account_balances ORDER BY name;
SELECT id,type,amount,category,note FROM transactions WHERE note LIKE 'PH-ORDER-%';
-- Member 2. Show the relationship between order, SKU and courier.
SELECT o.reference_no,o.status,o.parcel_id,v.sku,i.quantity,pt.delivery_status
FROM orders o JOIN order_items i ON o.id=i.order_id
JOIN inventory_variants v ON v.id=i.variant_id
LEFT JOIN parcel_tracking pt ON pt.order_id=o.id ORDER BY o.id DESC;
-- Member 3. Compare available units before and after website confirmation.
SELECT sku,on_hand,reserved,available,reorder_level FROM v_inventory_available;
-- Member 4. Identify customers who placed at least two orders, excluding cancellations.
SELECT c.id,c.mobile,COUNT(*) AS placed,SUM(o.cod_amount) AS requested_cod
FROM customers c JOIN orders o ON o.customer_id=c.id
WHERE o.status<>'cancelled' GROUP BY c.id,c.mobile HAVING COUNT(*)>=2;
SELECT * FROM v_customer_history;
-- Member 5. Compare stored shares and hypothetical allocations of 320 BDT.
SELECT name,share_percent,ROUND(320*share_percent/100,2) AS example_share
FROM partners WHERE status='active';
SELECT * FROM v_profit_entitlements;
-- Inspect the physical model.
SELECT table_type,COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() GROUP BY table_type;
SELECT table_name,column_name,referenced_table_name,referenced_column_name
FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND referenced_table_name IS NOT NULL ORDER BY table_name;
