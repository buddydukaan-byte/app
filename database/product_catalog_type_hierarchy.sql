-- Normalize the product catalog hierarchy:
-- product_types -> product_categories
-- product_catalog -> product_types
-- products -> product_types

BEGIN;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.table_constraints
        WHERE table_schema = current_schema()
          AND table_name = 'product_categories'
          AND constraint_type = 'PRIMARY KEY'
    ) THEN
        ALTER TABLE product_categories ADD CONSTRAINT product_categories_pkey PRIMARY KEY (id);
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.table_constraints
        WHERE table_schema = current_schema()
          AND table_name = 'product_catalog'
          AND constraint_type = 'PRIMARY KEY'
    ) THEN
        ALTER TABLE product_catalog ADD CONSTRAINT product_catalog_pkey PRIMARY KEY (id);
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.table_constraints
        WHERE table_schema = current_schema()
          AND table_name = 'product_types'
          AND constraint_type = 'PRIMARY KEY'
    ) THEN
        ALTER TABLE product_types ADD CONSTRAINT product_types_pkey PRIMARY KEY (id);
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'product_catalog'
          AND column_name = 'category_id'
    ) AND NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'product_catalog'
          AND column_name = 'product_category_id'
    ) THEN
        ALTER TABLE product_catalog RENAME COLUMN category_id TO product_category_id;
    END IF;

    ALTER TABLE product_types
        ADD COLUMN IF NOT EXISTS product_category_id BIGINT;

    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND table_name = 'product_types'
          AND column_name = 'catalog_product_id'
    ) THEN
        UPDATE product_types AS pt
        SET product_category_id = pc.product_category_id
        FROM product_catalog AS pc
        WHERE pt.catalog_product_id = pc.id
          AND pt.product_category_id IS NULL;
        ALTER TABLE product_types DROP COLUMN catalog_product_id;
    END IF;
END $$;

ALTER TABLE product_catalog
    ADD COLUMN IF NOT EXISTS product_type_id BIGINT;

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS product_type_id BIGINT;

ALTER TABLE product_types
    ALTER COLUMN product_category_id SET NOT NULL;

ALTER TABLE product_catalog
    ALTER COLUMN product_category_id SET NOT NULL;

ALTER TABLE product_catalog
    DROP CONSTRAINT IF EXISTS product_catalog_category_id_fkey,
    DROP CONSTRAINT IF EXISTS product_catalog_product_category_id_fkey;

ALTER TABLE product_catalog
    ADD CONSTRAINT product_catalog_product_category_id_fkey
    FOREIGN KEY (product_category_id)
    REFERENCES product_categories(id) ON DELETE RESTRICT;

ALTER TABLE product_types
    DROP CONSTRAINT IF EXISTS product_types_catalog_name_unique,
    DROP CONSTRAINT IF EXISTS product_types_catalog_product_id_fkey,
    DROP CONSTRAINT IF EXISTS product_types_product_category_id_fkey;

ALTER TABLE product_types
    ADD CONSTRAINT product_types_product_category_id_fkey
    FOREIGN KEY (product_category_id)
    REFERENCES product_categories(id) ON DELETE CASCADE;

ALTER TABLE product_catalog
    DROP CONSTRAINT IF EXISTS product_catalog_product_type_id_fkey;

ALTER TABLE product_catalog
    ADD CONSTRAINT product_catalog_product_type_id_fkey
    FOREIGN KEY (product_type_id)
    REFERENCES product_types(id) ON DELETE RESTRICT;

ALTER TABLE products
    DROP CONSTRAINT IF EXISTS products_product_type_id_fkey;

ALTER TABLE products
    ADD CONSTRAINT products_product_type_id_fkey
    FOREIGN KEY (product_type_id)
    REFERENCES product_types(id) ON DELETE SET NULL;

DROP INDEX IF EXISTS idx_product_catalog_category_name_lower;
DROP INDEX IF EXISTS idx_product_types_catalog_product;
DROP INDEX IF EXISTS idx_product_types_catalog_active;
DROP INDEX IF EXISTS idx_product_types_catalog_name_unique;

CREATE UNIQUE INDEX IF NOT EXISTS idx_product_catalog_category_type_name_lower
    ON product_catalog (
        product_category_id,
        COALESCE(product_type_id, 0),
        LOWER(name)
    );

CREATE UNIQUE INDEX IF NOT EXISTS idx_product_types_category_name_lower
    ON product_types (product_category_id, LOWER(name));

CREATE INDEX IF NOT EXISTS idx_product_types_category_active
    ON product_types (product_category_id, is_active);

CREATE INDEX IF NOT EXISTS idx_product_catalog_type
    ON product_catalog (product_type_id);

CREATE INDEX IF NOT EXISTS idx_products_product_type
    ON products (product_type_id);

COMMIT;
