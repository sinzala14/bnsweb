-- =========================================================
-- Migration 013: Restaurant Business & Owner ID Verification Docs
-- =========================================================

ALTER TABLE restaurants
    ADD COLUMN IF NOT EXISTS business_doc_url TEXT,
    ADD COLUMN IF NOT EXISTS owner_id_doc_url TEXT;
