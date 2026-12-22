-- =========================================================
-- Migration 017: Stop-Linked Agents, Round-Robin Dispatch,
--                Off-Duty Requests & Meal/Delivery Tracking
-- Safe to run more than once.
-- =========================================================

-- 1. Link agents to a stop, assign per-stop agent numbers, store admin-visible personal key code for WhatsApp sharing, and track duty + round-robin circle state
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS employee_pin_code     VARCHAR(16),
    ADD COLUMN IF NOT EXISTS agent_stop_id         UUID REFERENCES stops(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS agent_number          INTEGER,
    ADD COLUMN IF NOT EXISTS is_on_duty            BOOLEAN NOT NULL DEFAULT true,
    ADD COLUMN IF NOT EXISTS cycle_handled_count   INTEGER NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS total_assigned_orders INTEGER NOT NULL DEFAULT 0;

CREATE UNIQUE INDEX IF NOT EXISTS idx_users_stop_agent_number
    ON users (agent_stop_id, agent_number)
    WHERE role = 'agent' AND agent_stop_id IS NOT NULL AND agent_number IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_users_agent_dispatch
    ON users (agent_stop_id, is_on_duty, cycle_handled_count, agent_number)
    WHERE role = 'agent';

-- 2. Agent off-duty / sick leave requests (agent submits reason -> admin approves/rejects)
CREATE TABLE IF NOT EXISTS agent_leave_requests (
    id          UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    agent_id    UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    stop_id     UUID REFERENCES stops(id) ON DELETE SET NULL,
    reason      TEXT NOT NULL,
    status      approval_status NOT NULL DEFAULT 'pending',
    admin_note  TEXT,
    reviewed_by UUID REFERENCES users(id) ON DELETE SET NULL,
    reviewed_at TIMESTAMPTZ,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_agent_leave_requests_status
    ON agent_leave_requests (status, created_at DESC);

CREATE INDEX IF NOT EXISTS idx_agent_leave_requests_agent
    ON agent_leave_requests (agent_id, created_at DESC);

-- 3. Order assignment & final delivery outcome / failure reason / customer complaint
ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS assigned_agent_id       UUID REFERENCES users(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS assigned_at             TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS delivery_status         VARCHAR(24) NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS delivery_failure_reason TEXT,
    ADD COLUMN IF NOT EXISTS customer_complaint      TEXT,
    ADD COLUMN IF NOT EXISTS delivered_at            TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS delivered_by            UUID REFERENCES users(id) ON DELETE SET NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'orders_delivery_status_check'
    ) THEN
        ALTER TABLE orders
            ADD CONSTRAINT orders_delivery_status_check
            CHECK (delivery_status IN ('pending', 'out_for_delivery', 'delivered', 'failed'));
    END IF;
END $$;

CREATE INDEX IF NOT EXISTS idx_orders_assigned_agent
    ON orders (assigned_agent_id, created_at DESC)
    WHERE assigned_agent_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_orders_stop_delivery_status
    ON orders (stop_id, delivery_status);

-- 4. Per-meal tracking, availability at delivery, and meal-specific customer complaints
ALTER TABLE order_items
    ADD COLUMN IF NOT EXISTS meal_status              VARCHAR(20) NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS is_available_at_delivery BOOLEAN NOT NULL DEFAULT true,
    ADD COLUMN IF NOT EXISTS customer_complaint       TEXT;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'order_items_meal_status_check'
    ) THEN
        ALTER TABLE order_items
            ADD CONSTRAINT order_items_meal_status_check
            CHECK (meal_status IN ('pending', 'preparing', 'ready', 'delivered', 'unavailable'));
    END IF;
END $$;

-- 5. Default download URL setting for the Agent App APK
INSERT INTO system_settings (key, value)
VALUES ('agent_app_download_url', 'https://boigrify.store/downloads/busnstay-agent.apk')
ON CONFLICT (key) DO NOTHING;
