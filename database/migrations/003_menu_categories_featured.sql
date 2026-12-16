-- Adds food/drink categorization and admin-curated "featured" specials to
-- the menu, so travelers can order drinks alongside food and see a
-- Home screen of promoted items. Safe to run on an existing database.

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='menu_items' AND column_name='category') THEN
        ALTER TABLE menu_items ADD COLUMN category VARCHAR(10) NOT NULL DEFAULT 'food' CHECK (category IN ('food', 'drink'));
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='menu_items' AND column_name='is_featured') THEN
        ALTER TABLE menu_items ADD COLUMN is_featured BOOLEAN NOT NULL DEFAULT false;
    END IF;
END $$;

CREATE INDEX IF NOT EXISTS idx_menu_items_featured ON menu_items(is_featured) WHERE is_featured = true;
