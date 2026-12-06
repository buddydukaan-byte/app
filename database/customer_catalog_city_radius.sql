-- Per-city customer catalog radius settings.
-- Run after database/customer_catalog_radius.sql.

BEGIN;

CREATE TABLE IF NOT EXISTS customer_catalog_city_settings (
    id BIGSERIAL PRIMARY KEY,
    city_name VARCHAR(100) NOT NULL,
    state_name VARCHAR(100) NOT NULL,
    country_name VARCHAR(100) NOT NULL,
    latitude NUMERIC(10, 8) NOT NULL CHECK (latitude BETWEEN -90 AND 90),
    longitude NUMERIC(11, 8) NOT NULL CHECK (longitude BETWEEN -180 AND 180),
    store_radius_km NUMERIC(8, 2) NOT NULL
        CHECK (store_radius_km >= 0.1 AND store_radius_km <= 100),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_customer_catalog_city_settings_location
    ON customer_catalog_city_settings (
        LOWER(BTRIM(city_name)),
        LOWER(BTRIM(state_name)),
        LOWER(BTRIM(country_name))
    );

COMMIT;
