-- Adds station-location-based pricing, bus/ETA tracking fields on orders,
-- and a locally-stored distance table so ETA never depends on an internet
-- service. Safe to run on an existing database.

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='restaurants' AND column_name='station_location') THEN
        ALTER TABLE restaurants ADD COLUMN station_location SMALLINT NOT NULL DEFAULT 0 CHECK (station_location IN (0, 1));
        -- Retained restaurant metadata. All new orders use the fixed K30 delivery fee.
    END IF;
END $$;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='orders' AND column_name='bus_name') THEN
        ALTER TABLE orders ADD COLUMN bus_name VARCHAR(150);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='orders' AND column_name='order_summary') THEN
        ALTER TABLE orders ADD COLUMN order_summary TEXT;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='orders' AND column_name='customer_time_track') THEN
        ALTER TABLE orders ADD COLUMN customer_time_track TIMESTAMPTZ;  -- when the customer says the bus left Livingstone
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='orders' AND column_name='subtotal') THEN
        ALTER TABLE orders ADD COLUMN subtotal NUMERIC(10,2);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='orders' AND column_name='fee_type') THEN
        ALTER TABLE orders ADD COLUMN fee_type VARCHAR(10) CHECK (fee_type IN ('pickup', 'delivery'));
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='orders' AND column_name='fee_amount') THEN
        ALTER TABLE orders ADD COLUMN fee_amount NUMERIC(10,2) NOT NULL DEFAULT 0;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='orders' AND column_name='eta_source') THEN
        -- 'gps' when computed from a live device position, 'distance_table' when
        -- computed from the offline route_distances table (see below).
        ALTER TABLE orders ADD COLUMN eta_source VARCHAR(20) DEFAULT 'distance_table';
    END IF;
END $$;

-- Locally-stored route distances from Livingstone â€” the ETA calculation
-- never depends on an internet mapping service. One row per destination stop.
CREATE TABLE IF NOT EXISTS route_distances (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    stop_id         UUID NOT NULL REFERENCES stops(id) ON DELETE CASCADE UNIQUE,
    distance_km     NUMERIC(6,1) NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- Seed the known distances from Livingstone (per the spec table) for
-- whichever of these stop names already exist.
INSERT INTO route_distances (stop_id, distance_km)
SELECT id, d.distance_km FROM stops
JOIN (VALUES
    ('Choma', 170), ('Monze', 300), ('Mazabuka', 430), ('Kafue', 540), ('Lusaka', 610)
) AS d(name, distance_km) ON stops.name = d.name
ON CONFLICT (stop_id) DO UPDATE SET distance_km = EXCLUDED.distance_km;
