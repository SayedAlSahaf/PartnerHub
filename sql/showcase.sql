-- 1. Cash at cutoff, including accounts without activity
SELECT a.name, a.opening_balance + COALESCE(SUM(m.movement),0) AS balance
FROM financial_accounts a
LEFT JOIN v_account_movements m
 ON m.account_id=a.id AND m.txn_date<=CURRENT_DATE
GROUP BY a.id,a.name,a.opening_balance ORDER BY a.name;

-- 2. Overdue supplier exposure
SELECT s.name, COUNT(*) AS invoices, SUM(i.outstanding) AS due_bdt
FROM suppliers s JOIN v_invoice_dues i ON i.supplier_id=s.id
WHERE i.due_date<CURRENT_DATE AND i.outstanding>0
GROUP BY s.id,s.name HAVING SUM(i.outstanding)>0
ORDER BY due_bdt DESC;

-- 3. Trace transfers with matching audit events
SELECT t.id, u.name AS actor, f.name AS source_account,
 d.name AS destination, t.amount
FROM transactions t JOIN users u ON u.id=t.created_by
JOIN financial_accounts f ON f.id=t.account_id
JOIN financial_accounts d ON d.id=t.to_account_id
WHERE t.type='transfer' AND t.status='active'
 AND EXISTS (SELECT 1 FROM audit_logs l WHERE l.table_name='transactions'
 AND l.record_id=t.id AND l.action='create' AND l.user_id=t.created_by)
ORDER BY t.id DESC;

-- 4. Stored function
SELECT calculate_gross_profit(50000,2000,16000) AS gross_profit;

-- 5. Sign-in trail
SELECT l.id,u.name,u.role,l.action,l.created_at
FROM audit_logs l JOIN users u ON u.id=l.user_id
WHERE l.action='login' ORDER BY l.id DESC LIMIT 10;

-- 6. Verify the payment procedure called by the Pay button
SELECT p.id,p.transaction_id,t.type,p.amount,i.outstanding,l.action
FROM supplier_payments p JOIN transactions t ON p.transaction_id=t.id
JOIN v_invoice_dues i ON i.id=p.invoice_id
JOIN audit_logs l ON l.table_name='supplier_payments' AND l.record_id=p.id;
