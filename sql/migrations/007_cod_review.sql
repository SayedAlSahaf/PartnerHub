ALTER TABLE cod_settlements ADD COLUMN revision INT UNSIGNED NOT NULL DEFAULT 1;

CREATE OR REPLACE VIEW v_cod_reconciliation AS
SELECT c.*, o.cod_amount AS expected,
       c.collected-o.cod_amount AS collection_difference,
       c.settled-(c.collected-c.fees) AS settlement_difference
FROM cod_settlements c JOIN orders o ON o.id=c.order_id;
