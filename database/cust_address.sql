-- Customer delivery addresses. Requires the customers table created by CustomerAuth::initializeTables().
CREATE TABLE IF NOT EXISTS cust_address (
    id BIGSERIAL PRIMARY KEY,
    customer_id BIGINT NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
    address_label VARCHAR(50) NOT NULL DEFAULT 'Home',
    recipient_name VARCHAR(255),
    phone VARCHAR(20),
    address_line1 VARCHAR(255) NOT NULL,
    address_line2 VARCHAR(255),
    landmark VARCHAR(255),
    city VARCHAR(100) NOT NULL,
    state VARCHAR(100) NOT NULL,
    pincode VARCHAR(10) NOT NULL,
    country VARCHAR(100) NOT NULL DEFAULT 'India',
    latitude DECIMAL(10, 8),
    longitude DECIMAL(11, 8),
    is_default BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    CHECK ((latitude IS NULL) = (longitude IS NULL)),
    CHECK (latitude IS NULL OR latitude BETWEEN -90 AND 90),
    CHECK (longitude IS NULL OR longitude BETWEEN -180 AND 180)
);

CREATE INDEX IF NOT EXISTS idx_cust_address_customer ON cust_address(customer_id);
CREATE UNIQUE INDEX IF NOT EXISTS idx_cust_address_default_customer
    ON cust_address(customer_id) WHERE is_default = TRUE;

CREATE OR REPLACE FUNCTION update_cust_address_updated_at_column()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ language 'plpgsql';

DROP TRIGGER IF EXISTS update_cust_address_updated_at ON cust_address;
CREATE TRIGGER update_cust_address_updated_at
    BEFORE UPDATE ON cust_address
    FOR EACH ROW EXECUTE FUNCTION update_cust_address_updated_at_column();
