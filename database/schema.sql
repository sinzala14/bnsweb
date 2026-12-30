-- =========================================================
-- BusNstay Database Schema  (PostgreSQL)
-- Order-ahead food platform for intercity bus travelers
-- Region: Livingstone <-> Lusaka (expandable)
-- =========================================================

-- Uses PostgreSQL built-in gen_random_uuid() (no extension privilege required)

-- ---------- ENUM TYPES ----------
CREATE TYPE user_role       AS ENUM ('traveler', 'vendor', 'admin', 'agent');
CREATE TYPE order_status    AS ENUM ('placed', 'confirmed', 'preparing', 'ready', 'picked_up', 'cancelled', 'refunded');
CREATE TYPE payment_status  AS ENUM ('pending', 'held_escrow', 'paid_out', 'refunded', 'failed');
CREATE TYPE payment_method  AS ENUM ('mtn_momo', 'airtel_money', 'card', 'whatsapp');
CREATE TYPE approval_status AS ENUM ('pending', 'approved', 'rejected');

-- ---------- USERS ----------
CREATE TABLE users (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    full_name       VARCHAR(150) NOT NULL,
    phone           VARCHAR(20) UNIQUE NOT NULL,
    email           VARCHAR(150) UNIQUE,
    password_hash   VARCHAR(255) NOT NULL,
    role            user_role NOT NULL DEFAULT 'traveler',
    is_frozen       BOOLEAN NOT NULL DEFAULT false,   -- admin can freeze an account to block login
    email_verified  BOOLEAN NOT NULL DEFAULT false,
    email_verified_at TIMESTAMPTZ,
    employee_pin_hash VARCHAR(255),
    employee_pin_code VARCHAR(16),
    agent_stop_id   UUID,
    agent_number    INTEGER,
    is_on_duty      BOOLEAN NOT NULL DEFAULT true,
    cycle_handled_count INTEGER NOT NULL DEFAULT 0,
    total_assigned_orders INTEGER NOT NULL DEFAULT 0,
    firebase_device_token TEXT,        -- FIREBASE PLACEHOLDER: FCM token for push notifications
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);
-- Login is email-based; phone is kept as contact info only.

-- ---------- ROUTES & STOPS ----------
CREATE TABLE routes (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    name            VARCHAR(150) NOT NULL,
    origin          VARCHAR(100) NOT NULL,
    destination     VARCHAR(100) NOT NULL,
    is_active       BOOLEAN NOT NULL DEFAULT true,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE stops (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    route_id        UUID NOT NULL REFERENCES routes(id) ON DELETE CASCADE,
    name            VARCHAR(150) NOT NULL,
    sequence_no     INTEGER NOT NULL,
    latitude        DOUBLE PRECISION NOT NULL,        -- GOOGLE MAPS PLACEHOLDER: stop geocoordinates
    longitude       DOUBLE PRECISION NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------- RESTAURANTS / VENDORS ----------
CREATE TABLE restaurants (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    owner_user_id   UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name            VARCHAR(150) NOT NULL,
    description     TEXT,
    stop_id         UUID NOT NULL REFERENCES stops(id) ON DELETE RESTRICT,
    latitude        DOUBLE PRECISION,                 -- GOOGLE MAPS PLACEHOLDER: exact restaurant pin
    longitude       DOUBLE PRECISION,
    avg_prep_minutes INTEGER NOT NULL DEFAULT 15,
    is_open         BOOLEAN NOT NULL DEFAULT true,
    approval_status approval_status NOT NULL DEFAULT 'approved',  -- self-registered restaurants start 'pending'
    rejection_reason TEXT,
    station_location SMALLINT NOT NULL DEFAULT 0 CHECK (station_location IN (0, 1)),  -- retained restaurant metadata; orders all use K30 delivery fee
    logo_url        TEXT,
    login_code      VARCHAR(16) UNIQUE,
    firebase_device_token TEXT,
    business_doc_url TEXT,
    owner_id_doc_url TEXT,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE menu_items (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    restaurant_id   UUID NOT NULL REFERENCES restaurants(id) ON DELETE CASCADE,
    name            VARCHAR(150) NOT NULL,
    description     TEXT,
    price           NUMERIC(10,2) NOT NULL,
    category        VARCHAR(10) NOT NULL DEFAULT 'food' CHECK (category IN ('food', 'drink', 'extra')),
    is_featured     BOOLEAN NOT NULL DEFAULT false,  -- admin-curated "Today's Specials" on the Home screen
    is_available    BOOLEAN NOT NULL DEFAULT true,
    image_url       TEXT,   -- set by the vendor or admin when adding the item; price is not editable after creation
    size_options    JSONB NOT NULL DEFAULT '[]'::jsonb,
    addon_options   JSONB NOT NULL DEFAULT '[]'::jsonb,
    approval_status approval_status NOT NULL DEFAULT 'approved',
    rejection_reason TEXT,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------- ORDERS ----------
CREATE TABLE orders (
    id                    UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    traveler_id           UUID NOT NULL REFERENCES users(id),
    restaurant_id         UUID NOT NULL REFERENCES restaurants(id),
    stop_id               UUID NOT NULL REFERENCES stops(id),
    status                order_status NOT NULL DEFAULT 'placed',
    traveler_lat          DOUBLE PRECISION,             -- GOOGLE MAPS PLACEHOLDER: traveler's live position (optional)
    traveler_lng          DOUBLE PRECISION,
    bus_name              VARCHAR(150),
    seat_number           VARCHAR(20),
    order_summary         TEXT,
    customer_time_track   TIMESTAMPTZ,          -- when the customer says the bus left Livingstone
    estimated_arrival     TIMESTAMPTZ NOT NULL,
    eta_source            VARCHAR(20) DEFAULT 'distance_table',  -- 'gps' or 'distance_table'
    last_eta_update       TIMESTAMPTZ NOT NULL DEFAULT now(),
    eta_alert_40m_sent_at TIMESTAMPTZ,
    eta_alert_10m_sent_at TIMESTAMPTZ,
    subtotal              NUMERIC(10,2),
    fee_type              VARCHAR(10) CHECK (fee_type IN ('pickup', 'delivery')),
    fee_amount            NUMERIC(10,2) NOT NULL DEFAULT 0,          -- delivery fee (by number of food items)
    platform_fee          NUMERIC(10,2) NOT NULL DEFAULT 0,
    bag_fee               NUMERIC(10,2) NOT NULL DEFAULT 0,
    bag_count             INTEGER       NOT NULL DEFAULT 0,
    checkout_group        VARCHAR(32),                                -- links orders placed together from several restaurants
    total_amount          NUMERIC(10,2) NOT NULL,   -- grand total: subtotal + all fees
    commission_amount     NUMERIC(10,2) NOT NULL DEFAULT 0,
    special_instructions  TEXT,
    approval_code         VARCHAR(16) UNIQUE,
    payment_channel       VARCHAR(30),
    approved_by           UUID REFERENCES users(id),
    approved_at           TIMESTAMPTZ,
    payment_reference     VARCHAR(150),
    assigned_agent_id     UUID REFERENCES users(id) ON DELETE SET NULL,
    assigned_at           TIMESTAMPTZ,
    delivery_status       VARCHAR(24) NOT NULL DEFAULT 'pending' CHECK (delivery_status IN ('pending', 'out_for_delivery', 'delivered', 'failed')),
    delivery_failure_reason TEXT,
    customer_complaint    TEXT,
    delivered_at          TIMESTAMPTZ,
    delivered_by          UUID REFERENCES users(id) ON DELETE SET NULL,
    created_at            TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at            TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE order_items (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    order_id        UUID NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    menu_item_id    UUID NOT NULL REFERENCES menu_items(id),
    item_name       VARCHAR(150) NOT NULL,
    unit_price      NUMERIC(10,2) NOT NULL,
    quantity        INTEGER NOT NULL DEFAULT 1,
    line_total      NUMERIC(10,2) NOT NULL,
    meal_status     VARCHAR(20) NOT NULL DEFAULT 'pending' CHECK (meal_status IN ('pending', 'preparing', 'ready', 'delivered', 'unavailable')),
    is_available_at_delivery BOOLEAN NOT NULL DEFAULT true,
    customer_complaint TEXT,
    selected_options JSONB
);

CREATE TABLE order_status_history (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    order_id        UUID NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    status          order_status NOT NULL,
    changed_by      UUID REFERENCES users(id),
    note            TEXT,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE eta_updates (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    order_id        UUID NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    previous_eta    TIMESTAMPTZ NOT NULL,
    new_eta         TIMESTAMPTZ NOT NULL,
    updated_by      UUID REFERENCES users(id),
    reason          VARCHAR(255),
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------- PAYMENTS ----------
CREATE TABLE payments (
    id                  UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    order_id            UUID NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    method              payment_method NOT NULL,
    status              payment_status NOT NULL DEFAULT 'pending',
    amount              NUMERIC(10,2) NOT NULL,
    provider_reference  VARCHAR(150),      -- PAYMENT: tx_ref / transaction id from the provider (MTN MoMo, Airtel Money, etc.)
    payload_raw         JSONB,             -- PAYMENT: store raw webhook payload for audit
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------- ROUTE DISTANCES ----------
-- Locally-stored distances from Livingstone â€” ETA calculation never
-- depends on an internet mapping service. One row per destination stop.
CREATE TABLE route_distances (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    stop_id         UUID NOT NULL REFERENCES stops(id) ON DELETE CASCADE UNIQUE,
    distance_km     NUMERIC(6,1) NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------- LOCATION PINGS ----------
-- One row per GPS ping while an order is in progress â€” lets arrival time be
-- refined from proximity (distance-to-stop) rather than only the
-- traveler's manually-entered ETA.
CREATE TABLE location_pings (
    id                      UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    order_id                UUID NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    latitude                DOUBLE PRECISION NOT NULL,
    longitude               DOUBLE PRECISION NOT NULL,
    -- GOOGLE MAPS PLACEHOLDER: distance-to-stop / ETA computed server-side
    -- via the Distance Matrix API, stored here once available.
    distance_to_stop_meters INTEGER,
    eta_seconds             INTEGER,
    recorded_at             TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------- REPORTS ----------
-- "Report a problem" from either app â€” a traveler or vendor flagging an
-- issue for the admin team to review.
CREATE TABLE reports (
    id          UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id     UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    role        VARCHAR(10) NOT NULL,
    subject     VARCHAR(200) NOT NULL,
    message     TEXT NOT NULL,
    status      VARCHAR(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'resolved')),
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------- EMAIL VERIFICATION & PASSWORD RESET CODES ----------
CREATE TABLE email_codes (
    id          UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id     UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    email       VARCHAR(150) NOT NULL,
    purpose     VARCHAR(20) NOT NULL CHECK (purpose IN ('verify_email', 'reset_password')),
    code        VARCHAR(10) NOT NULL,
    expires_at  TIMESTAMPTZ NOT NULL,
    used_at     TIMESTAMPTZ,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX idx_email_codes_lookup ON email_codes (LOWER(email), purpose, created_at DESC);

-- ---------- SYSTEM SETTINGS (Agent on Duty Email & App URLs) ----------
CREATE TABLE system_settings (
    key        VARCHAR(80) PRIMARY KEY,
    value      TEXT,
    updated_by UUID REFERENCES users(id),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
INSERT INTO system_settings (key, value) VALUES ('agent_on_duty_email', '') ON CONFLICT (key) DO NOTHING;
INSERT INTO system_settings (key, value) VALUES ('agent_app_download_url', 'https://boigrify.store/downloads/busnstay-agent.apk') ON CONFLICT (key) DO NOTHING;

-- ---------- AGENT OFF-DUTY / SICK LEAVE REQUESTS ----------
CREATE TABLE agent_leave_requests (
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
ALTER TABLE users ADD CONSTRAINT users_agent_stop_fk FOREIGN KEY (agent_stop_id) REFERENCES stops(id) ON DELETE SET NULL;

-- ---------- INDEXES ----------
CREATE INDEX idx_restaurants_stop ON restaurants(stop_id);
CREATE INDEX idx_menu_items_restaurant ON menu_items(restaurant_id);
CREATE INDEX idx_menu_items_approval ON menu_items(approval_status);
CREATE INDEX idx_orders_traveler ON orders(traveler_id);
CREATE INDEX idx_orders_restaurant ON orders(restaurant_id);
CREATE INDEX idx_orders_status ON orders(status);
CREATE INDEX idx_payments_order ON payments(order_id);
CREATE INDEX idx_stops_route ON stops(route_id);
CREATE INDEX idx_location_pings_order ON location_pings(order_id, recorded_at DESC);
CREATE INDEX idx_menu_items_featured ON menu_items(is_featured) WHERE is_featured = true;
CREATE INDEX idx_reports_status ON reports(status);
CREATE INDEX idx_restaurants_approval ON restaurants(approval_status);
CREATE INDEX idx_route_distances_stop ON route_distances(stop_id);

-- ---------- SEED: Livingstone - Lusaka route ----------
-- Main stopping points along the corridor where travelers can order ahead.
-- Coordinates are approximate town centers â€” refine via the admin portal
-- once the GOOGLE MAPS PLACEHOLDER geocoding is wired in.
DO $$
DECLARE
    v_route_id UUID;
BEGIN
    INSERT INTO routes (id, name, origin, destination)
    VALUES (gen_random_uuid(), 'Livingstone - Lusaka', 'Livingstone', 'Lusaka')
    RETURNING id INTO v_route_id;

    INSERT INTO stops (route_id, name, sequence_no, latitude, longitude) VALUES
        (v_route_id, 'Livingstone', 1, -17.8419, 25.8543),
        (v_route_id, 'Choma',       2, -16.8097, 26.9756),
        (v_route_id, 'Monze',       3, -16.2725, 27.4794),
        (v_route_id, 'Mazabuka',    4, -15.8560, 27.7614),
        (v_route_id, 'Kafue',       5, -15.7690, 28.1820),
        (v_route_id, 'Lusaka',      6, -15.3875, 28.3228);
END $$;

-- ---------- SEED: distances from Livingstone (for offline ETA calc) ----------
INSERT INTO route_distances (stop_id, distance_km)
SELECT id, d.distance_km FROM stops
JOIN (VALUES
    ('Choma', 170), ('Monze', 300), ('Mazabuka', 430), ('Kafue', 540), ('Lusaka', 610)
) AS d(name, distance_km) ON stops.name = d.name;
