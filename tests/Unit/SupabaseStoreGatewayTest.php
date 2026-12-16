<?php

namespace Tests\Unit;

use App\Services\WhatsApp\SupabaseStoreGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SupabaseStoreGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('whatsapp.supabase.url', 'https://example.supabase.co');
        config()->set('whatsapp.supabase.service_key', 'service-key');
    }

    public function test_notification_sweep_filters_stamped_orders_before_limit_and_uses_narrow_select(): void
    {
        Http::fake([
            'example.supabase.co/rest/v1/orders*' => Http::response([], 200),
        ]);

        $gateway = new SupabaseStoreGateway;
        $result = $gateway->pendingForNotification(20);

        $this->assertSame([], $result);

        Http::assertSent(function (Request $request): bool {
            $url = urldecode($request->url());

            return str_contains($url, 'metadata->whatsapp_store->>sent_at=is.null')
                && str_contains($url, 'limit=20')
                && str_contains($url, 'select=id,status,total_amount')
                && ! str_contains($url, 'delivery_address:');
        });
    }

    public function test_restaurant_lookup_uses_id_scoped_query_for_notification_recipients(): void
    {
        Http::fake([
            'example.supabase.co/rest/v1/orders*' => Http::response([[
                'id' => '11111111-2222-3333-4444-555555555555',
                'status' => 'pending',
                'total_amount' => 5000,
                'delivery_fee' => 0,
                'service_charge' => 0,
                'discount_amount' => 0,
                'takeaway_total' => 0,
                'metadata' => [],
                'payment_status' => 'completed',
                'payment_method' => 'wallet',
                'special_instructions' => null,
                'estimated_delivery_time' => null,
                'actual_delivery_time' => null,
                'created_at' => '2026-12-16T10:00:00Z',
                'updated_at' => '2026-12-16T10:00:00Z',
                'courier' => null,
                'user_id' => '22222222-3333-4444-5555-666666666666',
                'recipient_name' => null,
                'recipient_phone' => null,
                'delivery_address_id' => null,
                'restaurant_id' => '33333333-4444-5555-6666-777777777777',
            ]], 200),
            'example.supabase.co/rest/v1/users*' => Http::response([], 200),
            'example.supabase.co/rest/v1/order_items*' => Http::response([], 200),
            'example.supabase.co/rest/v1/restaurants*' => Http::response([[
                'id' => '33333333-4444-5555-6666-777777777777',
                'name' => 'Maestro',
                'phone_number' => '08030000000',
                'owner_id' => '44444444-5555-6666-7777-888888888888',
            ]], 200),
            'example.supabase.co/rest/v1/whatsapp_links*' => Http::response([], 200),
        ]);

        $gateway = new SupabaseStoreGateway;
        $orders = $gateway->pendingForNotification(20);

        $this->assertCount(1, $orders);
        $this->assertSame('Maestro', $orders[0]['restaurant_name']);

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), '/rest/v1/restaurants')
                && str_contains($request->url(), 'id=eq.33333333-4444-5555-6666-777777777777')
                && str_contains($request->url(), 'limit=1');
        });
    }
}