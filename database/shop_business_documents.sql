-- Store each shop's validated public Google Drive business document links.
ALTER TABLE shops
    ADD COLUMN IF NOT EXISTS business_documents JSONB NOT NULL DEFAULT '{}'::jsonb
        CHECK (jsonb_typeof(business_documents) = 'object');
