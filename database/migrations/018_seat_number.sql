-- =========================================================
-- Migration 018: Seat Number on Orders (replaces number plate)
-- =========================================================

ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS seat_number VARCHAR(20);
