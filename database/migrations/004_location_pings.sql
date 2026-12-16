-- Tracks the traveler's live position while an order is in progress, so
-- arrival time can be refined from proximity (distance-to-stop) rather
-- than only the manually-entered ETA. One row per GPS ping.

CREATE TABLE IF NOT EXISTS location_pings (
    id          UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    order_id    UUID NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    latitude    DOUBLE PRECISION NOT NULL,
    longitude   DOUBLE PRECISION NOT NULL,
    -- GOOGLE MAPS PLACEHOLDER: distance-to-stop / ETA computed server-side
    -- from this ping via the Distance Matrix API; stored here once available
    -- so the history doesn't need to be recomputed.
    distance_to_stop_meters INTEGER,
    eta_seconds             INTEGER,
    recorded_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_location_pings_order ON location_pings(order_id, recorded_at DESC);
