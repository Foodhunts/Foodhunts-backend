<?php

namespace Tests\Unit;

use App\Services\WhatsApp\CatalogGateway;
use App\Services\WhatsApp\ConversationEngine;
use PHPUnit\Framework\TestCase;

class FakeCatalog implements CatalogGateway
{
    public array $stores = [
        ['id' => 'store-1', 'name' => 'Maestro', 'city' => 'Abraka'],
        ['id' => 'store-2', 'name' => 'Earlyson', 'city' => 'Abraka'],
    ];

    public array $items = [
        ['id' => 'item-1', 'name' => 'Jollof', 'price' => 1500.0, 'description' => null],
        ['id' => 'item-2', 'name' => 'Chicken', 'price' => 2000.0, 'description' => null],
    ];

    public ?array $customer = ['user_id' => 'user-1', 'address_id' => 'addr-1', 'wallet_balance' => 0.0];

    public ?string $link = 'https://checkout.paystack.com/abc';

    public function stores(): array { return $this->stores; }
    public function menuItems(string $restaurantId): array { return $this->items; }
    public function customerFor(string $waId): ?array { return $this->customer; }
    public function createPaymentLink(string $waId, string $restaurantId, array $items, string $addressId): ?string { return $this->link; }
}

class ConversationEngineTest extends TestCase
{
    private function engine(?FakeCatalog $catalog = null): array
    {
        $catalog ??= new FakeCatalog;

        return [new ConversationEngine($catalog), $catalog];
    }

    public function test_greets_with_a_numbered_store_list(): void
    {
        [$engine] = $this->engine();

        $result = $engine->handle(['state' => 'new'], '2348030000000', 'hi');

        $this->assertSame('stores', $result['state']);
        $this->assertStringContainsString('1. Maestro', $result['messages'][0]['body']);
    }

    public function test_picking_a_store_shows_the_menu(): void
    {
        [$engine] = $this->engine();

        $first = $engine->handle(['state' => 'new'], '2348030000000', 'hi');
        $second = $engine->handle($first['session'], '2348030000000', '1');

        $this->assertSame('menu', $second['state']);
        $this->assertSame('store-1', $second['session']['restaurant_id']);
        $this->assertStringContainsString('Jollof', $second['messages'][0]['body']);
    }

    public function test_adding_an_item_twice_merges_the_quantity(): void
    {
        [$engine] = $this->engine();

        $session = [
            'state' => 'menu',
            'restaurant_id' => 'store-1',
            'menu_options' => (new FakeCatalog)->items,
            'cart' => [['menu_item_id' => 'item-1', 'name' => 'Jollof', 'price' => 1500.0, 'quantity' => 1]],
        ];

        $result = $engine->handle($session, '2348030000000', '1 2');

        $this->assertCount(1, $result['cart']);
        $this->assertSame(3, $result['cart'][0]['quantity']);
    }

    public function test_checkout_without_an_address_asks_for_one(): void
    {
        $catalog = new FakeCatalog;
        $catalog->customer = ['user_id' => 'user-1', 'address_id' => null, 'wallet_balance' => 0.0];
        [$engine] = $this->engine($catalog);

        $session = [
            'state' => 'menu',
            'restaurant_id' => 'store-1',
            'menu_options' => $catalog->items,
            'cart' => [['menu_item_id' => 'item-1', 'name' => 'Jollof', 'price' => 1500.0, 'quantity' => 1]],
        ];

        $result = $engine->handle($session, '2348030000000', 'done');

        $this->assertSame('menu', $result['state']);
        $this->assertStringContainsString('delivery address', $result['messages'][0]['body']);
    }

    public function test_checkout_returns_the_payment_link_and_clears_the_cart(): void
    {
        [$engine] = $this->engine();

        $session = [
            'state' => 'menu',
            'restaurant_id' => 'store-1',
            'menu_options' => (new FakeCatalog)->items,
            'cart' => [['menu_item_id' => 'item-1', 'name' => 'Jollof', 'price' => 1500.0, 'quantity' => 2]],
        ];

        $result = $engine->handle($session, '2348030000000', 'done');

        $this->assertSame('done', $result['state']);
        $this->assertStringContainsString('checkout.paystack.com', $result['messages'][0]['body']);
        $this->assertSame([], $result['cart']);
    }
}
