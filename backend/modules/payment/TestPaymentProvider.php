<?php
/**
 * Test Payment Provider — instantly approves payments for testing and demos.
 * Use payment_method: "test_payment" in order creation.
 */
require_once __DIR__ . '/PaymentProviderInterface.php';

class TestPaymentProvider implements PaymentProviderInterface
{
    public function initiateCharge(string $txRef, float $amount, string $customerPhone): array
    {
        return [
            'status'       => 'successful',
            'reference'    => $txRef,
            'redirect_url' => null,
            'message'      => 'Test payment completed immediately with success.'
        ];
    }

    public function verifyTransaction(string $reference): array
    {
        return [
            'status'   => 'successful',
            'amount'   => 0.0,
            'currency' => 'ZMW',
            'message'  => 'Test transaction verified successfully.'
        ];
    }

    public function payoutVendor(string $vendorAccountRef, float $amount): array
    {
        return [
            'status'  => 'successful',
            'message' => 'Test payout processed.'
        ];
    }
}
