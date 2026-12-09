<?php

namespace Tests\Unit;

use App\Services\WhatsApp\SessionStore;
use App\Services\WhatsApp\StoreDesk;
use App\Services\WhatsApp\StoreGateway;
use App\Services\WhatsApp\StoreOrderNotifier;
use App\Services\WhatsApp\WhatsAppClient;
use Tests\TestCase;

class RecordingSessions extends SessionStore
{
    public array $outbound = [];

    public function recordOutbound(string $waId, string $body, string $status = 'sent', ?string $error = null): void
    {
        $this->outbound[] = compact('waId', 'body', 'status', 'error');
    }
}

class FakeWhatsAppClient extends WhatsAppClient
{
    public array $sent = [];

    public bool $succeed = true;

    private ?string $error = null;

    public function __construct(private readonly array $refused = []) {}

    public function sendButtons(string $to, string $body, array $buttons): bool
    {
        $this->sent[] = compact('to', 'body', 'buttons');
        $this->error = $this->succeed ? null : 'Recipient phone number not in allowed list';

        return $this->succeed;
    }

    public function lastError(): ?string
    {
        return $this->error;
    }
}

class NotifyingGateway implements StoreGateway
{
    public array $marked = [];

    public int $storeNumberCalls = 0;

    public function __construct(
        private readonly array $orders,
        private readonly array $numbers,
    ) {}

    public function storeForWaId(string $waId): ?array
    {
        return null;
    }

    public function liveOrders(string $restaurantId): array
    {
        return [];
    }

    public function orderFor(string $restaurantId, string $orderId): ?array
    {
        return null;
    }

    public function advance(string $restaurantId, string $orderId, string $action, ?string $note = null): array
    {
        return ['ok' => true];
    }

    public function pendingForNotification(int $limit): array
    {
        return $this->orders;
    }

    public function storeNumbers(string $restaurantId, ?string $phoneNumber = null): array
    {
        $this->storeNumberCalls++;

        return $this->numbers;
    }

    public function markNotified(string $orderId, array $waIds): void
    {
        $this->marked[$orderId] = $waIds;
    }
}

class StoreOrderNotifierTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('whatsapp.stores.notify', true);
    }

    private function order(): array
    {
        return [
            'id' => 'order-1111-2222',
            'ref' => 'AA111111',
            'status' => 'pending',
            'total' => 5000.0,
            'items' => [
                ['name' => 'Jollof rice', 'quantity' => 2, 'price' => 1500.0],
            ],
            'customer' => ['name' => 'Ada Okafor', 'phone' => '2348030000001'],
            'recipient' => ['name' => null, 'phone' => null],
            'address' => '12 Obi Road, Abraka',
            'note' => null,
            'payment' => 'paid · card',
            'created_at' => '2026-12-09T10:00:00Z',
            'metadata' => [],
            'restaurant_id' => 'store-1',
            'restaurant_name' => 'Maestro',
            'restaurant_phone' => '2348030000000',
        ];
    }

    private function notifier(NotifyingGateway $gateway, FakeWhatsAppClient $client, RecordingSessions $sessions): StoreOrderNotifier
    {
        $desk = new StoreDesk($gateway);

        return new StoreOrderNotifier($gateway, $desk, $client, $sessions);
    }

    public function test_each_linked_number_gets_the_card_and_the_order_is_stamped_once(): void
    {
        $gateway = new NotifyingGateway([$this->order()], ['2348030000000', '2348030000009']);
        $client = new FakeWhatsAppClient;
        $sessions = new RecordingSessions;

        $stats = $this->notifier($gateway, $client, $sessions)->run();

        $this->assertSame(1, $stats['sent']);
        $this->assertCount(2, $client->sent);
        // The order number must appear once: the card's own heading used to
        // repeat it, which reads as the bot sending the same message twice.
        $this->assertSame(1, substr_count($client->sent[0]['body'], '#AA111111'));
        $this->assertStringContainsString('Jollof rice', $client->sent[0]['body']);
        $this->assertSame('accept', explode(':', $client->sent[0]['buttons'][0]['id'])[2]);
        $this->assertSame(['2348030000000', '2348030000009'], $gateway->marked['order-1111-2222']);
        $this->assertCount(2, $sessions->outbound);
        $this->assertSame('sent', $sessions->outbound[0]['status']);
    }

    public function test_a_store_with_no_number_is_skipped_and_not_stamped(): void
    {
        $gateway = new NotifyingGateway([$this->order()], []);
        $client = new FakeWhatsAppClient;

        $stats = $this->notifier($gateway, $client, new RecordingSessions)->run();

        $this->assertSame(0, $stats['sent']);
        $this->assertSame(1, $stats['skipped']);
        $this->assertSame([], $client->sent);
        $this->assertSame([], $gateway->marked);
    }

    public function test_a_refused_send_leaves_the_order_unstamped_so_the_next_sweep_retries(): void
    {
        $gateway = new NotifyingGateway([$this->order()], ['2348030000000']);
        $client = new FakeWhatsAppClient;
        $client->succeed = false;
        $sessions = new RecordingSessions;

        $stats = $this->notifier($gateway, $client, $sessions)->run();

        $this->assertSame(0, $stats['sent']);
        $this->assertSame(1, $stats['failed']);
        $this->assertSame([], $gateway->marked);
        // The attempt is still visible in the inbox, marked as not delivered.
        $this->assertSame('failed', $sessions->outbound[0]['status']);
    }

    public function test_an_order_that_is_no_longer_pending_is_not_announced(): void
    {
        $order = $this->order();
        $order['status'] = 'confirmed';

        $gateway = new NotifyingGateway([$order], ['2348030000000']);
        $client = new FakeWhatsAppClient;

        $stats = $this->notifier($gateway, $client, new RecordingSessions)->run();

        $this->assertSame(0, $stats['sent']);
        $this->assertSame(1, $stats['skipped']);
        $this->assertSame([], $client->sent);
    }

    public function test_notifications_can_be_switched_off(): void
    {
        config()->set('whatsapp.stores.notify', false);

        $gateway = new NotifyingGateway([$this->order()], ['2348030000000']);
        $client = new FakeWhatsAppClient;

        $stats = $this->notifier($gateway, $client, new RecordingSessions)->run();

        $this->assertSame(0, $stats['sent']);
        $this->assertSame([], $client->sent);
        $this->assertSame([], $gateway->marked);
    }
}
