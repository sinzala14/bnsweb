<?php
/**
 * ETA Calculation Module — pure, offline-first logic. Never depends on an
 * internet mapping service: estimates arrival from the customer's stated
 * departure time and a locally-stored route distance, at a fixed average
 * bus speed. GPS-based recalculation (see GpsEtaCalculator) is used
 * instead when a live device position is available; this class is always
 * the fallback.
 */
class EtaCalculator {
    private const AVERAGE_SPEED_KMH = 100;

    /**
     * @param DateTimeImmutable $departureTime  When the customer says the bus left Livingstone.
     * @param float             $distanceKm     Route distance from route_distances.
     * @return DateTimeImmutable Estimated arrival time.
     */
    public static function estimateArrival(DateTimeImmutable $departureTime, float $distanceKm): DateTimeImmutable {
        $hours = $distanceKm / self::AVERAGE_SPEED_KMH;
        $seconds = (int) round($hours * 3600);
        return $departureTime->modify("+{$seconds} seconds");
    }

    public static function averageSpeedKmh(): int {
        return self::AVERAGE_SPEED_KMH;
    }
}
