-- =========================================================
-- Migration 019: Meal Sizes (Small/Medium/Large) & Add-ons / Toppings
-- =========================================================

ALTER TABLE menu_items
    ADD COLUMN IF NOT EXISTS size_options JSONB NOT NULL DEFAULT '[]'::jsonb;

ALTER TABLE menu_items
    ADD COLUMN IF NOT EXISTS addon_options JSONB NOT NULL DEFAULT '[]'::jsonb;

ALTER TABLE order_items
    ADD COLUMN IF NOT EXISTS selected_options JSONB;
