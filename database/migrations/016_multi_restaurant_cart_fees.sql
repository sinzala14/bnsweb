-- =========================================================
-- Migration 016: Multi-restaurant cart, Extras category,
--                platform fee & plastic bag fee on orders
-- Safe to run more than once.
-- =========================================================

-- 1. Allow an "extra" menu category (e.g. extra chips). Drinks and extras do
--    not change the delivery fee; only "food" items do.
DO $$
DECLARE
    c RECORD;
BEGIN
    FOR c IN
        SELECT con.conname
        FROM pg_constraint con
        JOIN pg_class rel ON rel.oid = con.conrelid
        WHERE rel.relname = 'menu_items'
          AND con.contype = 'c'
          AND pg_get_constraintdef(con.oid) ILIKE '%category%'
    LOOP
        EXECUTE format('ALTER TABLE menu_items DROP CONSTRAINT %I', c.conname);
    END LOOP;
END $$;

ALTER TABLE menu_items
    ADD CONSTRAINT menu_items_category_check CHECK (category IN ('food', 'drink', 'extra'));

-- 2. Fee breakdown + linking of orders placed together from several restaurants.
--    orders.fee_amount stays the delivery fee; total_amount includes every fee.
ALTER TABLE orders ADD COLUMN IF NOT EXISTS platform_fee   NUMERIC(10,2) NOT NULL DEFAULT 0;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS bag_fee        NUMERIC(10,2) NOT NULL DEFAULT 0;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS bag_count      INTEGER       NOT NULL DEFAULT 0;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS checkout_group VARCHAR(32);

CREATE INDEX IF NOT EXISTS idx_orders_checkout_group ON orders(checkout_group) WHERE checkout_group IS NOT NULL;
