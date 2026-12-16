-- Adds the six main stopping points along the Livingstone-Lusaka corridor
-- to whichever route is already named 'Livingstone - Lusaka'. Safe to run
-- on an existing database â€” skips any stop name that's already there
-- (e.g. if you already added "hungry lion" or others manually via the
-- admin portal, those are left untouched).

DO $$
DECLARE
    v_route_id UUID;
BEGIN
    SELECT id INTO v_route_id FROM routes WHERE name = 'Livingstone - Lusaka' LIMIT 1;

    IF v_route_id IS NULL THEN
        RAISE EXCEPTION 'No route named "Livingstone - Lusaka" found â€” check the routes table first.';
    END IF;

    INSERT INTO stops (route_id, name, sequence_no, latitude, longitude)
    SELECT v_route_id, s.name, s.sequence_no, s.latitude, s.longitude
    FROM (VALUES
        ('Livingstone', 1, -17.8419, 25.8543),
        ('Choma',       2, -16.8097, 26.9756),
        ('Monze',       3, -16.2725, 27.4794),
        ('Mazabuka',    4, -15.8560, 27.7614),
        ('Kafue',       5, -15.7690, 28.1820),
        ('Lusaka',      6, -15.3875, 28.3228)
    ) AS s(name, sequence_no, latitude, longitude)
    WHERE NOT EXISTS (
        SELECT 1 FROM stops WHERE stops.route_id = v_route_id AND stops.name = s.name
    );
END $$;
