-- Auditable product stock movements and purchase-cost snapshots.
-- Run after database/order_optimization.sql.

BEGIN;

-- Legacy no-keys schemas use BIGSERIAL IDs without unique constraints.
-- These identifiers are already treated as unique throughout the application.
CREATE UNIQUE INDEX IF NOT EXISTS idx_inventory_products_id_unique ON products (id);
CREATE UNIQUE INDEX IF NOT EXISTS idx_inventory_shops_id_unique ON shops (id);
CREATE UNIQUE INDEX IF NOT EXISTS idx_inventory_users_id_unique ON users (id);

CREATE TABLE IF NOT EXISTS product_inventory_movements (
    id BIGSERIAL PRIMARY KEY,
    product_id BIGINT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    shop_id BIGINT NOT NULL REFERENCES shops(id) ON DELETE CASCADE,
    actor_user_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
    movement_type VARCHAR(20) NOT NULL
        CHECK (movement_type IN ('opening', 'restock', 'sale', 'adjustment', 'cost_update')),
    quantity_change INTEGER NOT NULL,
    stock_after INTEGER NOT NULL CHECK (stock_after >= 0),
    unit_purchase_price NUMERIC(10, 2)
        CHECK (unit_purchase_price IS NULL OR unit_purchase_price >= 0),
    weighted_purchase_price_after NUMERIC(10, 2)
        CHECK (weighted_purchase_price_after IS NULL OR weighted_purchase_price_after >= 0),
    order_reference VARCHAR(100),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_product_inventory_movements_product_created
    ON product_inventory_movements (product_id, created_at DESC, id DESC);

INSERT INTO product_inventory_movements
    (product_id, shop_id, actor_user_id, movement_type, quantity_change, stock_after,
     unit_purchase_price, weighted_purchase_price_after, order_reference)
SELECT p.id, p.shop_id, NULL, 'opening', p.stock_quantity, p.stock_quantity,
       p.purchase_price, p.purchase_price, NULL
FROM products p
WHERE p.stock_quantity > 0
  AND NOT EXISTS (
      SELECT 1
      FROM product_inventory_movements movement
      WHERE movement.product_id = p.id
        AND movement.movement_type = 'opening'
  );

COMMIT;
