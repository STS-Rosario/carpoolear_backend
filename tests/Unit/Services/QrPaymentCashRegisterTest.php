<?php

namespace Tests\Unit\Services;

use Illuminate\Support\Facades\Http;
use MercadoPago\Client\Common\RequestOptions;
use MercadoPago\Net\MPResponse;
use MercadoPago\Resources\Order;
use ReflectionProperty;
use STS\Models\DonationPayment;
use STS\Models\Trip;
use STS\Services\MercadoPagoService;
use Tests\TestCase;

class QrPaymentCashRegisterTest extends TestCase
{
    private const MANUAL_POS_EXTERNAL_ID = 'carpoolearmanualvalidationpos1';

    private const SELLADO_POS_EXTERNAL_ID = 'carpoolearunlitropos1';

    private const DONATION_POS_EXTERNAL_ID = 'carpooleardonacionpos1';

    public function test_sellado_qr_order_reuses_the_un_litro_cash_register(): void
    {
        $this->configureQr();
        Http::fake(function ($request) {
            if ($request->method() === 'GET' && str_contains($request->url(), 'external_id='.self::SELLADO_POS_EXTERNAL_ID)) {
                return Http::response([
                    'results' => [[
                        'id' => 20,
                        'name' => 'Un litro para Carpoolear',
                        'external_id' => self::SELLADO_POS_EXTERNAL_ID,
                        'store_id' => '900',
                    ]],
                ]);
            }

            return Http::response(['message' => 'unexpected '.$request->method().' '.$request->url()], 500);
        });

        $orderClient = $this->recordingOrderClient();
        $service = $this->serviceWithOrderClient($orderClient);
        $trip = Trip::factory()->make(['id' => 486373]);

        $service->createQrOrderForSellado($trip, 251500);

        $this->assertSame(self::SELLADO_POS_EXTERNAL_ID, $orderClient->payload['config']['qr']['external_pos_id']);
        $this->assertNotSame(self::MANUAL_POS_EXTERNAL_ID, $orderClient->payload['config']['qr']['external_pos_id']);
        $this->assertSame('Un litro para Carpoolear', $orderClient->payload['description']);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_sellado_qr_order_opens_an_un_litro_store_and_cash_register_when_missing(): void
    {
        $this->configureQr();
        $location = $this->manualStoreLocation();
        Http::fake(function ($request) use ($location) {
            $url = $request->url();
            if ($request->method() === 'GET' && str_contains($url, '/users/me')) {
                return Http::response(['id' => 2643297]);
            }
            if ($request->method() === 'GET' && str_contains($url, 'external_id='.self::SELLADO_POS_EXTERNAL_ID)) {
                return Http::response(['results' => []]);
            }
            if ($request->method() === 'GET' && str_contains($url, 'external_id='.self::MANUAL_POS_EXTERNAL_ID)) {
                return Http::response([
                    'results' => [[
                        'id' => 1,
                        'name' => 'Validación manual identidad',
                        'external_id' => self::MANUAL_POS_EXTERNAL_ID,
                        'store_id' => '555',
                    ]],
                ]);
            }
            if ($request->method() === 'GET' && str_contains($url, '/stores/search')) {
                return Http::response(['results' => []]);
            }
            if ($request->method() === 'GET' && str_contains($url, '/stores/555')) {
                return Http::response([
                    'id' => 555,
                    'name' => 'Carpoolear Validación Manual',
                    'external_id' => 'CARPOOLEAR_MANUAL_VALIDATION',
                    'location' => $location,
                ]);
            }
            if ($request->method() === 'POST' && str_contains($url, '/stores')) {
                return Http::response(['id' => 777, 'name' => 'Carpoolear', 'external_id' => 'CARPOOLEAR'], 201);
            }
            if ($request->method() === 'POST' && str_contains($url, '/pos')) {
                return Http::response([
                    'id' => 888,
                    'name' => 'Un litro para Carpoolear',
                    'external_id' => self::SELLADO_POS_EXTERNAL_ID,
                ], 201);
            }

            return Http::response(['message' => 'unexpected '.$request->method().' '.$url], 500);
        });

        $orderClient = $this->recordingOrderClient();
        $service = $this->serviceWithOrderClient($orderClient);

        $service->createQrOrderForSellado(Trip::factory()->make(['id' => 88]), 251500);

        $this->assertSame(self::SELLADO_POS_EXTERNAL_ID, $orderClient->payload['config']['qr']['external_pos_id']);

        $storePost = $this->recordedPostContaining('/stores');
        $this->assertSame('Carpoolear', $storePost['name']);
        $this->assertSame('CARPOOLEAR', $storePost['external_id']);
        $this->assertSame($location['city_name'], $storePost['location']['city_name']);
        $this->assertSame($location['latitude'], $storePost['location']['latitude']);
        $this->assertStringNotContainsString('Validación', $storePost['name']);

        $posPost = $this->recordedPostContaining('/pos');
        $this->assertSame('Un litro para Carpoolear', $posPost['name']);
        $this->assertSame(self::SELLADO_POS_EXTERNAL_ID, $posPost['external_id']);
        $this->assertSame('777', (string) $posPost['store_id']);
        $this->assertStringNotContainsString('Validación', $posPost['name']);
    }

    public function test_donation_qr_order_opens_a_donation_cash_register_instead_of_manual_validation(): void
    {
        $this->configureQr();
        Http::fake(function ($request) {
            $url = $request->url();
            if ($request->method() === 'GET' && str_contains($url, '/users/me')) {
                return Http::response(['id' => 2643297]);
            }
            if ($request->method() === 'GET' && str_contains($url, 'external_id='.self::DONATION_POS_EXTERNAL_ID)) {
                return Http::response(['results' => []]);
            }
            if ($request->method() === 'GET' && str_contains($url, '/stores/search')) {
                return Http::response([
                    'results' => [[
                        'id' => 777,
                        'name' => 'Carpoolear',
                        'external_id' => 'CARPOOLEAR',
                    ]],
                ]);
            }
            if ($request->method() === 'POST' && str_contains($url, '/pos')) {
                return Http::response([
                    'id' => 889,
                    'name' => 'Donación a Carpoolear',
                    'external_id' => self::DONATION_POS_EXTERNAL_ID,
                ], 201);
            }

            return Http::response(['message' => 'unexpected '.$request->method().' '.$url], 500);
        });

        $payment = new DonationPayment;
        $payment->id = 214;
        $payment->amount_cents = 500000;

        $orderClient = $this->recordingOrderClient();
        $service = $this->serviceWithOrderClient($orderClient);
        $service->createQrOrderForPlatformDonation($payment);

        $this->assertSame(self::DONATION_POS_EXTERNAL_ID, $orderClient->payload['config']['qr']['external_pos_id']);
        $this->assertSame('5000.00', $orderClient->payload['total_amount']);
        $this->assertSame('Donación a Carpoolear', $orderClient->payload['description']);

        $posPost = $this->recordedPostContaining('/pos');
        $this->assertSame('Donación a Carpoolear', $posPost['name']);
        $this->assertSame(self::DONATION_POS_EXTERNAL_ID, $posPost['external_id']);
        $this->assertSame('777', (string) $posPost['store_id']);
        $this->assertStringNotContainsString('Validación', $posPost['name']);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/stores'));
    }

    public function test_manual_validation_qr_order_stays_on_the_manual_validation_cash_register(): void
    {
        $this->configureQr();
        Http::fake(function ($request) {
            return Http::response(['message' => 'unexpected '.$request->method().' '.$request->url()], 500);
        });

        $orderClient = $this->recordingOrderClient();
        $service = $this->serviceWithOrderClient($orderClient);
        $service->createQrOrderForManualValidation(42, 750000);

        $this->assertSame(self::MANUAL_POS_EXTERNAL_ID, $orderClient->payload['config']['qr']['external_pos_id']);
        $this->assertSame('Validación manual de identidad Carpoolear', $orderClient->payload['description']);
        Http::assertNothingSent();
    }

    private function configureQr(): void
    {
        config([
            'services.mercadopago.qr_payment_access_token' => 'qr-token',
            'carpoolear.qr_payment_pos_external_id' => self::MANUAL_POS_EXTERNAL_ID,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function manualStoreLocation(): array
    {
        return [
            'street_number' => '123',
            'street_name' => 'Av. Example',
            'city_name' => 'Rosario',
            'state_name' => 'Santa Fe',
            'latitude' => -32.9442,
            'longitude' => -60.6505,
        ];
    }

    private function serviceWithOrderClient(object $orderClient): MercadoPagoService
    {
        $service = new MercadoPagoService;
        $orderClientRef = new ReflectionProperty(MercadoPagoService::class, 'orderClient');
        $orderClientRef->setAccessible(true);
        $orderClientRef->setValue($service, $orderClient);

        return $service;
    }

    private function recordingOrderClient(): object
    {
        return new class
        {
            public array $payload = [];

            public function create(array $request, ?RequestOptions $requestOptions = null): Order
            {
                $this->payload = $request;
                $order = new Order;
                $order->id = 'ORD-QR';
                $order->transactions = (object) ['payments' => [(object) ['id' => 'PAY-QR']]];
                $order->setResponse(new MPResponse(200, [
                    'type_response' => ['qr_data' => 'QR_DATA'],
                ]));

                return $order;
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function recordedPostContaining(string $fragment): array
    {
        foreach (Http::recorded() as [$request, $response]) {
            if ($request->method() === 'POST' && str_contains($request->url(), $fragment)) {
                return $request->data();
            }
        }

        $this->fail('No POST request contained '.$fragment);
    }
}
