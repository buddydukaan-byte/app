-- Persist each shop's selected public-store color theme.
ALTER TABLE shops
    ADD COLUMN IF NOT EXISTS store_theme VARCHAR(20)
        CHECK (store_theme IS NULL OR store_theme IN ('ocean', 'sunset', 'forest', 'violet', 'rose', 'amber', 'cyan', 'indigo'));
