-- Replace JSON product-selection rules and checkout pricing weights with
-- supported criteria rows and numeric setting rows.

BEGIN;

CREATE TABLE IF NOT EXISTS store_selection_criteria (
    criterion_key VARCHAR(64) PRIMARY KEY,
    weight NUMERIC(5, 2) NOT NULL CHECK (weight >= 0 AND weight <= 100),
    sort_order SMALLINT NOT NULL,
    updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS store_selection_settings (
    setting_key VARCHAR(80) PRIMARY KEY,
    setting_value NUMERIC(12, 2) NOT NULL CHECK (setting_value >= 0),
    updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW()
);

INSERT INTO store_selection_criteria (criterion_key, weight, sort_order)
VALUES
    ('product_price', 50, 10),
    ('store_delivery_fee', 20, 20),
    ('route_cost', 30, 30)
ON CONFLICT (criterion_key) DO NOTHING;

INSERT INTO store_selection_settings (setting_key, setting_value)
VALUES
    ('minimum_unique_products_for_shared_delivery', 2),
    ('minimum_subtotal_for_shared_delivery', 500),
    ('standard_delivery_fee', 40),
    ('estimated_travel_cost_per_km', 2.5),
    ('additional_store_cost', 20),
    ('platform_fee', 0)
ON CONFLICT (setting_key) DO NOTHING;

DO $$
BEGIN
    IF to_regclass(current_schema() || '.checkout_pricing_settings') IS NOT NULL THEN
        EXECUTE $sql$
            UPDATE store_selection_criteria AS c
            SET weight = CASE c.criterion_key
                WHEN 'product_price' THEN p.price_weight
                WHEN 'route_cost' THEN p.distance_weight
                WHEN 'store_delivery_fee' THEN p.delivery_fee_weight
            END,
            updated_at = NOW()
            FROM checkout_pricing_settings AS p
            WHERE p.id = 1
              AND c.criterion_key IN ('product_price', 'route_cost', 'store_delivery_fee')
        $sql$;

        EXECUTE $sql$
            UPDATE store_selection_settings AS s
            SET setting_value = p.platform_fee, updated_at = NOW()
            FROM checkout_pricing_settings AS p
            WHERE p.id = 1 AND s.setting_key = 'platform_fee'
        $sql$;
    END IF;

    IF to_regclass(current_schema() || '.product_selection_rules') IS NOT NULL THEN
        IF EXISTS (
            SELECT 1 FROM information_schema.columns
            WHERE table_schema = current_schema()
              AND table_name = 'product_selection_rules'
              AND column_name = 'rules'
        ) THEN
            EXECUTE $sql$
                UPDATE store_selection_settings AS s
                SET setting_value = (r.rules #>> '{delivery,shared_delivery_eligibility,minimum_unique_products}')::numeric,
                    updated_at = NOW()
                FROM product_selection_rules AS r
                WHERE r.id = 1
                  AND r.rules #>> '{delivery,shared_delivery_eligibility,minimum_unique_products}' IS NOT NULL
                  AND s.setting_key = 'minimum_unique_products_for_shared_delivery'
            $sql$;
            EXECUTE $sql$
                UPDATE store_selection_settings AS s
                SET setting_value = (r.rules #>> '{delivery,shared_delivery_eligibility,minimum_order_subtotal}')::numeric,
                    updated_at = NOW()
                FROM product_selection_rules AS r
                WHERE r.id = 1
                  AND r.rules #>> '{delivery,shared_delivery_eligibility,minimum_order_subtotal}' IS NOT NULL
                  AND s.setting_key = 'minimum_subtotal_for_shared_delivery'
            $sql$;
            EXECUTE $sql$
                UPDATE store_selection_settings AS s
                SET setting_value = (r.rules #>> '{delivery,standard_delivery_fee}')::numeric,
                    updated_at = NOW()
                FROM product_selection_rules AS r
                WHERE r.id = 1
                  AND r.rules #>> '{delivery,standard_delivery_fee}' IS NOT NULL
                  AND s.setting_key = 'standard_delivery_fee'
            $sql$;
            EXECUTE $sql$
                UPDATE store_selection_settings AS s
                SET setting_value = (r.rules #>> '{product_selection,estimated_travel_cost_per_km}')::numeric,
                    updated_at = NOW()
                FROM product_selection_rules AS r
                WHERE r.id = 1
                  AND r.rules #>> '{product_selection,estimated_travel_cost_per_km}' IS NOT NULL
                  AND s.setting_key = 'estimated_travel_cost_per_km'
            $sql$;
        END IF;

        IF NOT EXISTS (
            SELECT 1 FROM information_schema.columns
            WHERE table_schema = current_schema()
              AND table_name = 'product_selection_rules'
              AND column_name = 'rules'
        ) THEN
            IF EXISTS (
                SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema()
                  AND table_name = 'product_selection_rules'
                  AND column_name = 'minimum_unique_products_for_shared_delivery'
            ) THEN
                EXECUTE $sql$
                    UPDATE store_selection_settings AS s
                    SET setting_value = r.minimum_unique_products_for_shared_delivery,
                        updated_at = NOW()
                    FROM product_selection_rules AS r
                    WHERE r.id = 1 AND s.setting_key = 'minimum_unique_products_for_shared_delivery'
                $sql$;
            ELSIF EXISTS (
                SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema()
                  AND table_name = 'product_selection_rules'
                  AND column_name = 'minimum_items_for_shared_delivery'
            ) THEN
                EXECUTE $sql$
                    UPDATE store_selection_settings AS s
                    SET setting_value = r.minimum_items_for_shared_delivery,
                        updated_at = NOW()
                    FROM product_selection_rules AS r
                    WHERE r.id = 1 AND s.setting_key = 'minimum_unique_products_for_shared_delivery'
                $sql$;
            END IF;

            IF EXISTS (
                SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema()
                  AND table_name = 'product_selection_rules'
                  AND column_name = 'minimum_subtotal_for_shared_delivery'
            ) THEN
                EXECUTE $sql$
                    UPDATE store_selection_settings AS s
                    SET setting_value = r.minimum_subtotal_for_shared_delivery,
                        updated_at = NOW()
                    FROM product_selection_rules AS r
                    WHERE r.id = 1 AND s.setting_key = 'minimum_subtotal_for_shared_delivery'
                $sql$;
            END IF;

            IF EXISTS (
                SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema()
                  AND table_name = 'product_selection_rules'
                  AND column_name = 'standard_delivery_fee'
            ) THEN
                EXECUTE $sql$
                    UPDATE store_selection_settings AS s
                    SET setting_value = r.standard_delivery_fee, updated_at = NOW()
                    FROM product_selection_rules AS r
                    WHERE r.id = 1 AND s.setting_key = 'standard_delivery_fee'
                $sql$;
            END IF;

            IF EXISTS (
                SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema()
                  AND table_name = 'product_selection_rules'
                  AND column_name = 'estimated_travel_cost_per_km'
            ) THEN
                EXECUTE $sql$
                    UPDATE store_selection_settings AS s
                    SET setting_value = r.estimated_travel_cost_per_km, updated_at = NOW()
                    FROM product_selection_rules AS r
                    WHERE r.id = 1 AND s.setting_key = 'estimated_travel_cost_per_km'
                $sql$;
            END IF;
        END IF;
    END IF;
END;
$$;

ALTER TABLE cart_items
    ADD COLUMN IF NOT EXISTS selected_offer_product_id BIGINT;

DROP TABLE IF EXISTS product_selection_rules;
DROP TABLE IF EXISTS checkout_pricing_settings;

COMMIT;
