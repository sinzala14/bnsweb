-- =========================================================
-- Migration 020: 40-min and 10-min Pre-ETA Arrival Alerts
-- =========================================================

ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS eta_alert_40m_sent_at TIMESTAMPTZ;

ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS eta_alert_10m_sent_at TIMESTAMPTZ;
