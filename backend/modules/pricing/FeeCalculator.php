<?php
/**
 * Pricing Module — determines the pickup or delivery fee from a
 * fixed delivery fee charged on every order.
 */
class FeeCalculator {
    public const DELIVERY_FEE = 30.00;

    /**
     * @param int $stationLocation Retained for API compatibility; all orders
     *                             now use the fixed delivery fee.
     * @return array{type: string, amount: float}
     */
    public static function calculate(int $stationLocation): array {
        return ['type' => 'delivery', 'amount' => self::DELIVERY_FEE];
    }

    public static function grandTotal(float $subtotal, float $feeAmount): float {
        return round($subtotal + $feeAmount, 2);
    }
}
