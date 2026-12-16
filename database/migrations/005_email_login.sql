-- Switches login to email-based (from phone-based). Phone is kept as
-- contact info but is no longer the login identifier. Existing rows with
-- no email are left as-is â€” Postgres allows multiple NULLs under a unique
-- constraint, so this doesn't break existing accounts, but they won't be
-- able to log in again until an email is added for them directly in the DB.

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'users_email_unique'
    ) THEN
        ALTER TABLE users ADD CONSTRAINT users_email_unique UNIQUE (email);
    END IF;
END $$;
