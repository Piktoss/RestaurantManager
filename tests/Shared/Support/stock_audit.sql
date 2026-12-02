-- Independent acceptance audit after the fixture-backed closed-bill scenario.
-- Run against the explicitly selected disposable PostgreSQL test database.
WITH RECURSIVE events AS (
    SELECT m.*, row_number() OVER (PARTITION BY m.ingredient_id ORDER BY m.created_at, m.id) AS sequence,
        CASE WHEN m.type = 'PURCHASE' THEN pi.quantity * pi.unit_price
             WHEN m.type = 'PRODUCTION_OUTPUT' THEN b.total_cost
             WHEN m.type = 'INVENTORY_ADJUSTMENT' AND m.quantity > 0 THEN m.quantity * m.unit_cost_snapshot
             ELSE 0 END AS incoming_value
    FROM stock_movement m
    LEFT JOIN purchase_item pi ON pi.id = m.purchase_item_id
    LEFT JOIN production_batch b ON b.id = m.production_batch_id
), ledger AS (
    SELECT i.id AS ingredient_id, 0::bigint AS sequence, 0::numeric AS balance, 0::numeric AS cost
    FROM ingredient i
    UNION ALL
    SELECT l.ingredient_id, e.sequence, l.balance + e.quantity,
        CASE WHEN e.quantity > 0 THEN round((l.balance * l.cost + e.incoming_value) / (l.balance + e.quantity), 8)
             ELSE l.cost END
    FROM ledger l JOIN events e ON e.ingredient_id = l.ingredient_id AND e.sequence = l.sequence + 1
)
SELECT json_build_object(
    'ledger_balance_mismatches', (SELECT count(*) FROM (
        SELECT i.id FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id
        GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0)
    ) bad),
    'negative_or_oversold_stock', (SELECT count(*) FROM ingredient WHERE stock_quantity < 0 OR reserved_quantity < 0 OR reserved_quantity > stock_quantity),
    'reservation_ownership_mismatches', (SELECT count(*) FROM ingredient i WHERE i.reserved_quantity <> coalesce((
        SELECT sum(r.quantity) FROM order_ingredient r JOIN order_item item ON item.id = r.order_item_id
        WHERE r.ingredient_id = i.id AND item.status IN ('PENDING','PREPARING','READY')
    ), 0)),
    'availability_mismatches', (SELECT count(*) FROM dish d WHERE d.is_available IS DISTINCT FROM (
        EXISTS(SELECT 1 FROM dish_ingredient di WHERE di.dish_id = d.id)
        AND NOT EXISTS(SELECT 1 FROM dish_ingredient di JOIN ingredient i ON i.id = di.ingredient_id
            WHERE di.dish_id = d.id AND i.stock_quantity - i.reserved_quantity < di.quantity)
    )),
    'current_dish_cost_mismatches', (SELECT count(*) FROM dish d WHERE d.cost <> coalesce((
        SELECT round(sum(di.quantity * i.unit_cost), 8) FROM dish_ingredient di
        JOIN ingredient i ON i.id = di.ingredient_id WHERE di.dish_id = d.id
    ), 0)),
    'weighted_cost_or_snapshot_mismatches', (SELECT count(*) FROM ledger l JOIN ingredient i ON i.id = l.ingredient_id
        LEFT JOIN events e ON e.ingredient_id = l.ingredient_id AND e.sequence = l.sequence
        WHERE l.balance < 0 OR (e.quantity < 0 AND e.unit_cost_snapshot <> l.cost)
           OR (NOT EXISTS(SELECT 1 FROM events n WHERE n.ingredient_id = l.ingredient_id AND n.sequence > l.sequence)
               AND (l.balance <> i.stock_quantity OR l.cost <> i.unit_cost))),
    'replayed_order_requirements', (SELECT count(*) FROM (
        SELECT order_ingredient_id FROM stock_movement WHERE order_ingredient_id IS NOT NULL
        GROUP BY order_ingredient_id HAVING count(*) > 1
    ) bad),
    'leftover_reservations', (SELECT count(*) FROM ingredient WHERE reserved_quantity <> 0)
);
