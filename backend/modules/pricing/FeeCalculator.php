<?php
/**
 * Pricing Module — busNstay cart fees.
 *
 * Delivery fee  : based ONLY on the number of FOOD items in the cart
 *                 (drinks and extras never change it).
 *                   1 food = K30, 2 = K50, 3 = K70, 4 = K100 (max 4 foods per cart).
 * Platform fee  : based on the items total (subtotal).
 *                   K1–150 = K3.50, K150–300 = K6.50, K300–500 = K11.50,
 *                   K500–1000 = K21.50 (and above).
 * Plastic bags  : K2 each. 1 bag by default; a 2nd bag is added when the cart
 *                 has more than 3 foods, or 3 foods together with 3+ drinks/extras.
 */
class FeeCalculator {
    /** Legacy single-item delivery fee (1 food item). */
    public const DELIVERY_FEE = 30.00;

    public const MAX_FOOD_ITEMS = 4;
    public const BAG_PRICE      = 2.00;

    /** food count => delivery fee */
    public const DELIVERY_TIERS = [1 => 30.00, 2 => 50.00, 3 => 70.00, 4 => 100.00];

    /** [upper bound of items total, platform fee] — checked in order */
    public const PLATFORM_TIERS = [
        [150.00,  3.50],
        [300.00,  6.50],
        [500.00, 11.50],
        [1000.00, 21.50],
    ];

    /** Categories that count towards the delivery fee. Everything else is a drink/extra. */
    public static function isFood(?string $category): bool {
        return ($category ?? 'food') === 'food';
    }

    public static function deliveryFee(int $foodCount): float {
        if ($foodCount <= 0) {
            return 0.0;
        }
        $capped = min($foodCount, self::MAX_FOOD_ITEMS);
        return self::DELIVERY_TIERS[$capped];
    }

    public static function platformFee(float $itemsTotal): float {
        if ($itemsTotal <= 0) {
            return 0.0;
        }
        foreach (self::PLATFORM_TIERS as [$upper, $fee]) {
            if ($itemsTotal <= $upper) {
                return $fee;
            }
        }
        // Above K1000 — keep the top tier.
        return self::PLATFORM_TIERS[count(self::PLATFORM_TIERS) - 1][1];
    }

    public static function bagCount(int $foodCount, int $otherCount): int {
        if ($foodCount + $otherCount <= 0) {
            return 0;
        }
        if ($foodCount > 3 || ($foodCount >= 3 && $otherCount >= 3)) {
            return 2;
        }
        return 1;
    }

    /**
     * Full fee breakdown for a cart.
     *
     * @param array<int, array{price: float|string, qty: int|string, category?: string|null}> $items
     * @return array{food_count:int, other_count:int, subtotal:float, delivery_fee:float,
     *               platform_fee:float, bag_count:int, bag_fee:float, fees_total:float, grand_total:float}
     */
    public static function breakdown(array $items): array {
        $food = 0;
        $other = 0;
        $subtotal = 0.0;
        foreach ($items as $it) {
            $qty = max(0, (int) ($it['qty'] ?? $it['quantity'] ?? 0));
            $subtotal += ((float) $it['price']) * $qty;
            if (self::isFood($it['category'] ?? 'food')) {
                $food += $qty;
            } else {
                $other += $qty;
            }
        }
        $subtotal = round($subtotal, 2);
        $delivery = self::deliveryFee($food);
        $platform = self::platformFee($subtotal);
        $bags     = self::bagCount($food, $other);
        $bagFee   = round($bags * self::BAG_PRICE, 2);
        $fees     = round($delivery + $platform + $bagFee, 2);

        return [
            'food_count'   => $food,
            'other_count'  => $other,
            'subtotal'     => $subtotal,
            'delivery_fee' => $delivery,
            'platform_fee' => $platform,
            'bag_count'    => $bags,
            'bag_fee'      => $bagFee,
            'fees_total'   => $fees,
            'grand_total'  => round($subtotal + $fees, 2),
        ];
    }

    /**
     * @param int $stationLocation Retained for API compatibility.
     * @return array{type: string, amount: float}
     */
    public static function calculate(int $stationLocation): array {
        return ['type' => 'delivery', 'amount' => self::DELIVERY_FEE];
    }

    public static function grandTotal(float $subtotal, float $feeAmount): float {
        return round($subtotal + $feeAmount, 2);
    }
}
