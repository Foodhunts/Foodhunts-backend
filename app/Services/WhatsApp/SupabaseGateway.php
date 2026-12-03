<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Service-role access to Supabase. The bot never owns commerce data: it reads
 * the live catalogue and asks the existing payment path for a checkout link, so
 * pricing, the 6.5% adjustment and dispatch stay in one place.
 */
class SupabaseGateway implements CatalogGateway
{
    private function base(): string
    {
        return rtrim((string) config('whatsapp.supabase.url'), '/');
    }

    private function key(): string
    {
        return (string) config('whatsapp.supabase.service_key');
    }

    private function headers(): array
    {
        return ['apikey' => $this->key(), 'Authorization' => 'Bearer '.$this->key()];
    }

    private function rest(string $path, array $query = []): array
    {
        $response = Http::withHeaders($this->headers())->timeout(8)
            ->get($this->base().'/rest/v1/'.$path, $query);

        if ($response->failed()) {
            Log::warning('whatsapp.supabase_read_failed', ['path' => $path, 'status' => $response->status()]);

            return [];
        }

        return (array) $response->json();
    }

    private function rpc(string $name, array $args): array
    {
        $response = Http::withHeaders($this->headers())->timeout(10)
            ->post($this->base().'/rest/v1/rpc/'.$name, $args);

        if ($response->failed()) {
            Log::warning('whatsapp.rpc_failed', ['rpc' => $name, 'status' => $response->status()]);

            return [];
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    public function stores(): array
    {
        $rows = $this->rest('restaurants', [
            'select' => 'id,name,city',
            'kyc_status' => 'eq.approved',
            'is_active' => 'eq.true',
            'order' => 'name.asc',
            'limit' => 50,
        ]);

        return array_map(fn ($r) => [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
            'city' => $r['city'] ?? null,
        ], $rows);
    }

    public function menuItems(string $restaurantId): array
    {
        $rows = $this->rest('menu_items', [
            'select' => 'id,name,price,description',
            'restaurant_id' => 'eq.'.$restaurantId,
            'is_available' => 'eq.true',
            'order' => 'name.asc',
            'limit' => 30,
        ]);

        return array_map(fn ($r) => [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
            'price' => (float) $r['price'],
            'description' => $r['description'] ?? null,
        ], $rows);
    }

    public function linkedUser(string $waId): ?array
    {
        $rows = $this->rest('whatsapp_links', [
            'select' => 'user_id,verified_at',
            'wa_id' => 'eq.'.$waId,
            'limit' => 1,
        ]);

        if (empty($rows) || empty($rows[0]['verified_at'])) {
            return null;
        }

        return $this->customerFor((string) $rows[0]['user_id']);
    }

    public function customerFor(string $userId): ?array
    {
        $addresses = $this->rest('addresses', [
            'select' => 'id,is_default',
            'user_id' => 'eq.'.$userId,
            'archived_at' => 'is.null',
            'order' => 'is_default.desc',
            'limit' => 1,
        ]);

        return [
            'user_id' => $userId,
            'address_id' => $addresses[0]['id'] ?? null,
        ];
    }

    public function redeemCode(string $waId, string $code): array
    {
        $result = $this->rpc('redeem_whatsapp_link_code', [
            'p_wa_id' => $waId,
            'p_code' => $code,
        ]);

        if (($result['ok'] ?? false) !== true) {
            return ['ok' => false, 'remaining' => $result['remaining'] ?? null];
        }

        $userId = (string) ($result['user_id'] ?? '');

        return [
            'ok' => true,
            'user' => $this->customerFor($userId) ?? ['user_id' => $userId, 'address_id' => null],
        ];
    }

    public function quote(string $userId, string $restaurantId, array $items, string $addressId): ?array
    {
        $payload = [
            'user_id' => $userId,
            'restaurant_id' => $restaurantId,
            'address_id' => $addressId,
            'items' => array_map(fn ($i) => [
                'menu_item_id' => $i['menu_item_id'],
                'quantity' => (int) $i['quantity'],
            ], $items),
        ];

        try {
            $response = Http::withHeaders($this->headers())->timeout(15)
                ->post($this->base().'/functions/v1/whatsapp-quote', $payload);

            if ($response->failed()) {
                Log::warning('whatsapp.quote_failed', [
                    'status' => $response->status(),
                    'error' => $response->json('error.code'),
                ]);

                return null;
            }

            $quote = (array) $response->json('quote');
            $meta = (array) $response->json('meta');
            $quote['distance_km'] = $meta['distance_km'] ?? null;
            $quote['restaurant_name'] = $meta['restaurant_name'] ?? null;

            return $quote;
        } catch (\Throwable $e) {
            Log::warning('whatsapp.quote_threw', ['error' => $e->getMessage()]);

            return null;
        }
    }

    public function createPaymentLink(string $userId, string $restaurantId, array $items, string $addressId): ?string
    {
        $payload = [
            'user_id' => $userId,
            'restaurant_id' => $restaurantId,
            'delivery_address_id' => $addressId,
            'payment_method' => 'card',
            'channel' => 'whatsapp',
            'items' => array_map(fn ($i) => [
                'menu_item_id' => $i['menu_item_id'],
                'name' => $i['name'],
                'quantity' => $i['quantity'],
                'price' => $i['price'],
                'vendor_price' => $i['vendor_price'] ?? $i['price'],
            ], $items),
            'metadata' => ['source' => 'whatsapp'],
        ];

        try {
            $response = Http::withHeaders($this->headers())->timeout(20)
                ->post($this->base().'/functions/v1/init-payment', $payload);

            if ($response->failed()) {
                Log::warning('whatsapp.init_payment_failed', [
                    'status' => $response->status(),
                    'error' => $response->json('error'),
                ]);

                return null;
            }

            return $response->json('authorization_url') ?? $response->json('data.authorization_url');
        } catch (\Throwable $e) {
            Log::warning('whatsapp.init_payment_threw', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
