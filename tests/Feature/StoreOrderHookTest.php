<?php

namespace Tests\Feature;

use App\Jobs\NotifyStoresOfOrders;
use App\Services\WhatsApp\StoreDesk;
use App\Services\WhatsApp\StoreGateway;
use App\Services\WhatsApp\SupabaseStoreGateway;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StoreOrderHookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('whatsapp.supabase.url', 'https://example.supabase.co');
        config()->set('whatsapp.supabase.service_key', 'service-key');

        // The route carries a rate limiter; the CI box has no Redis and the
        // limiter is the only thing in this test that would reach for it.
        config()->set('cache.default', 'array');
        config()->set('session.driver', 'array');

        Queue::fake();
    }

    public function test_the_container_can_build_the_store_side(): void
    {
        // The failure this catches: a job typed against the interface 500s in
        // production with "StoreGateway is not instantiable" while every
        // fake-driven unit test still passes.
        $this->assertInstanceOf(SupabaseStoreGateway::class, $this->app->make(StoreGateway::class));
        $this->assertInstanceOf(StoreDesk::class, $this->app->make(StoreDesk::class));
    }

    public function test_the_hook_is_closed_when_no_secret_is_configured(): void
    {
        config()->set('whatsapp.stores.hook_secret', '');

        $this->postJson('/api/whatsapp/store-orders')->assertStatus(403);
        Queue::assertNothingPushed();
    }

    public function test_a_wrong_secret_is_refused(): void
    {
        config()->set('whatsapp.stores.hook_secret', 'correct-horse');

        $this->postJson('/api/whatsapp/store-orders', [], ['x-store-hook-secret' => 'wrong'])
            ->assertStatus(403);

        Queue::assertNothingPushed();
    }

    public function test_a_signed_hook_queues_the_announcement(): void
    {
        config()->set('whatsapp.stores.hook_secret', 'correct-horse');

        $this->postJson('/api/whatsapp/store-orders', [
            'record' => ['id' => '11111111-2222-3333-4444-555555555555'],
        ], ['x-store-hook-secret' => 'correct-horse'])->assertStatus(202);

        Queue::assertPushed(NotifyStoresOfOrders::class, function (NotifyStoresOfOrders $job) {
            return $job->orderId === '11111111-2222-3333-4444-555555555555';
        });
    }

    public function test_a_junk_order_id_falls_back_to_the_sweep(): void
    {
        config()->set('whatsapp.stores.hook_secret', 'correct-horse');

        $this->postJson('/api/whatsapp/store-orders', ['order_id' => 'DROP TABLE'], ['x-store-hook-secret' => 'correct-horse'])
            ->assertStatus(202);

        Queue::assertPushed(NotifyStoresOfOrders::class, fn (NotifyStoresOfOrders $job) => $job->orderId === null);
    }
}
