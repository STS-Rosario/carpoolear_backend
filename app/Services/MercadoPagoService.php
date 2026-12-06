<?php

namespace STS\Services;

use Illuminate\Support\Facades\Http;
use MercadoPago\Client\Common\RequestOptions;
use MercadoPago\Client\Order\OrderClient;
use MercadoPago\Client\Payment\PaymentClient;
use MercadoPago\Client\PreApproval\PreApprovalClient;
use MercadoPago\Client\PreApprovalPlan\PreApprovalPlanClient;
use MercadoPago\Client\Preference\PreferenceClient;
use MercadoPago\Exceptions\MPApiException;
use MercadoPago\MercadoPagoConfig;
use STS\Models\Campaign;
use STS\Models\DonationPayment;
use STS\Models\DonationSubscription;
use STS\Models\DonationTier;

class MercadoPagoService
{
    private const MANUAL_VALIDATION_ITEM_TITLE = 'Validación manual de identidad Carpoolear';

    private const PURPOSE_STORE_EXTERNAL_ID = 'CARPOOLEAR';

    private const PURPOSE_STORE_NAME = 'Carpoolear';

    private const UN_LITRO_POS_EXTERNAL_ID = 'carpoolearunlitropos1';

    private const UN_LITRO_POS_NAME = 'Un litro para Carpoolear';

    private const DONATION_POS_EXTERNAL_ID = 'carpooleardonacionpos1';

    private const DONATION_POS_NAME = 'Donación a Carpoolear';

    private $accessToken;

    private $client;

    private $orderClient;

    public function __construct()
    {
        $this->accessToken = config('services.mercadopago.access_token');
        if (! empty($this->accessToken)) {
            MercadoPagoConfig::setAccessToken($this->accessToken);
            $this->client = new PreferenceClient;
        }
    }

    private function ensureConfigured(): void
    {
        if (empty($this->accessToken)) {
            throw new \Exception('MercadoPago access token is not configured');
        }
        MercadoPagoConfig::setAccessToken($this->accessToken);
        $this->client = new PreferenceClient;
        $this->ensureOrderClient();
    }

    private function ensureOrderClient(): void
    {
        if ($this->orderClient === null) {
            $this->orderClient = new OrderClient;
        }
    }

    /**
     * Create a payment preference with the given data
     */
    public function createPaymentPreference(array $preferenceData)
    {
        $this->ensureConfigured();
        try {
            $requestOptions = new RequestOptions;
            $requestOptions->setAccessToken($this->accessToken);

            $preference = $this->client->create($preferenceData, $requestOptions);

            return $preference;
        } catch (MPApiException $e) {
            \Log::error('MercadoPago API Error:', [
                'message' => $e->getMessage(),
                'status' => $e->getApiResponse()->getStatusCode(),
                'response' => $e->getApiResponse()->getContent(),
            ]);
            throw $e;
        }
    }

    /**
     * Create a payment preference specifically for trip sellado
     */
    public function createPaymentPreferenceForSellado($trip, $amountInCents = null)
    {
        if (! isset($amountInCents)) {
            $amountInCents = config('carpoolear.module_trip_creation_payment_amount_cents');
        }

        $baseUrl = rtrim(config('carpoolear.frontend_url'), '/');
        if ($baseUrl === '') {
            throw new \InvalidArgumentException('carpoolear.frontend_url must be set for MercadoPago sellado (auto_return requires valid back_urls.success)');
        }
        $tripUrl = $baseUrl.'/app/trips/'.$trip->id;
        $paidTripUrl = $tripUrl.'?sellado_paid=1';
        $selladoUrls = [
            'success' => $paidTripUrl,
            'failure' => $tripUrl,
            'pending' => $paidTripUrl,
        ];
        $preferenceData = [
            'items' => [
                [
                    'title' => 'Un litro para Carpoolear',
                    'quantity' => 1,
                    'unit_price' => floatval($amountInCents) / 100,
                    'currency_id' => 'ARS',
                ],
            ],
            'back_urls' => $selladoUrls,
            'auto_return' => 'approved',
            'external_reference' => $this->createHashedExternalReferenceForSellado((int) $trip->id),
        ];
        $backendUrl = rtrim((string) config('app.url'), '/');
        if ($backendUrl !== '') {
            $preferenceData['notification_url'] = $backendUrl.'/webhooks/mercadopago?source_news=webhooks';
        }

        return $this->createPaymentPreference($preferenceData);
    }

    /**
     * Create a payment preference for campaign donations
     */
    public function createPaymentPreferenceForCampaignDonation(int $campaignId, int $amountInCents, ?int $userId = null, ?int $rewardId = null, ?int $donationId = null)
    {
        $campaign = Campaign::findOrFail($campaignId);

        $baseUrl = rtrim(config('app.url'), '/');
        if ($baseUrl === '') {
            throw new \InvalidArgumentException('APP_URL must be set for MercadoPago campaign donations (auto_return requires valid back_urls.success)');
        }
        $campaignUrls = [
            'success' => $baseUrl."/campaigns/{$campaign->slug}?result=success",
            'failure' => $baseUrl."/campaigns/{$campaign->slug}?result=failed",
            'pending' => $baseUrl."/campaigns/{$campaign->slug}?result=pending",
        ];
        $preferenceData = [
            'items' => [
                [
                    'title' => 'Donación para Carpoolear: '.$campaign->title,
                    'quantity' => 1,
                    'unit_price' => floatval($amountInCents) / 100,
                    'currency_id' => 'ARS',
                ],
            ],
            'back_urls' => $campaignUrls,
            'auto_return' => 'approved',
            'external_reference' => $this->createHashedExternalReferenceForCampaignDonation(
                $campaign->id,
                $campaign->payment_slug,
                $rewardId ?? 0,
                $userId ?? 'Anonymous',
                $donationId ?? 0
            ),
        ];

        return $this->createPaymentPreference($preferenceData);
    }

    /**
     * Build a hashed external reference from a plain reference string (encoding + salting).
     * Format: {hash}:{base64_encoded_data}. Used by campaign donations and sellado de viaje.
     */
    private function buildHashedReference(string $referenceString): string
    {
        $salt = config('services.mercadopago.reference_salt', 'carpoolear_2024_secure_salt');
        $hash = hash('sha256', $referenceString.$salt);
        $encodedData = base64_encode($referenceString);

        return $hash.':'.$encodedData;
    }

    /**
     * Create a hashed external reference for campaign donations.
     * Decoded format: "Donación Campaña ID: {id}; Slug: {slug}; Reward ID: {id}; User ID: {id}; Donation ID: {id}"
     */
    private function createHashedExternalReferenceForCampaignDonation(int $campaignId, string $slug, int $rewardId, $userId, int $donationId): string
    {
        $referenceString = sprintf(
            'Donación Campaña ID: %d; Slug: %s; Reward ID: %d; User ID: %s; Donation ID: %d',
            $campaignId,
            $slug,
            $rewardId,
            $userId,
            $donationId
        );

        return $this->buildHashedReference($referenceString);
    }

    /**
     * Create a hashed external reference for sellado de viaje.
     * Decoded format: "Sellado de Viaje ID: {tripId}" (same as legacy plain format for webhook compatibility).
     */
    private function createHashedExternalReferenceForSellado(int $tripId): string
    {
        $referenceString = 'Sellado de Viaje ID: '.$tripId;

        return $this->buildHashedReference($referenceString);
    }

    /**
     * Create a payment preference for manual identity validation.
     *
     * @param  int  $requestId  ManualIdentityValidation id
     * @param  int|null  $amountInCents  Override from config if null
     * @param  string|null  $successRedirectUrl  Optional override for success URL (default: backend manual-validation-success)
     */
    public function createPaymentPreferenceForManualValidation(int $requestId, ?int $amountInCents = null, ?string $successRedirectUrl = null): \MercadoPago\Resources\Preference
    {
        if ($amountInCents === null) {
            $amountInCents = config('carpoolear.manual_identity_validation_cost_cents', 0);
        }
        if ($amountInCents <= 0) {
            throw new \InvalidArgumentException('Manual identity validation cost must be positive');
        }

        $baseUrl = rtrim(config('app.url'), '/');
        $successPath = $baseUrl.'/api/mercadopago/manual-validation-success?request_id='.$requestId;
        $failurePath = $baseUrl.'/api/mercadopago/manual-validation-success?request_id='.$requestId.'&result=failure';
        $pendingPath = $baseUrl.'/api/mercadopago/manual-validation-success?request_id='.$requestId.'&result=pending';
        if ($successRedirectUrl !== null) {
            $successPath = $successRedirectUrl;
        }

        $urls = [
            'success' => $successPath,
            'failure' => $failurePath,
            'pending' => $pendingPath,
        ];

        $preferenceData = [
            'items' => [
                [
                    'title' => self::MANUAL_VALIDATION_ITEM_TITLE,
                    'quantity' => 1,
                    'unit_price' => floatval($amountInCents) / 100,
                    'currency_id' => 'ARS',
                ],
            ],
            'back_urls' => $urls,
            'auto_return' => 'approved',
            'external_reference' => 'manual_validation:'.$requestId,
        ];

        return $this->createPaymentPreference($preferenceData);
    }

    /**
     * Create a Mercado Pago QR order for manual identity validation.
     * Returns qr_data (string to display as QR), order_id, and payment_id.
     * Requires config carpoolear.qr_payment_pos_external_id (POS identifier from MP).
     *
     * Request we make:
     *   POST https://api.mercadopago.com/v1/orders
     *   Headers: Authorization: Bearer {token}, X-Idempotency-Key: {unique}, Content-Type: application/json
     *   Body: type=qr, total_amount, external_reference, config.qr.external_pos_id, config.qr.mode=dynamic,
     *         transactions.payments[].amount, items[], expiration_time (PT15M).
     *
     * Official docs:
     *   Create order (QR): https://www.mercadopago.com.ar/developers/en/reference/in-person-payments/qr-code/orders/create-order/post
     *   Search POS:        https://www.mercadopago.com.ar/developers/en/reference/pos/_pos/get
     *   Stores and POS:    https://www.mercadopago.com.ar/developers/en/docs/qr-code/stores-pos/stores-and-pos
     *
     * @param  int  $requestId  ManualIdentityValidation id
     * @param  int|null  $amountInCents  Override from config if null
     * @return array{request_id: int, order_id: string, qr_data: string, payment_id: string|null}
     */
    public function createQrOrderForManualValidation(int $requestId, ?int $amountInCents = null): array
    {
        if ($amountInCents === null) {
            $amountInCents = config('carpoolear.manual_identity_validation_cost_cents', 0);
        }
        if ($amountInCents <= 0) {
            throw new \InvalidArgumentException('Manual identity validation cost must be positive');
        }

        $order = $this->createQrOrder(
            $amountInCents,
            'manual_validation_'.$requestId,
            self::MANUAL_VALIDATION_ITEM_TITLE,
            'manual_qr_'.$requestId.'_'.uniqid('', true),
        );

        return [
            'request_id' => $requestId,
            'order_id' => $order['order_id'],
            'qr_data' => $order['qr_data'],
            'payment_id' => $order['mp_payment_id'],
        ];
    }

    /**
     * Create a Mercado Pago QR order for Un litro (sellado) on a trip.
     *
     * @return array{trip_id: int, order_id: string, qr_data: string, payment_id: string|null}
     */
    public function createQrOrderForSellado($trip, ?int $amountInCents = null): array
    {
        if ($amountInCents === null) {
            $amountInCents = (int) config('carpoolear.module_trip_creation_payment_amount_cents');
        }

        $order = $this->createQrOrder(
            $amountInCents,
            'trip_sellado_'.$trip->id,
            self::UN_LITRO_POS_NAME,
            'sellado_qr_'.$trip->id.'_'.uniqid('', true),
            self::UN_LITRO_POS_EXTERNAL_ID,
            self::UN_LITRO_POS_NAME,
        );

        return [
            'trip_id' => (int) $trip->id,
            'order_id' => $order['order_id'],
            'qr_data' => $order['qr_data'],
            'payment_id' => $order['mp_payment_id'],
        ];
    }

    /**
     * Create a Mercado Pago QR order for a one-time platform donation.
     *
     * @return array{payment_id: int, order_id: string, qr_data: string}
     */
    public function createQrOrderForPlatformDonation(DonationPayment $payment): array
    {
        $order = $this->createQrOrder(
            (int) $payment->amount_cents,
            'donation_once_'.$payment->id,
            self::DONATION_POS_NAME,
            'donation_qr_'.$payment->id.'_'.uniqid('', true),
            self::DONATION_POS_EXTERNAL_ID,
            self::DONATION_POS_NAME,
        );

        return [
            'payment_id' => (int) $payment->id,
            'order_id' => $order['order_id'],
            'qr_data' => $order['qr_data'],
        ];
    }

    private function ensurePurposeCashRegister(string $accessToken, string $posExternalId, string $posName): void
    {
        $existing = Http::withToken($accessToken)
            ->acceptJson()
            ->get('https://api.mercadopago.com/pos', ['external_id' => $posExternalId]);
        if (! $existing->successful()) {
            throw new \RuntimeException('Mercado Pago cash register lookup failed: '.$existing->body());
        }
        $results = $existing->json('results');
        if (is_array($results) && $results !== []) {
            return;
        }

        $storeId = $this->ensureCarpoolearStore($accessToken);
        $created = Http::withToken($accessToken)
            ->acceptJson()
            ->withHeaders(['X-Idempotency-Key' => 'qr-pos-'.$posExternalId])
            ->post('https://api.mercadopago.com/v2/pos', [
                'name' => $posName,
                'store_id' => $storeId,
                'external_id' => $posExternalId,
            ]);
        if (! $created->successful()) {
            throw new \RuntimeException('Mercado Pago cash register creation failed: '.$created->body());
        }
    }

    private function ensureCarpoolearStore(string $accessToken): string
    {
        $user = Http::withToken($accessToken)->acceptJson()->get('https://api.mercadopago.com/users/me');
        if (! $user->successful() || ! $user->json('id')) {
            throw new \RuntimeException('Mercado Pago user lookup failed: '.$user->body());
        }
        $userId = $user->json('id');

        $search = Http::withToken($accessToken)->acceptJson()->get(
            'https://api.mercadopago.com/users/'.$userId.'/stores/search',
            ['external_id' => self::PURPOSE_STORE_EXTERNAL_ID]
        );
        if (! $search->successful()) {
            throw new \RuntimeException('Mercado Pago store lookup failed: '.$search->body());
        }
        $stores = $search->json('results');
        if (is_array($stores) && $stores !== []) {
            return (string) $stores[0]['id'];
        }

        $manualExternalId = (string) config('carpoolear.qr_payment_pos_external_id', '');
        $manual = Http::withToken($accessToken)->acceptJson()->get('https://api.mercadopago.com/pos', [
            'external_id' => $manualExternalId,
        ]);
        $manualPos = is_array($manual->json('results')) ? ($manual->json('results')[0] ?? null) : null;
        if (! is_array($manualPos) || empty($manualPos['store_id'])) {
            throw new \RuntimeException('Mercado Pago manual validation store could not be copied.');
        }

        $store = Http::withToken($accessToken)->acceptJson()->get(
            'https://api.mercadopago.com/users/'.$userId.'/stores/'.$manualPos['store_id']
        );
        $location = $store->json('location');
        if (! is_array($location)) {
            throw new \RuntimeException('Mercado Pago manual validation store has no location.');
        }

        $created = Http::withToken($accessToken)->acceptJson()->post(
            'https://api.mercadopago.com/users/'.$userId.'/stores',
            [
                'name' => self::PURPOSE_STORE_NAME,
                'external_id' => self::PURPOSE_STORE_EXTERNAL_ID,
                'location' => [
                    'street_number' => (string) ($location['street_number'] ?? ''),
                    'street_name' => (string) ($location['street_name'] ?? ''),
                    'city_name' => (string) ($location['city_name'] ?? ''),
                    'state_name' => (string) ($location['state_name'] ?? ''),
                    'latitude' => $location['latitude'] ?? null,
                    'longitude' => $location['longitude'] ?? null,
                ],
            ]
        );
        if (! $created->successful() || ! $created->json('id')) {
            throw new \RuntimeException('Mercado Pago store creation failed: '.$created->body());
        }

        return (string) $created->json('id');
    }

    /**
     * @return array{order_id: string, qr_data: string, mp_payment_id: string|null}
     */
    private function createQrOrder(
        int $amountInCents,
        string $externalReference,
        string $description,
        string $idempotencyKey,
        ?string $posExternalId = null,
        ?string $posName = null
    ): array {
        $qrAccessToken = config('services.mercadopago.qr_payment_access_token', '');
        if ($qrAccessToken === '' || $qrAccessToken === null) {
            throw new \InvalidArgumentException('Mercado Pago QR payment access token is not configured (MERCADO_PAGO_QR_PAYMENT_ACCESS_TOKEN)');
        }
        if ($amountInCents < 1500) {
            throw new \InvalidArgumentException(
                'Mercado Pago QR orders require amount >= 15.00. Got '.($amountInCents / 100).'.'
            );
        }
        if ($posExternalId === null) {
            $posExternalId = config('carpoolear.qr_payment_pos_external_id', '');
        } else {
            $this->ensurePurposeCashRegister($qrAccessToken, $posExternalId, (string) $posName);
        }
        if ($posExternalId === '' || $posExternalId === null) {
            throw new \InvalidArgumentException('QR POS external_id is not configured');
        }

        $amount = number_format(floatval($amountInCents) / 100, 2, '.', '');

        $orderPayload = [
            'type' => 'qr',
            'total_amount' => $amount,
            'description' => $description,
            'external_reference' => $externalReference,
            'expiration_time' => 'PT15M',
            'config' => [
                'qr' => [
                    'external_pos_id' => $posExternalId,
                    'mode' => 'dynamic',
                ],
            ],
            'transactions' => [
                'payments' => [
                    ['amount' => $amount],
                ],
            ],
            'items' => [
                [
                    'title' => $description,
                    'unit_price' => $amount,
                    'quantity' => 1,
                    'unit_measure' => 'unit',
                ],
            ],
        ];

        $requestOptions = new RequestOptions;
        $requestOptions->setAccessToken($qrAccessToken);
        $requestOptions->setCustomHeaders([
            'x-idempotency-key' => $idempotencyKey,
        ]);

        $this->ensureOrderClient();

        try {
            $order = $this->orderClient->create($orderPayload, $requestOptions);
        } catch (MPApiException $e) {
            \Log::error('MercadoPago QR Order API Error:', [
                'message' => $e->getMessage(),
                'status' => $e->getApiResponse()->getStatusCode(),
                'response' => $e->getApiResponse()->getContent(),
                'request_payload' => $orderPayload,
                'config_qr_external_pos_id' => $posExternalId,
            ]);
            throw $e;
        }

        $mpPaymentId = null;
        if (is_object($order->transactions) && isset($order->transactions->payments) && is_array($order->transactions->payments)) {
            $first = $order->transactions->payments[0] ?? null;
            if ($first && isset($first->id)) {
                $mpPaymentId = $first->id;
            }
        }

        $qrData = '';
        $responseContent = $order->getResponse()->getContent();
        if ($responseContent !== null && $responseContent !== '') {
            $decoded = is_array($responseContent)
                ? $responseContent
                : json_decode($responseContent, true);
            if (is_array($decoded) && isset($decoded['type_response']['qr_data'])) {
                $qrData = (string) $decoded['type_response']['qr_data'];
            }
        }

        return [
            'order_id' => $order->id ?? '',
            'qr_data' => $qrData,
            'mp_payment_id' => $mpPaymentId,
        ];
    }

    /**
     * Create a payment preference for platform donations (one-time).
     */
    public function createPaymentPreferenceForPlatformDonation(DonationPayment $payment): \MercadoPago\Resources\Preference
    {
        $payment->loadMissing('tier');
        $tierSlug = $payment->tier?->slug ?? 'unknown';

        $baseUrl = rtrim(config('carpoolear.frontend_url'), '/');
        if ($baseUrl === '') {
            throw new \InvalidArgumentException('carpoolear.frontend_url must be set for platform donation checkout');
        }

        $donationUrls = [
            'success' => $baseUrl.'/trips?donation=success',
            'failure' => $baseUrl.'/trips?donation=failed',
            'pending' => $baseUrl.'/trips?donation=pending',
        ];

        $preferenceData = [
            'items' => [
                [
                    'title' => 'Donación a Carpoolear',
                    'quantity' => 1,
                    'unit_price' => floatval($payment->amount_cents) / 100,
                    'currency_id' => 'ARS',
                ],
            ],
            'back_urls' => $donationUrls,
            'auto_return' => 'approved',
            'external_reference' => $this->createHashedExternalReferenceForPlatformDonation(
                $payment->id,
                'once',
                $payment->user_id ?? 'Anonymous',
                $tierSlug
            ),
        ];

        return $this->createPaymentPreference($preferenceData);
    }

    public function clubCarpoolearWelcomeReturnUrl(string $result = 'success'): string
    {
        $baseUrl = rtrim((string) config('carpoolear.frontend_url'), '/');
        if ($baseUrl === '') {
            throw new \InvalidArgumentException('carpoolear.frontend_url must be set for Club Carpoolear welcome return URL');
        }

        $normalizedResult = match ($result) {
            'success', 'failed', 'pending' => $result,
            default => 'success',
        };

        return $baseUrl.'/app/club-carpoolear/welcome?result='.$normalizedResult;
    }

    /**
     * Payload for Mercado Pago preapproval plan creation.
     *
     * @return array<string, mixed>
     */
    public function buildPreapprovalPlanRequest(DonationTier $tier): array
    {
        $amount = floatval($tier->amount_cents) / 100;
        $baseUrl = rtrim((string) config('app.url'), '/');

        return [
            'reason' => 'Donación mensual Carpoolear - '.$tier->slug,
            'auto_recurring' => [
                'frequency' => 1,
                'frequency_type' => 'months',
                'transaction_amount' => $amount,
                'currency_id' => 'ARS',
            ],
            'back_url' => $this->clubCarpoolearWelcomeReturnUrl('success'),
            'notification_url' => $baseUrl.'/webhooks/mercadopago?source_news=webhooks',
        ];
    }

    /**
     * Create a Mercado Pago preapproval plan for a donation tier.
     */
    public function createPreapprovalPlan(DonationTier $tier): \MercadoPago\Resources\PreApprovalPlan
    {
        $this->ensureConfigured();

        $client = new PreApprovalPlanClient;
        $requestOptions = new RequestOptions;
        $requestOptions->setAccessToken($this->accessToken);

        return $client->create($this->buildPreapprovalPlanRequest($tier), $requestOptions);
    }

    /**
     * Build hosted checkout URL for a tier's shared Mercado Pago preapproval plan.
     *
     * All users on the same tier (cafe, beer, food) share one plan id on donation_tiers.
     * Each user gets their own MP preapproval after checkout; do not append external_reference
     * here — Mercado Pago rejects long hashed references on this URL (404 checkout page).
     */
    public function createPreapprovalCheckoutUrl(DonationSubscription $subscription): string
    {
        $subscription->loadMissing('tier');
        $planId = $subscription->mp_preapproval_plan_id ?? $subscription->tier?->mp_preapproval_plan_id;

        if (empty($planId)) {
            throw new \InvalidArgumentException('Mercado Pago preapproval plan ID is not configured for this tier');
        }

        if (empty($subscription->external_reference)) {
            $tierSlug = $subscription->tier?->slug ?? 'unknown';
            $subscription->external_reference = $this->createHashedExternalReferenceForPlatformDonation(
                $subscription->id,
                'monthly',
                $subscription->user_id ?? 'Anonymous',
                $tierSlug
            );
            $subscription->save();
        }

        return 'https://www.mercadopago.com.ar/subscriptions/checkout?'
            .http_build_query(['preapproval_plan_id' => $planId]);
    }

    /**
     * Update the recurring amount on an existing preapproval subscription.
     */
    public function updatePreapprovalAmount(string $mpPreapprovalId, int $amountCents): \MercadoPago\Resources\PreApproval
    {
        $this->ensureConfigured();

        $client = new PreApprovalClient;
        $requestOptions = new RequestOptions;
        $requestOptions->setAccessToken($this->accessToken);

        return $client->update($mpPreapprovalId, [
            'auto_recurring' => [
                'transaction_amount' => floatval($amountCents) / 100,
                'currency_id' => 'ARS',
            ],
        ], $requestOptions);
    }

    /**
     * @param  array<string, string|int>  $query
     * @return list<array<string, mixed>>
     */
    public function searchAuthorizedPayments(array $query): array
    {
        $this->ensureConfigured();

        try {
            $response = Http::withToken($this->accessToken)
                ->acceptJson()
                ->get('https://api.mercadopago.com/authorized_payments/search', $query);

            if (! $response->successful()) {
                \Log::error('MercadoPago searchAuthorizedPayments error', [
                    'query' => $query,
                    'status' => $response->status(),
                    'response' => $response->body(),
                ]);

                return [];
            }

            $results = $response->json('results');

            return is_array($results) ? array_values(array_filter($results, 'is_array')) : [];
        } catch (\Throwable $e) {
            \Log::error('MercadoPago searchAuthorizedPayments error', [
                'query' => $query,
                'message' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getAuthorizedPayment(string $id): ?array
    {
        $this->ensureConfigured();

        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $direct = $this->fetchAuthorizedPaymentDirect($id);
            if ($direct !== null) {
                return $direct;
            }

            $fromSearch = $this->fetchAuthorizedPaymentFromSearchById($id);
            if ($fromSearch !== null) {
                return $fromSearch;
            }

            if ($attempt < $maxAttempts) {
                $this->pauseForAuthorizedPaymentConsistency();
            }
        }

        \Log::error('MercadoPago getAuthorizedPayment not found after retries', ['id' => $id]);

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchAuthorizedPaymentDirect(string $id): ?array
    {
        try {
            $response = Http::withToken($this->accessToken)
                ->acceptJson()
                ->get('https://api.mercadopago.com/authorized_payments/'.$id);

            if ($response->successful()) {
                $payload = $response->json();

                return is_array($payload) ? $payload : null;
            }

            if ($response->status() !== 404) {
                \Log::error('MercadoPago getAuthorizedPayment error', [
                    'id' => $id,
                    'status' => $response->status(),
                    'response' => $response->body(),
                ]);
            }

            return null;
        } catch (\Throwable $e) {
            \Log::error('MercadoPago getAuthorizedPayment error', [
                'id' => $id,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchAuthorizedPaymentFromSearchById(string $id): ?array
    {
        $results = $this->searchAuthorizedPayments(['id' => $id]);

        return $results[0] ?? null;
    }

    private function pauseForAuthorizedPaymentConsistency(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        sleep(1);
    }

    public function getPreapproval(string $id): ?array
    {
        $this->ensureConfigured();

        try {
            $client = new PreApprovalClient;
            $requestOptions = new RequestOptions;
            $requestOptions->setAccessToken($this->accessToken);
            $preapproval = $client->get($id, $requestOptions);
            $content = $preapproval->getResponse()?->getContent();

            return is_array($content) ? $content : json_decode((string) $content, true);
        } catch (MPApiException $e) {
            \Log::error('MercadoPago getPreapproval error', [
                'id' => $id,
                'message' => $e->getMessage(),
                'response' => $e->getApiResponse()->getContent(),
            ]);

            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPayment(string $id): ?array
    {
        $this->ensureConfigured();

        try {
            $client = new PaymentClient;
            $requestOptions = new RequestOptions;
            $requestOptions->setAccessToken($this->accessToken);
            $payment = $client->get($id, $requestOptions);
            $content = $payment->getResponse()?->getContent();

            return is_array($content) ? $content : json_decode((string) $content, true);
        } catch (MPApiException $e) {
            \Log::error('MercadoPago getPayment error', [
                'id' => $id,
                'message' => $e->getMessage(),
                'response' => $e->getApiResponse()->getContent(),
            ]);

            return null;
        }
    }

    /**
     * Decoded format: "Donación Plataforma ID: {id}; Tipo: {once|monthly}; User ID: {id}; Tier: {slug}"
     */
    public function createHashedExternalReferenceForPlatformDonation(int $recordId, string $type, $userId, string $tierSlug): string
    {
        $referenceString = sprintf(
            'Donación Plataforma ID: %d; Tipo: %s; User ID: %s; Tier: %s',
            $recordId,
            $type,
            $userId,
            $tierSlug
        );

        return $this->buildHashedReference($referenceString);
    }
}
