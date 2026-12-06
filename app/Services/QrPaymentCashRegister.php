<?php

namespace STS\Services;

use Illuminate\Support\Facades\Http;

class QrPaymentCashRegister
{
    public const STORE_EXTERNAL_ID = 'CARPOOLEAR';

    public const STORE_NAME = 'Carpoolear';

    public const UN_LITRO_POS_EXTERNAL_ID = 'carpoolearunlitropos1';

    public const UN_LITRO_POS_NAME = 'Un litro para Carpoolear';

    public const DONATION_POS_EXTERNAL_ID = 'carpooleardonacionpos1';

    public const DONATION_POS_NAME = 'Donación a Carpoolear';

    public function ensure(string $accessToken, string $posExternalId, string $posName): void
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

        $storeId = $this->ensureStore($accessToken);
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

    private function ensureStore(string $accessToken): string
    {
        $user = Http::withToken($accessToken)->acceptJson()->get('https://api.mercadopago.com/users/me');
        if (! $user->successful() || ! $user->json('id')) {
            throw new \RuntimeException('Mercado Pago user lookup failed: '.$user->body());
        }
        $userId = $user->json('id');

        $search = Http::withToken($accessToken)->acceptJson()->get(
            'https://api.mercadopago.com/users/'.$userId.'/stores/search',
            ['external_id' => self::STORE_EXTERNAL_ID]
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
                'name' => self::STORE_NAME,
                'external_id' => self::STORE_EXTERNAL_ID,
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
}
