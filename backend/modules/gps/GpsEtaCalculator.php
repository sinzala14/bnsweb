<?php
/**
 * GPS Tracking Module — recalculates ETA from a live device position when
 * available, using the straight-line (haversine) distance to the
 * destination stop at the same average speed as the offline calculator.
 * Falls back to EtaCalculator (the distance table) when no GPS position
 * is supplied — the caller decides which one applies (see
 * orders/location_ping.php), this class never reaches out to the network.
 */
require_once __DIR__ . '/../eta/EtaCalculator.php';

class GpsEtaCalculator {
    private const AVERAGE_SPEED_KMH = 100;
    private const EARTH_RADIUS_KM = 6371;

    /** Haversine distance between two lat/lng points, in kilometers. */
    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        return self::EARTH_RADIUS_KM * $c;
    }

    /**
     * @param float $currentLat  Live device latitude.
     * @param float $currentLng  Live device longitude.
     * @param float $destLat     Destination stop latitude.
     * @param float $destLng     Destination stop longitude.
     * @return DateTimeImmutable Estimated arrival time from now.
     */
    public static function estimateArrivalFromPosition(float $currentLat, float $currentLng, float $destLat, float $destLng): DateTimeImmutable {
        $distanceKm = self::distanceKm($currentLat, $currentLng, $destLat, $destLng);
        $hours = $distanceKm / self::AVERAGE_SPEED_KMH;
        $seconds = (int) round($hours * 3600);
        return (new DateTimeImmutable('now'))->modify("+{$seconds} seconds");
    }
}
