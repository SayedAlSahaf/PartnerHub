START TRANSACTION;
INSERT INTO inventory_variants(sku,product_name,colour,size,reorder_level) VALUES ('SAGA-C-XL','Sagaland','Coffee','XL',2),('SAGA-B-M','Sagaland','Black','M',3);
INSERT INTO inventory_movements(variant_id,kind,channel,reference_no,quantity_delta,created_by) VALUES (1,'opening','internal','DEMO-A',10,1),(2,'opening','internal','DEMO-B',3,1);
INSERT INTO customers(mobile) VALUES ('01700000000');
INSERT INTO orders(customer_id,channel,reference_no,customer_name,phone,address,cod_amount,status) VALUES (1,'website','WEB-101','Sample Buyer','01700000000','Demo Road, Dhaka',1200,'pending_confirmation');
INSERT INTO order_items VALUES(1,1,1);
INSERT INTO parcel_targets VALUES(DATE_FORMAT(CURRENT_DATE(),'%Y-%m-01'),150,1);
COMMIT;
