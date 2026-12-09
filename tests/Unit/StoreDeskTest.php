<?php

namespace Tests\Unit;

use App\Services\WhatsApp\StoreDesk;
use App\Services\WhatsApp\StoreGateway;
use PHPUnit\Framework\TestCase;

class FakeStoreOrders implements StoreGateway
{
    /** @var array<int, array{calls:array}> */
    public array $advanceCalls = [];

    public array $result = ['ok' => true, 'status' => 'confirmed'];

    /** @var array<string, array<string,mixed>> */
    public array $byId = [];

    public function storeForWaId(string $waId): ?array
    {
        return ['id' => 'store-1', 'name' => 'Maestro', 'city' => 'Abraka', 'phone_number' => '2348030000000'];
    }

    public function liveOrders(string $restaurantId): array
    {
        return [];
    }

    public function orderFor(string $restaurantId, string $orderId): ?array
    {
        return $this->byId[$orderId] ?? null;
    }

    public function advance(string $restaurantId, string $orderId, string $action, ?string $note = null): array
    {
        $this->advanceCalls[] = ['restaurant' => $restaurantId, 'order' => $orderId, 'action' => $action, 'note' => $note];

        return $this->result;
    }

    public function pendingForNotification(int $limit): array
    {
        return [];
    }

    public function storeNumbers(string $restaurantId, ?string $phoneNumber = null): array
    {
        return [];
    }

    public function markNotified(string $orderId, array $waIds): void {}
}

class StoreDeskTest extends TestCase
{
    private function order(string $id = 'order-aaaaaaaa-1111', string $status = 'pending', string $ref = 'AA111111'): array
    {
        return [
            'id' => $id,
            'ref' => $ref,
            'status' => $status,
            'total' => 5000.0,
            'items' => [
                ['name' => 'Jollof rice', 'quantity' => 2, 'price' => 1500.0],
                ['name' => 'Chicken', 'quantity' => 1, 'price' => 2000.0],
            ],
            'customer' => ['name' => 'Ada Okafor', 'phone' => '2348030000001'],
            'recipient' => ['name' => null, 'phone' => null],
            'address' => '12 Obi Road, Abraka',
            'note' => 'Extra pepper',
            'payment' => 'paid · card',
            'created_at' => '2026-12-09T10:00:00Z',
            'metadata' => [],
            'restaurant_id' => 'store-1',
            'restaurant_name' => 'Maestro',
            'restaurant_phone' => '2348030000000',
        ];
    }

    private function desk(): array
    {
        $gateway = new FakeStoreOrders;

        return [new StoreDesk($gateway), $gateway];
    }

    private function body(array $result): string
    {
        return implode("\n", array_map(fn ($m) => $m['body'], $result['messages']));
    }

    public function test_the_order_card_carries_what_the_kitchen_needs(): void
    {
        [$desk] = $this->desk();

        $card = $desk->card($this->order());

        $this->assertStringContainsString('#AA111111', $card);
        $this->assertStringContainsString('2× Jollof rice — ₦3,000', $card);
        $this->assertStringContainsString('1× Chicken — ₦2,000', $card);
        $this->assertStringContainsString('Total ₦5,000', $card);
        $this->assertStringContainsString('paid', $card);
        $this->assertStringContainsString('Ada Okafor', $card);
        $this->assertStringContainsString('2348030000001', $card);
        $this->assertStringContainsString('12 Obi Road, Abraka', $card);
        $this->assertStringContainsString('Extra pepper', $card);
    }

    public function test_accept_moves_the_only_live_order(): void
    {
        [$desk, $gateway] = $this->desk();
        $order = $this->order();

        $result = $desk->handle($this->store(), [$order], [], 'accept');

        $this->assertTrue($result['handled']);
        $this->assertSame('accept', $gateway->advanceCalls[0]['action']);
        $this->assertSame($order['id'], $gateway->advanceCalls[0]['order']);
        $this->assertStringContainsString('accepted', mb_strtolower($this->body($result)));
        // The two next steps come as buttons, not as another typed command.
        $this->assertSame('buttons', $result['messages'][0]['type']);
        $this->assertCount(2, $result['messages'][0]['buttons']);
    }

    public function test_two_live_orders_ask_which_one_before_doing_anything(): void
    {
        [$desk, $gateway] = $this->desk();
        $first = $this->order('order-1', 'pending', 'BB111111');
        $second = $this->order('order-2', 'pending', 'CC222222');

        $result = $desk->handle($this->store(), [$first, $second], [], 'accept');

        $this->assertSame([], $gateway->advanceCalls);
        $this->assertStringContainsString('#BB111111', $this->body($result));
        $this->assertStringContainsString('#CC222222', $this->body($result));
        $this->assertStringContainsString('Which order', $this->body($result));
    }

    public function test_a_position_picks_the_right_order(): void
    {
        [$desk, $gateway] = $this->desk();
        $first = $this->order('order-1', 'pending', 'BB111111');
        $second = $this->order('order-2', 'pending', 'CC222222');

        $desk->handle($this->store(), [$first, $second], [], 'accept 2');

        $this->assertSame('order-2', $gateway->advanceCalls[0]['order']);
    }

    public function test_a_button_payload_acts_on_that_order(): void
    {
        [$desk, $gateway] = $this->desk();
        $order = $this->order('order-aaaaaaaa-1111', 'confirmed', 'FF555555');

        $desk->handle($this->store(), [$order], [], 'ord:order-aaaaaaaa-1111:preparing');

        $this->assertSame('preparing', $gateway->advanceCalls[0]['action']);
        $this->assertSame('order-aaaaaaaa-1111', $gateway->advanceCalls[0]['order']);
    }

    public function test_an_order_that_is_not_this_stores_is_refused(): void
    {
        [$desk, $gateway] = $this->desk();

        // Not in the live list, and the platform says it is not ours either.
        $result = $desk->handle($this->store(), [], [], 'ord:11111111-2222-3333-4444-555555555555:accept');

        $this->assertSame([], $gateway->advanceCalls);
        $this->assertStringContainsString('could not find', mb_strtolower($this->body($result)));
    }

    public function test_ready_falls_back_to_a_timeline_note_when_the_platform_has_no_ready_status(): void
    {
        [$desk, $gateway] = $this->desk();
        $order = $this->order('order-1', 'preparing', 'DD333333');

        $gateway->result = ['ok' => true, 'status' => 'preparing', 'degraded' => true];

        $result = $desk->handle($this->store(), [$order], [], 'ready');

        $this->assertStringContainsString('ready for pickup', mb_strtolower($this->body($result)));
        $this->assertStringContainsString('preparing', $this->body($result));
    }

    public function test_ready_for_pickup_typed_as_a_sentence_acts_on_the_only_order(): void
    {
        [$desk, $gateway] = $this->desk();
        $order = $this->order('order-1', 'preparing', 'DD333333');
        $gateway->result = ['ok' => true, 'status' => 'ready_for_pickup'];

        $result = $desk->handle($this->store(), [$order], [], 'ready for pickup');

        $this->assertSame('ready', $gateway->advanceCalls[0]['action']);
        $this->assertStringContainsString('ready for pickup', mb_strtolower($this->body($result)));
    }

    public function test_the_ready_reply_does_not_repeat_itself_or_invent_a_code(): void
    {
        [$desk, $gateway] = $this->desk();
        $order = $this->order('order-1', 'preparing', 'DD333333');
        $gateway->result = ['ok' => true, 'status' => 'ready_for_pickup'];

        $body = $this->body($desk->handle($this->store(), [$order], [], 'ready'));

        $this->assertStringNotContainsString('(ready for pickup)', $body);
        $this->assertStringNotContainsString('code', mb_strtolower($body));
        $this->assertStringContainsString('rider', $body);
    }

    public function test_a_reject_asks_for_a_reason_then_records_it(): void
    {
        [$desk, $gateway] = $this->desk();
        $order = $this->order();

        $first = $desk->handle($this->store(), [$order], [], 'reject');

        $this->assertSame([], $gateway->advanceCalls);
        $this->assertStringContainsString('Why is order', $this->body($first));
        $this->assertSame($order['id'], $first['session']['store_reject']['order_id']);

        $gateway->result = ['ok' => true, 'status' => 'rejected'];
        $second = $desk->handle($this->store(), [$order], $first['session'], 'No gas');

        $this->assertSame('reject', $gateway->advanceCalls[0]['action']);
        $this->assertSame('No gas', $gateway->advanceCalls[0]['note']);
        $this->assertArrayNotHasKey('store_reject', $second['session']);
    }

    public function test_a_stale_tap_says_what_already_happened(): void
    {
        [$desk, $gateway] = $this->desk();
        $order = $this->order('order-1', 'confirmed', 'EE444444');

        $gateway->result = ['ok' => false, 'error' => 'bad_state', 'status' => 'confirmed'];

        $result = $desk->handle($this->store(), [$order], [], 'accept');

        $this->assertStringContainsString('already accepted', $this->body($result));
    }

    public function test_menu_is_left_to_the_customer_engine(): void
    {
        [$desk, $gateway] = $this->desk();

        $result = $desk->handle($this->store(), [], [], 'menu');

        $this->assertFalse($result['handled']);
        $this->assertSame([], $gateway->advanceCalls);
    }

    public function test_unknown_input_is_left_to_the_customer_engine(): void
    {
        [$desk] = $this->desk();

        $result = $desk->handle($this->store(), [], [], 'jollof and chicken');

        $this->assertFalse($result['handled']);
    }

    public function test_a_store_with_nothing_live_is_told_so(): void
    {
        [$desk] = $this->desk();

        $result = $desk->handle($this->store(), [], [], 'accept');

        $this->assertStringContainsString('No live order', $this->body($result));
    }

    private function store(): array
    {
        return ['id' => 'store-1', 'name' => 'Maestro', 'city' => 'Abraka', 'phone_number' => '2348030000000'];
    }
}
