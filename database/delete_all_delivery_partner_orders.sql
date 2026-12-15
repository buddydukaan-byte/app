-- Delete every delivery-partner order and its customer order record.
-- Customer order items and shop allocations are removed by cascade.
-- Customer accounts, delivery partner accounts, and unrelated customer orders
-- remain intact.

BEGIN;

DELETE FROM customer_orders
WHERE order_reference IN (
    SELECT order_reference
    FROM delivery_tracking_sessions
);

TRUNCATE TABLE delivery_tracking_sessions
RESTART IDENTITY
CASCADE;

COMMIT;

SELECT
    (SELECT COUNT(*) FROM delivery_tracking_sessions) AS remaining_tracking_orders,
    (SELECT COUNT(*) FROM customer_orders) AS remaining_customer_orders;
