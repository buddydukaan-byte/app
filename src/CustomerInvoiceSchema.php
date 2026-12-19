<?php

final class CustomerInvoiceSchema
{
    public static function ensureSellerProductSchema(PDO $pdo): void
    {
        $pdo->exec(
            "ALTER TABLE shops
             ADD COLUMN IF NOT EXISTS gst_registration_type VARCHAR(20) NOT NULL DEFAULT 'unconfirmed'
             CHECK (gst_registration_type IN ('regular', 'composition', 'unregistered', 'unconfirmed'))"
        );
        $pdo->exec(
            "ALTER TABLE products
             ADD COLUMN IF NOT EXISTS hsn_code VARCHAR(8)
                 CHECK (hsn_code IS NULL OR hsn_code ~ '^[0-9]{4}([0-9]{2}){0,2}$'),
             ADD COLUMN IF NOT EXISTS hsn_description VARCHAR(255),
             ADD COLUMN IF NOT EXISTS gst_rate NUMERIC(5, 2)
                 CHECK (gst_rate IS NULL OR gst_rate BETWEEN 0 AND 100)"
        );
    }

    public static function ensureOrderSchema(PDO $pdo): void
    {
        $pdo->exec(
            "ALTER TABLE customer_orders
             ADD COLUMN IF NOT EXISTS delivery_state VARCHAR(100),
             ADD COLUMN IF NOT EXISTS delivery_recipient_name VARCHAR(255),
             ADD COLUMN IF NOT EXISTS delivery_phone VARCHAR(20)"
        );
        $pdo->exec(
            "ALTER TABLE customer_order_items
             ADD COLUMN IF NOT EXISTS hsn_code VARCHAR(8)
                 CHECK (hsn_code IS NULL OR hsn_code ~ '^[0-9]{4}([0-9]{2}){0,2}$'),
             ADD COLUMN IF NOT EXISTS hsn_description VARCHAR(255),
             ADD COLUMN IF NOT EXISTS gst_rate NUMERIC(5, 2)
                 CHECK (gst_rate IS NULL OR gst_rate BETWEEN 0 AND 100)"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS customer_store_invoice_sequences (
                seller_key VARCHAR(40) NOT NULL,
                financial_year VARCHAR(7) NOT NULL,
                next_number BIGINT NOT NULL DEFAULT 1 CHECK (next_number > 0),
                PRIMARY KEY (seller_key, financial_year)
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS customer_store_invoices (
                id BIGSERIAL PRIMARY KEY,
                order_id BIGINT NOT NULL REFERENCES customer_orders(id) ON DELETE CASCADE,
                shop_id BIGINT NOT NULL REFERENCES shops(id) ON DELETE RESTRICT,
                seller_key VARCHAR(40) NOT NULL,
                invoice_number VARCHAR(32) NOT NULL,
                financial_year VARCHAR(7) NOT NULL,
                invoice_date TIMESTAMPTZ NOT NULL,
                document_type VARCHAR(20) NOT NULL
                    CHECK (document_type IN ('tax_invoice', 'bill_of_supply', 'receipt')),
                seller_name VARCHAR(255) NOT NULL,
                seller_address TEXT NOT NULL DEFAULT '',
                seller_city VARCHAR(100) NOT NULL DEFAULT '',
                seller_state VARCHAR(100) NOT NULL DEFAULT '',
                seller_pincode VARCHAR(10) NOT NULL DEFAULT '',
                seller_gst_number VARCHAR(15),
                buyer_name VARCHAR(255) NOT NULL DEFAULT '',
                buyer_phone VARCHAR(20) NOT NULL DEFAULT '',
                buyer_address TEXT NOT NULL DEFAULT '',
                buyer_state VARCHAR(100) NOT NULL DEFAULT '',
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                UNIQUE (order_id, shop_id),
                UNIQUE (seller_key, invoice_number)
            )"
        );
    }

    public static function ensureSchema(PDO $pdo): void
    {
        self::ensureSellerProductSchema($pdo);
        self::ensureOrderSchema($pdo);
    }
}
