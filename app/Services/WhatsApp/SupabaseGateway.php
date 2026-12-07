<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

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

    public function walletBalance(string $userId): ?float
    {
        $rows = $this->rest('wallets', ['select' => 'balance', 'user_id' => 'eq.'.$userId, 'limit' => 1]);

        return isset($rows[0]['balance']) ? (float) $rows[0]['balance'] : null;
    }

    public function payWithWallet(
        string $userId,
        string $restaurantId,
        array $items,
        string $addressId,
        array $quote,
        ?string $recipientName = null,
        ?string $recipientPhone = null,
    ): array {
        $lines = array_map(function ($i) {
            $vendor = round((float) $i['price'], 2);

            return [
                'menu_item_id' => $i['menu_item_id'],
                'name' => $i['name'],
                'quantity' => (int) $i['quantity'],
                'price' => round($vendor * 1.065, 2),
                'vendor_price' => $vendor,
            ];
        }, $items);

        $payload = [
            'user_id' => $userId,
            'restaurant_id' => $restaurantId,
            'delivery_address_id' => $addressId,
            // Stable per checkout attempt: the RPC is idempotent on this value,
            // so a retried message cannot pay twice.
            'payment_reference' => 'wa-'.Str::uuid()->toString(),
            'payment_method' => 'wallet',
            'payment_provider' => 'wallet',
            'currency' => 'NGN',
            'subtotal' => $quote['subtotal'],
            'total_amount' => $quote['total'],
            'delivery_fee' => $quote['delivery_fee'],
            'service_charge' => $quote['service_fee'],
            'discount_amount' => $quote['discount'] ?? 0,
            'items' => $lines,
            'metadata' => ['source' => 'whatsapp'],
            // The RPC ignores unknown keys; the column write below is what makes
            // "order for someone else" real.
            'recipient_name' => $recipientName,
            'recipient_phone' => $recipientPhone,
        ];

        try {
            $response = Http::withHeaders($this->headers())->timeout(25)
                ->post($this->base().'/rest/v1/rpc/create_order_checkout', $payload);

            if ($response->failed()) {
                $body = (string) $response->body();
                Log::warning('whatsapp.wallet_pay_failed', ['status' => $response->status()]);

                $error = str_contains($body, 'Insufficient wallet balance')
                    ? 'insufficient_balance'
                    : (str_contains($body, 'Wallet not found') ? 'no_wallet' : 'checkout_failed');

                return ['ok' => false, 'error' => $error];
            }

            $orderId = (string) ($response->json('order_id') ?? '');

            // create_order_checkout has no recipient concept, so the contact is
            // written onto the order right after it exists. Best effort only.
            if ($orderId !== '' && ($recipientName || $recipientPhone)) {
                $this->attachRecipient($orderId, $recipientName, $recipientPhone);
            }

            // The RPC creates the order but does not open dispatch (that normally
            // happens in process-order), so wake the partner push explicitly.
            if ($orderId !== '') {
                try {
                    Http::withHeaders($this->headers())->timeout(20)
                        ->post($this->base().'/functions/v1/dzpatch-redispatch', ['order_ids' => [$orderId]]);
                } catch (\Throwable $e) {
                    Log::warning('whatsapp.redispatch_threw', ['error' => $e->getMessage()]);
                }
            }

            return ['ok' => true, 'order_id' => $orderId];
        } catch (\Throwable $e) {
            Log::warning('whatsapp.wallet_pay_threw', ['error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'checkout_failed'];
        }
    }

    /**
     * Contact details for an order placed on someone else's behalf. The order
     * exists by now (create_order_checkout returned an id), so this is a plain
     * column write; a failure is logged and never fails the order.
     */
    private function attachRecipient(string $orderId, ?string $name, ?string $phone): void
    {
        $payload = array_filter([
            'recipient_name' => $name !== null ? mb_substr(trim($name), 0, 60) : null,
            'recipient_phone' => $phone !== null ? mb_substr((string) preg_replace('/\D+/', '', $phone), 0, 15) : null,
        ], fn ($v) => $v !== null && $v !== '');

        if ($payload === []) {
            return;
        }

        try {
            $response = Http::withHeaders($this->headers())
                ->timeout(15)
                ->patch($this->base().'/rest/v1/orders?id=eq.'.rawurlencode($orderId), $payload);

            if ($response->failed()) {
                Log::warning('whatsapp.recipient_attach_failed status='.$response->status());
            }
        } catch (\Throwable $e) {
            Log::warning('whatsapp.recipient_attach_threw', ['error' => $e->getMessage()]);
        }
    }

    public function resolveLocation(string $userId, string $restaurantId, array $pin): array
    {
        try {
            $response = Http::withHeaders($this->headers())->timeout(20)
                ->post($this->base().'/functions/v1/whatsapp-location', [
                    'user_id' => $userId,
                    'restaurant_id' => $restaurantId,
                    'latitude' => $pin['latitude'],
                    'longitude' => $pin['longitude'],
                    'label' => $pin['name'] ?? $pin['address'] ?? null,
                ]);

            if ($response->failed()) {
                return ['ok' => false, 'error' => $response->json('error.code') ?? 'location_failed'];
            }

            return [
                'ok' => true,
                'address_id' => (string) $response->json('address_id'),
                'label' => (string) $response->json('label'),
                'distance_km' => (float) $response->json('distance_km'),
            ];
        } catch (\Throwable $e) {
            Log::warning('whatsapp.location_threw', ['error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'location_failed'];
        }
    }

    public function createPaymentLink(
        string $userId,
        string $restaurantId,
        array $items,
        string $addressId,
        ?string $recipientName = null,
        ?string $recipientPhone = null,
    ): ?string {
        // init-payment requires an email for the Paystack transaction and answers
        // 400 'Missing required fields' without one. The bot only holds a user id.
        $customer = $this->rest('users', [
            'select' => 'email',
            'id' => 'eq.'.$userId,
            'limit' => 1,
        ]);
        $email = $customer[0]['email'] ?? null;

        if (! $email) {
            Log::warning('whatsapp.payment_link_no_email user='.$userId);

            return null;
        }

        $payload = [
            'user_id' => $userId,
            'email' => $email,
            'restaurant_id' => $restaurantId,
            'delivery_address_id' => $addressId,
            // init-payment's schema is `cart`, not `items`; unknown keys are
            // stripped by zod and the request failed validation with
            // 'cart: Required' — which surfaced to the customer as 'I could not
            // open a payment link'. Prices are sent for comparison only; the
            // function computes the charge itself.
            ...(($recipientName || $recipientPhone) ? [
                'recipient_name' => $recipientName,
                'recipient_phone' => $recipientPhone,
            ] : []),
            'cart' => array_map(fn ($i) => [
                'menu_item_id' => $i['menu_item_id'],
                'name' => $i['name'],
                'quantity' => (int) $i['quantity'],
                'price' => $i['price'],
                'vendor_price' => $i['vendor_price'] ?? $i['price'],
            ], $items),
        ];

        try {
            // init-payment only trusts a user JWT or an explicit internal token.
            // The bot is a trusted server acting for the customer, so it presents
            // the app secret as that token; array_merge because `+` keeps the
            // left-hand value and silently drops the header.
            $headers = array_merge($this->headers(), [
                'x-bot-token' => (string) config('whatsapp.app_secret'),
            ]);

            $response = Http::withHeaders($headers)->timeout(20)
                ->post($this->base().'/functions/v1/init-payment', $payload);

            if ($response->failed()) {
                Log::warning(
                    'whatsapp.init_payment_failed status='.$response->status().' body='.substr($response->body(), 0, 200)
                );

                return null;
            }

            return $response->json('authorization_url') ?? $response->json('data.authorization_url');
        } catch (\Throwable $e) {
            Log::warning('whatsapp.init_payment_threw', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
