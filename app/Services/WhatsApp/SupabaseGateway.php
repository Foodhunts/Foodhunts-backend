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

    private function rest(string $path, array $query = []): array
    {
        $response = Http::withHeaders([
            'apikey' => $this->key(),
            'Authorization' => 'Bearer '.$this->key(),
        ])->timeout(8)->get($this->base().'/rest/v1/'.$path, $query);

        if ($response->failed()) {
            Log::warning('whatsapp.supabase_read_failed', ['path' => $path, 'status' => $response->status()]);

            return [];
        }

        return (array) $response->json();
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

    public function customerFor(string $waId): ?array
    {
        $phone = ltrim($waId, '+');

        $rows = $this->rest('users', [
            'select' => 'id,phone_number',
            'phone_number' => 'ilike.%'.$phone,
            'limit' => 1,
        ]);

        if (empty($rows)) {
            return null;
        }

        $userId = (string) $rows[0]['id'];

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
            'wallet_balance' => 0.0,
        ];
    }

    public function createPaymentLink(string $waId, string $restaurantId, array $items, string $addressId): ?string
    {
        $customer = $this->customerFor($waId);
        if (! $customer || ! $customer['user_id']) {
            return null;
        }

        $payload = [
            'user_id' => $customer['user_id'],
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
            'metadata' => ['source' => 'whatsapp', 'wa_id' => $waId],
        ];

        try {
            $response = Http::withHeaders([
                'apikey' => $this->key(),
                'Authorization' => 'Bearer '.$this->key(),
            ])->timeout(20)->post($this->base().'/functions/v1/init-payment', $payload);

            if ($response->failed()) {
                Log::warning('whatsapp.init_payment_failed', [
                    'status' => $response->status(),
                    'error' => $response->json('error'),
                ]);

                return null;
            }

            return $response->json('authorization_url')
                ?? $response->json('data.authorization_url')
                ?? null;
        } catch (\Throwable $e) {
            Log::warning('whatsapp.init_payment_threw', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
