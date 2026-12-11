-- Allow the application database role to manage category-scoped product types.
-- The application performs authorization in dukaan/api/products.php.

BEGIN;

ALTER TABLE product_types ENABLE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS product_types_application_all ON product_types;
CREATE POLICY product_types_application_all
    ON product_types
    FOR ALL
    TO PUBLIC
    USING (TRUE)
    WITH CHECK (TRUE);

COMMIT;
