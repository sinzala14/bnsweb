-- Require admin approval for vendor-submitted menu items. Existing items
-- remain approved to avoid hiding live menus during the upgrade.
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='menu_items' AND column_name='approval_status') THEN
        ALTER TABLE menu_items ADD COLUMN approval_status approval_status NOT NULL DEFAULT 'approved';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='menu_items' AND column_name='rejection_reason') THEN
        ALTER TABLE menu_items ADD COLUMN rejection_reason TEXT;
    END IF;
END $$;

CREATE INDEX IF NOT EXISTS idx_menu_items_approval ON menu_items(approval_status);

-- Historical order totals remain unchanged. New orders use K30 via FeeCalculator.
