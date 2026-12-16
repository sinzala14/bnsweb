<?php
/**
 * Placeholder for a direct bank API integration (e.g. a Zambian bank's
 * merchant API for card/EFT payments) — wired the same way as the mobile
 * money providers, so a real bank integration can be dropped in later
 * without touching PaymentGateway or any calling code.
 */
require_once __DIR__ . '/PaymentProviderInterface.php';

class BankApiProvider implements PaymentProviderInterface {
    public function initiateCharge(string $txRef, float $amount, string $customerPhone): array {
        // TODO: real bank merchant API call. Card payments typically return
        // a redirect_url for a hosted payment page instead of a phone prompt.
        return ['status' => 'pending', 'reference' => $txRef, 'redirect_url' => null];
    }

    public function verifyTransaction(string $reference): array {
        // TODO: real bank verification call.
        return ['status' => 'successful', 'amount' => 0, 'currency' => 'ZMW'];
    }

    public function payoutVendor(string $vendorAccountRef, float $amount): array {
        // TODO: real bank payout/EFT call.
        return ['status' => 'pending', 'reference' => null];
    }
}
