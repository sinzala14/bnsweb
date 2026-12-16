-- =========================================================
-- Migration 011: Agent on Duty Email & Agent Role
-- =========================================================

-- 1. Add 'agent' to user_role enum so agents on duty can log into Approve Payments
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_enum e
        JOIN pg_type t ON e.enumtypid = t.oid
        WHERE t.typname = 'user_role' AND e.enumlabel = 'agent'
    ) THEN
        ALTER TYPE user_role ADD VALUE 'agent';
    END IF;
END $$;

-- 2. Key-value system_settings table (stores agent_on_duty_email, etc.)
CREATE TABLE IF NOT EXISTS system_settings (
    key        VARCHAR(80) PRIMARY KEY,
    value      TEXT,
    updated_by UUID REFERENCES users(id),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

INSERT INTO system_settings (key, value)
VALUES ('agent_on_duty_email', '')
ON CONFLICT (key) DO NOTHING;
