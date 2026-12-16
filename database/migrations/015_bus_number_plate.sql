-- =========================================================
-- Migration 015: Bus Number Plate on Orders
-- =========================================================

ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS bus_plate VARCHAR(40);
