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

    public ?array $customer = ['user_id' => 'user-1', 'address_id' => 'addr-1'];

    public ?string $link = 'https://checkout.paystack.com/abc';

    /** The only code this fake will accept. */
    public string $code = '123456';

    public array $redeemCalls = [];

    public function stores(): array
    {
        return $this->stores;
    }

    public function menuItems(string $restaurantId): array
    {
        return $this->items;
    }

    public function linkedUser(string $waId): ?array
    {
        return null;
    }

    public function customerFor(string $userId): ?array
    {
        return $this->customer;
    }

    public function redeemCode(string $waId, string $code): array
    {
        $this->redeemCalls[] = $code;

        if ($code !== $this->code) {
            return ['ok' => false, 'remaining' => max(0, 3 - count($this->redeemCalls))];
        }

        return ['ok' => true, 'user' => $this->customer];
    }

    public function createPaymentLink(string $userId, string $restaurantId, array $items, string $addressId): ?string
    {
        return $this->link;
    }
}

class ConversationEngineTest extends TestCase
{
    private function engine(?FakeCatalog $catalog = null): array
    {
        $catalog ??= new FakeCatalog;

        return [new ConversationEngine($catalog), $catalog];
    }

    private function linkedSession(FakeCatalog $catalog): array
    {
        return [
            'state' => 'menu',
            'user_id' => 'user-1',
            'address_id' => 'addr-1',
            'restaurant_id' => 'store-1',
            'menu_options' => $catalog->items,
            'cart' => [['menu_item_id' => 'item-1', 'name' => 'Jollof', 'price' => 1500.0, 'quantity' => 1]],
        ];
    }

    public function test_an_unlinked_number_is_asked_for_the_app_code(): void
    {
        [$engine] = $this->engine();

        $result = $engine->handle([], '2348030000000', 'hi');

        $this->assertSame('link', $result['state']);
        $this->assertStringContainsString('6-digit code', $result['messages'][0]['body']);
    }

    public function test_a_wrong_code_is_rejected_and_counted(): void
    {
        [$engine, $catalog] = $this->engine();

        $result = $engine->handle([], '2348030000000', '000000');

        $this->assertSame('link', $result['state']);
        $this->assertStringContainsString('not valid', $result['messages'][0]['body']);
        $this->assertSame(['000000'], $catalog->redeemCalls);
    }

    public function test_a_valid_code_links_the_account_and_shows_stores(): void
    {
        [$engine] = $this->engine();

        $result = $engine->handle([], '2348030000000', '123456');

        $this->assertSame('user-1', $result['session']['user_id']);
        $this->assertSame('stores', $result['state']);
        $this->assertStringContainsString('1. Maestro', $result['messages'][1]['body']);
    }

    public function test_picking_a_store_shows_the_menu(): void
    {
        [$engine] = $this->engine();

        $linked = $engine->handle([], '2348030000000', '123456');
        $second = $engine->handle($linked['session'], '2348030000000', '1');

        $this->assertSame('menu', $second['state']);
        $this->assertSame('store-1', $second['session']['restaurant_id']);
        $this->assertStringContainsString('Jollof', $second['messages'][0]['body']);
    }

    public function test_adding_the_same_item_twice_merges_the_quantity(): void
    {
        [$engine, $catalog] = $this->engine();

        $result = $engine->handle($this->linkedSession($catalog), '2348030000000', '1 2');

        $this->assertCount(1, $result['cart']);
        $this->assertSame(3, $result['cart'][0]['quantity']);
    }

    public function test_checkout_without_an_address_asks_for_one(): void
    {
        $catalog = new FakeCatalog;
        $catalog->customer = ['user_id' => 'user-1', 'address_id' => null];
        [$engine] = $this->engine($catalog);

        $session = $this->linkedSession($catalog);
        $session['address_id'] = null;

        $result = $engine->handle($session, '2348030000000', 'done');

        $this->assertSame('menu', $result['state']);
        $this->assertStringContainsString('delivery address', $result['messages'][0]['body']);
    }

    public function test_checkout_returns_the_payment_link_and_clears_the_cart(): void
    {
        [$engine, $catalog] = $this->engine();

        $result = $engine->handle($this->linkedSession($catalog), '2348030000000', 'done');

        $this->assertSame('done', $result['state']);
        $this->assertStringContainsString('checkout.paystack.com', $result['messages'][0]['body']);
        $this->assertSame([], $result['cart']);
    }
}
