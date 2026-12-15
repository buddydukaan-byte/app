-- Optional delivery partner profile image used on customer tracking pages.
-- Run once after database/delivery_portal.sql.

ALTER TABLE delivery_persons
    ADD COLUMN IF NOT EXISTS profile_image_url TEXT;

ALTER TABLE delivery_persons
    DROP CONSTRAINT IF EXISTS delivery_persons_profile_image_url_length_check;
ALTER TABLE delivery_persons
    ADD CONSTRAINT delivery_persons_profile_image_url_length_check
    CHECK (
        profile_image_url IS NULL
        OR (length(profile_image_url) <= 2048 AND profile_image_url <> '')
    );
