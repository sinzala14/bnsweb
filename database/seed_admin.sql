-- Default Admin Account for boigrify.store (BusNstay Admin Portal)
-- Email:    admin@boigrify.store
-- Password: BusNstay@2026
-- Safe to run multiple times (updates password if email already exists).

INSERT INTO users (full_name, phone, email, password_hash, role)
VALUES (
    'BusNstay Admin',
    '+260761540501',
    'admin@boigrify.store',
    '$2y$10$5pWi2FjSw.V0L29NaITxx.ochZ5PmWuO24dAIMk/U/t51l.mQOiaS',
    'admin'
)
ON CONFLICT (email) DO UPDATE
SET password_hash = EXCLUDED.password_hash,
    role = 'admin',
    is_frozen = false;
