-- Adds account freezing (users), restaurant approval workflow, and a
-- reports table for "report a problem" from either app. Safe to run on
-- an existing database.

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='users' AND column_name='is_frozen') THEN
        ALTER TABLE users ADD COLUMN is_frozen BOOLEAN NOT NULL DEFAULT false;
    END IF;
END $$;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_type WHERE typname = 'approval_status') THEN
        CREATE TYPE approval_status AS ENUM ('pending', 'approved', 'rejected');
    END IF;
END $$;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='restaurants' AND column_name='approval_status') THEN
        ALTER TABLE restaurants ADD COLUMN approval_status approval_status NOT NULL DEFAULT 'approved';
        -- Existing restaurants (onboarded directly by admin before this
        -- feature existed) are grandfathered in as already approved.
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='restaurants' AND column_name='rejection_reason') THEN
        ALTER TABLE restaurants ADD COLUMN rejection_reason TEXT;
    END IF;
END $$;

CREATE TABLE IF NOT EXISTS reports (
    id          UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id     UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    role        VARCHAR(10) NOT NULL,          -- 'traveler' or 'vendor', snapshot at time of report
    subject     VARCHAR(200) NOT NULL,
    message     TEXT NOT NULL,
    status      VARCHAR(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'resolved')),
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_reports_status ON reports(status);
CREATE INDEX IF NOT EXISTS idx_restaurants_approval ON restaurants(approval_status);
