CREATE TABLE customers (
 id INT AUTO_INCREMENT PRIMARY KEY,
 mobile VARCHAR(11) UNIQUE,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
ALTER TABLE orders ADD customer_id INT NOT NULL, ADD FOREIGN KEY(customer_id) REFERENCES customers(id);
CREATE TABLE parcel_targets (
 month_start DATE PRIMARY KEY,
 goal INT NOT NULL CHECK(goal BETWEEN 1 AND 1000000),
 updated_by INT NOT NULL,
 FOREIGN KEY(updated_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE VIEW v_customer_history AS
SELECT c.id,c.mobile,MAX(o.id) latest_id,COUNT(*) placed,
 SUM(o.status='booked') booked,SUM(o.status='cancelled') cancelled,
 SUM(CASE WHEN o.status='booked' THEN o.cod_amount ELSE 0 END) booked_value,
 SUM(COALESCE(s.collected,0)) collected,
 SUM(t.delivery_status='delivered') delivered,
 SUM(EXISTS(SELECT 1 FROM order_returns r WHERE r.order_id=o.id)) returned
FROM customers c JOIN orders o ON o.customer_id=c.id
LEFT JOIN cod_settlements s ON s.order_id=o.id LEFT JOIN parcel_tracking t ON t.order_id=o.id
GROUP BY c.id,c.mobile;
