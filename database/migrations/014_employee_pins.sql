-- =========================================================
-- Migration 014: Employee PINs for No-Login Order Approval
-- =========================================================

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS employee_pin_hash VARCHAR(255);

-- Default starter PIN '1234' for existing admins/agents without a PIN yet
-- (change immediately in Admin Portal -> Agent on Duty)
UPDATE users
SET employee_pin_hash = '$2y$10$rUDuDgTLchQVlXu706Z9vObWDXSpxA22a6qZXn92racb.9c105kja'
WHERE role IN ('admin', 'agent') AND employee_pin_hash IS NULL;
