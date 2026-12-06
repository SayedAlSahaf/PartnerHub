-- 1. Account balances at a cutoff. The movements view uses UNION ALL.
SET @cutoff = CURRENT_DATE;
SELECT a.id, a.name, a.opening_balance + COALESCE(SUM(m.movement),0) AS balance
FROM financial_accounts a
LEFT JOIN v_account_movements m ON m.account_id=a.id AND m.txn_date<=@cutoff
GROUP BY a.id,a.name,a.opening_balance ORDER BY a.name;

-- 2. Exposure among suppliers with overdue invoices and a positive balance.
SELECT s.id, s.name, COUNT(i.id) AS overdue_invoices, SUM(i.outstanding) AS total_due
FROM suppliers s JOIN v_invoice_dues i ON i.supplier_id=s.id
WHERE i.due_date < CURRENT_DATE AND i.outstanding>0
GROUP BY s.id,s.name HAVING SUM(i.outstanding)>0 ORDER BY total_due DESC;

-- 3. Unpaid entitlements. The view joins each allocation to aggregated payouts.
SELECT p.name, e.month_start, e.entitlement, e.paid, e.unpaid
FROM partners p JOIN v_profit_entitlements e ON e.partner_id=p.id
WHERE e.unpaid>0 AND EXISTS (SELECT 1 FROM monthly_closings c WHERE c.month_start=e.month_start)
ORDER BY e.month_start DESC,e.unpaid DESC,p.name;

SELECT DISTINCT UPPER(TRIM(category)) AS expense_category FROM transactions
WHERE type='expense' AND category LIKE '%delivery%' ORDER BY expense_category;
SELECT type, COUNT(*) AS records,SUM(amount) AS total,AVG(amount) AS average,
       MIN(amount) AS smallest,MAX(amount) AS largest
FROM transactions WHERE status='active' GROUP BY type;
SELECT calculate_gross_profit(50000.00,2000.00,16000.00) AS gross_profit;

-- CRUD exercise isolated from operational records. Run with the setup user.
START TRANSACTION;
INSERT INTO suppliers (name,phone) VALUES ('Lab example supplier','01000000000');
SET @example_supplier = LAST_INSERT_ID();
UPDATE suppliers SET phone='01900000000' WHERE id=@example_supplier;
SELECT id,name,phone FROM suppliers WHERE id=@example_supplier;
DELETE FROM suppliers WHERE id=@example_supplier;
ROLLBACK;

