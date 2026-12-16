<?php

require_once __DIR__ . '/PaymentProviderInterface.php';
require_once __DIR__ . '/../../config/config.php';

class AirtelMoneyProvider implements PaymentProviderInterface
{
    private ?string $accessToken = null;
    private bool $isMockMode = false;

    public function __construct()
    {
        // No client object initialization needed for raw curl / file_get_contents,
        // but we keep constructor for interface compatibility or future use.
    }

    /**
     * Clean and format phone number to standard 9-digit MSISDN for Airtel Zambia
     */
    private function formatPhoneNumber(string $phone): string
    {
        // Remove all non-digit characters
        $phone = preg_replace('/\D/', '', $phone);

        // If it starts with 260, strip 260
        if (str_starts_with($phone, '260')) {
            $phone = substr($phone, 3);
        }

        // If it starts with 0, strip 0
        if (str_starts_with($phone, '0')) {
            $phone = substr($phone, 1);
        }

        return $phone;
    }

    /**
     * Map Airtel API transaction status to standard application statuses
     */
    private function mapAirtelStatus(string $status): string
    {
        $status = strtoupper($status);
        switch ($status) {
            case 'TS':
                return 'successful';
            case 'TF':
            case 'TA':
                return 'failed';
            case 'TIP':
            default:
                return 'pending';
        }
    }

    /**
     * Send HTTP request using native cURL
     */
    private function sendRequest(string $method, string $path, array $headers = [], ?array $body = null): array
    {
        if (!function_exists('curl_init')) {
            throw new Exception("cURL extension is not enabled on this PHP server.");
        }

        $url = AIRTEL_MONEY_BASE_URL . $path;
        $ch = curl_init($url);

        $formattedHeaders = [];
        foreach ($headers as $key => $val) {
            $formattedHeaders[] = "$key: $val";
        }

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);

        // Bypass SSL certificate verification in development mode (e.g. Windows local environments)
        if (defined('APP_ENV') && APP_ENV === 'development') {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        }

        if ($body !== null) {
            $jsonBody = json_encode($body);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
            $formattedHeaders[] = 'Content-Length: ' . strlen($jsonBody);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $formattedHeaders);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        curl_close($ch);

        if ($response === false) {
            throw new Exception("cURL Error: " . $error);
        }

        $decoded = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("Invalid JSON response from Airtel (HTTP $httpCode): " . $response);
        }

        return [
            'code' => $httpCode,
            'body' => $decoded
        ];
    }

    /**
     * Get Airtel OAuth token
     */
    private function getAccessToken(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        // If credentials are placeholders, trigger mock mode immediately in development
        if (AIRTEL_MONEY_CLIENT_ID === 'your_airtel_client_id' || AIRTEL_MONEY_CLIENT_ID === 'YOUR_AIRTEL_CLIENT_ID') {
            if (defined('APP_ENV') && APP_ENV === 'development') {
                $this->isMockMode = true;
                $this->accessToken = 'mock-development-token';
                return $this->accessToken;
            }
        }

        try {
            $res = $this->sendRequest(
                'POST',
                '/auth/oauth2/token',
                [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json'
                ],
                [
                    'client_id' => AIRTEL_MONEY_CLIENT_ID,
                    'client_secret' => AIRTEL_MONEY_CLIENT_SECRET,
                    'grant_type' => 'client_credentials'
                ]
            );

            if ($res['code'] !== 200 || !isset($res['body']['access_token'])) {
                $msg = $res['body']['error_description'] ?? $res['body']['message'] ?? 'Authentication failed';
                throw new Exception("Airtel Auth Error (HTTP {$res['code']}): " . $msg);
            }

            $this->accessToken = $res['body']['access_token'];
        } catch (Throwable $e) {
            // Fall back to Mock Mode in development if auth fails (e.g. sandbox keys expired or extension missing)
            if (defined('APP_ENV') && APP_ENV === 'development') {
                $this->isMockMode = true;
                $this->accessToken = 'mock-development-token';
                error_log("AirtelMoneyProvider: Auth failed. Falling back to MOCK mode. Reason: " . $e->getMessage());
            } else {
                throw $e;
            }
        }

        return $this->accessToken;
    }

    /**
     * Default Airtel headers
     */
    private function headers(): array
    {
        return [
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
            'X-Country'     => 'ZM',
            'X-Currency'    => 'ZMW',
            'Authorization' => 'Bearer ' . $this->getAccessToken()
        ];
    }

    /**
     * Customer pays
     */
    public function initiateCharge(
        string $txRef,
        float $amount,
        string $customerPhone
    ): array {
        $customerPhone = $this->formatPhoneNumber($customerPhone);

        // Retrieve access token which sets $this->isMockMode if auth fails
        $token = $this->getAccessToken();

        if ($this->isMockMode) {
            return [
                'status'       => 'pending',
                'reference'    => $txRef,
                'redirect_url' => null,
                'message'      => '[MOCK MODE] Airtel Money mock charge initiated successfully.'
            ];
        }

        $payload = [
            "reference" => $txRef,
            "subscriber" => [
                "country"  => "ZM",
                "currency" => "ZMW",
                "msisdn"   => $customerPhone
            ],
            "transaction" => [
                "amount"   => (string)$amount,
                "country"  => "ZM",
                "currency" => "ZMW",
                "id"       => $txRef
            ]
        ];

        $isLive = (defined('APP_ENV') && APP_ENV === 'production') && !str_contains(AIRTEL_MONEY_BASE_URL, 'sandbox');
        $endpoint = $isLive ? '/merchant/v1/payments/' : '/simulate/merchant/v1/payments/';

        try {
            $res = $this->sendRequest(
                'POST',
                $endpoint,
                $this->headers(),
                $payload
            );

            // If 404 on simulate endpoint or vice versa, attempt fallback endpoint
            if (($res['code'] ?? 0) === 404) {
                $fallbackEndpoint = ($endpoint === '/merchant/v1/payments/') ? '/simulate/merchant/v1/payments/' : '/merchant/v1/payments/';
                $res = $this->sendRequest('POST', $fallbackEndpoint, $this->headers(), $payload);
            }

            $body = $res['body'];
            $success = $body['status']['success'] ?? false;
            $status = $body['data']['transaction']['status'] ?? '';

            if (!$success) {
                return [
                    'status'       => 'failed',
                    'reference'    => $txRef,
                    'redirect_url' => null,
                    'message'      => $body['status']['message'] ?? 'Airtel Money API error'
                ];
            }

            return [
                'status'       => $this->mapAirtelStatus($status),
                'reference'    => $txRef,
                'redirect_url' => null
            ];

        } catch (Throwable $e) {
            return [
                'status'       => 'failed',
                'reference'    => $txRef,
                'redirect_url' => null,
                'message'      => $e->getMessage()
            ];
        }
    }

    /**
     * Verify payment
     */
    public function verifyTransaction(
        string $reference
    ): array {
        // Retrieve access token which sets $this->isMockMode if auth fails
        $token = $this->getAccessToken();

        if ($this->isMockMode) {
            return [
                'status'   => 'successful',
                'amount'   => 0.0,
                'currency' => 'ZMW',
                'message'  => '[MOCK MODE] Airtel Money mock payment verified.'
            ];
        }

        $isLive = (defined('APP_ENV') && APP_ENV === 'production') && !str_contains(AIRTEL_MONEY_BASE_URL, 'sandbox');
        $endpoint = $isLive ? "/standard/v1/payments/$reference" : "/simulate/standard/v1/payments/$reference";

        try {
            $res = $this->sendRequest(
                'GET',
                $endpoint,
                $this->headers()
            );

            // If 404 on simulate endpoint or vice versa, attempt fallback endpoint
            if (($res['code'] ?? 0) === 404) {
                $fallbackEndpoint = ($endpoint === "/standard/v1/payments/$reference")
                    ? "/simulate/standard/v1/payments/$reference"
                    : "/standard/v1/payments/$reference";
                $res = $this->sendRequest('GET', $fallbackEndpoint, $this->headers());
            }

            $body = $res['body'];
            $success = $body['status']['success'] ?? false;
            $status = $body['data']['transaction']['status'] ?? '';

            if (!$success) {
                return [
                    'status'   => 'failed',
                    'amount'   => 0.0,
                    'currency' => 'ZMW',
                    'message'  => $body['status']['message'] ?? 'Airtel Money API error'
                ];
            }

            return [
                'status'   => $this->mapAirtelStatus($status),
                'amount'   => (float)($body['data']['transaction']['amount'] ?? 0),
                'currency' => $body['data']['transaction']['currency'] ?? 'ZMW'
            ];

        } catch (Throwable $e) {
            return [
                'status'   => 'failed',
                'amount'   => 0.0,
                'currency' => 'ZMW',
                'message'  => $e->getMessage()
            ];
        }
    }

    /**
     * Vendor payout
     */
    public function payoutVendor(
        string $vendorAccountRef,
        float $amount
    ): array {
        return [
            'status'  => 'not_implemented',
            'message' => 'Airtel Disbursement API required'
        ];
    }
}