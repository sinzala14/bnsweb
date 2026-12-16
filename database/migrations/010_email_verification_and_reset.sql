-- =========================================================
-- Migration 010: Email Verification & Password Reset Codes (Resend)
-- =========================================================

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS email_verified BOOLEAN NOT NULL DEFAULT false,
    ADD COLUMN IF NOT EXISTS email_verified_at TIMESTAMPTZ;

-- Grandfather existing users so current accounts can keep signing in
UPDATE users SET email_verified = true, email_verified_at = COALESCE(email_verified_at, now())
WHERE email_verified = false;

CREATE TABLE IF NOT EXISTS email_codes (
    id          UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id     UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    email       VARCHAR(150) NOT NULL,
    purpose     VARCHAR(20) NOT NULL CHECK (purpose IN ('verify_email', 'reset_password')),
    code        VARCHAR(10) NOT NULL,
    expires_at  TIMESTAMPTZ NOT NULL,
    used_at     TIMESTAMPTZ,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_email_codes_lookup
    ON email_codes (LOWER(email), purpose, created_at DESC);
