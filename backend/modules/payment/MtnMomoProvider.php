<?php
/**
 * Direct MTN Mobile Money (MoMo) integration — no aggregator in between.
 * MTN's real API is "MTN MoMo API" (Collections product for charges,
 * Disbursements product for payouts), OAuth2 client-credentials auth.
 * Sign up at https://momodeveloper.mtn.com/ for sandbox/production keys.
 *
 * Every method below is a clearly marked stub — replace the body with the
 * real HTTP call once you have MTN_MOMO_* credentials in config.php.
 */
require_once __DIR__ . '/PaymentProviderInterface.php';

class MtnMomoProvider implements PaymentProviderInterface {
    public function initiateCharge(string $txRef, float $amount, string $customerPhone): array {
        // TODO: POST to MTN MoMo Collections "Request to Pay" endpoint:
        //   POST https://sandbox.momodeveloper.mtn.com/collection/v1_0/requesttopay
        //   Headers: Authorization: Bearer <token>, X-Reference-Id: {txRef},
        //            X-Target-Environment, Ocp-Apim-Subscription-Key
        //   Body: { amount, currency: "ZMW", externalId: txRef,
        //           payer: { partyIdType: "MSISDN", partyId: customerPhone },
        //           payerMessage, payeeNote }
        // This triggers the PIN prompt directly on the customer's phone.
        return ['status' => 'pending', 'reference' => $txRef, 'redirect_url' => null];
    }

    public function verifyTransaction(string $reference): array {
        // TODO: GET https://sandbox.momodeveloper.mtn.com/collection/v1_0/requesttopay/{reference}
        // Real response has a `status` of SUCCESSFUL / FAILED / PENDING.
        return ['status' => 'successful', 'amount' => 0, 'currency' => 'ZMW'];
    }

    public function payoutVendor(string $vendorAccountRef, float $amount): array {
        // TODO: MTN MoMo Disbursements "Transfer" endpoint — pays the
        // vendor's MoMo account once escrow releases.
        return ['status' => 'pending', 'reference' => null];
    }
}
