<?php
/**
 * Payment Module — factory that picks the right provider for a payment
 * method. This is the only place that maps "mtn_momo" / "airtel_money" /
 * "card" to a concrete class — add a new method by adding one line here
 * and one new class implementing PaymentProviderInterface.
 */
require_once __DIR__ . '/PaymentProviderInterface.php';
require_once __DIR__ . '/MtnMomoProvider.php';
require_once __DIR__ . '/AirtelMoneyProvider.php';
require_once __DIR__ . '/BankApiProvider.php';
require_once __DIR__ . '/TestPaymentProvider.php';

class PaymentGateway {
    private const PROVIDERS = [
        'test_payment' => TestPaymentProvider::class,
        'whatsapp'     => TestPaymentProvider::class,
        'airtel_money' => AirtelMoneyProvider::class,
        'mtn_momo'     => MtnMomoProvider::class,
        'card'         => BankApiProvider::class,
    ];

    public static function forMethod(string $method): PaymentProviderInterface {
        $class = self::PROVIDERS[$method] ?? null;
        if (!$class) {
            throw new InvalidArgumentException("No payment provider registered for method: $method");
        }
        return new $class();
    }
}
