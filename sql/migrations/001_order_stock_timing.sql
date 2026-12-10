CREATE OR REPLACE VIEW v_inventory_available AS
SELECT s.*, COALESCE(r.reserved,0) AS reserved, s.on_hand-COALESCE(r.reserved,0) AS available
FROM v_inventory_stock s LEFT JOIN (
  SELECT i.variant_id,SUM(i.quantity) AS reserved
  FROM order_items i JOIN orders o ON o.id=i.order_id
  LEFT JOIN inventory_movements m ON m.variant_id=i.variant_id AND m.kind='sale'
    AND m.channel=o.channel AND m.reference_no=CONCAT('PH-ORDER-',o.id)
  WHERE o.status='booking' AND m.id IS NULL GROUP BY i.variant_id
) r ON r.variant_id=s.id;
