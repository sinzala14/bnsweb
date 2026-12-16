-- =========================================================
-- Migration 012: Restaurant Login Codes & Device Push Tokens
-- =========================================================

ALTER TABLE restaurants
    ADD COLUMN IF NOT EXISTS login_code VARCHAR(16),
    ADD COLUMN IF NOT EXISTS firebase_device_token TEXT;

CREATE UNIQUE INDEX IF NOT EXISTS idx_restaurants_login_code
    ON restaurants (UPPER(login_code))
    WHERE login_code IS NOT NULL;

-- Backfill any existing restaurants with a unique RST-XXXXXX code
UPDATE restaurants
SET login_code = 'RST-' || UPPER(SUBSTRING(REPLACE(id::text, '-', ''), 1, 6))
WHERE login_code IS NULL OR login_code = '';

INSERT INTO system_settings (key, value)
VALUES ('restaurant_app_download_url', 'https://boigrify.store/downloads/busnstay-restaurant.apk')
ON CONFLICT (key) DO NOTHING;
