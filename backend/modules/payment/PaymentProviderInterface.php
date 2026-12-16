<?php
/**
 * Payment Module — common interface every payment provider implements.
 * Add a new provider (a bank API, a different mobile money operator,
 * etc.) by writing one class that implements this interface and
 * registering it in PaymentGateway::PROVIDERS — nothing else in the
 * codebase needs to change.
 */
interface PaymentProviderInterface {
    /**
     * Starts a charge. Returns a provider-agnostic shape so the caller
     * never needs to know which provider handled it.
     *
     * @return array{status: string, reference: string, redirect_url: ?string}
     */
    public function initiateCharge(string $txRef, float $amount, string $customerPhone): array;

    /**
     * Verifies a transaction server-side. Never trust a client-supplied
     * "payment succeeded" on its own — always re-check with the provider.
     *
     * @return array{status: string, amount: float, currency: string}
     */
    public function verifyTransaction(string $reference): array;

    /** Pays out to a vendor once an order's escrow window closes. */
    public function payoutVendor(string $vendorAccountRef, float $amount): array;
}
