-- =========================================================
-- Migration 009: Web Ordering, WhatsApp Checkout & Admin Approval Codes
-- =========================================================

-- 1. Allow 'whatsapp' as a payment_method for WhatsApp-assisted manual orders
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_enum e
        JOIN pg_type t ON e.enumtypid = t.oid
        WHERE t.typname = 'payment_method' AND e.enumlabel = 'whatsapp'
    ) THEN
        ALTER TYPE payment_method ADD VALUE 'whatsapp';
    END IF;
END $$;

-- 2. Add approval code & admin manual-approval metadata to orders
ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS approval_code VARCHAR(16),
    ADD COLUMN IF NOT EXISTS payment_channel VARCHAR(30),
    ADD COLUMN IF NOT EXISTS approved_by UUID REFERENCES users(id),
    ADD COLUMN IF NOT EXISTS approved_at TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS payment_reference VARCHAR(150);

CREATE UNIQUE INDEX IF NOT EXISTS idx_orders_approval_code
    ON orders(approval_code)
    WHERE approval_code IS NOT NULL;
