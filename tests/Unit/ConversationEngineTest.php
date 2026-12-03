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

    public string $code = '123456';

    public array $redeemCalls = [];

    public array $quoteCalls = [];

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

    /**
     * Mirrors what whatsapp-quote returns for one ₦1,500 item a kilometre away:
     * 1,500 vendor + 97.50 adjustment + 79.88 service fee + 500 delivery.
     */
    public function quote(string $userId, string $restaurantId, array $items, string $addressId): ?array
    {
        $this->quoteCalls[] = ['items' => $items, 'address' => $addressId];

        return [
            'vendor_subtotal' => 1500.0,
            'subtotal' => 1597.5,
            'platform_adjustment_total' => 97.5,
            'service_fee' => 79.88,
            'delivery_fee' => 500.0,
            'discount' => 0.0,
            'total' => 2177.38,
            'distance_km' => 1.0,
        ];
    }

    public ?float $balance = 5000.0;

    public array $walletPayments = [];

    public bool $walletFails = false;

    public bool $locationOutOfZone = false;

    public function walletBalance(string $userId): ?float
    {
        return $this->balance;
    }

    public function payWithWallet(string $userId, string $restaurantId, array $items, string $addressId, array $quote): array
    {
        $this->walletPayments[] = ['total' => $quote['total'], 'address' => $addressId];

        if ($this->walletFails) {
            return ['ok' => false, 'error' => 'insufficient_balance'];
        }

        return ['ok' => true, 'order_id' => 'order-abc12345'];
    }

    public function resolveLocation(string $userId, string $restaurantId, array $pin): array
    {
        if ($this->locationOutOfZone) {
            return ['ok' => false, 'error' => 'out_of_zone'];
        }

        return ['ok' => true, 'address_id' => 'addr-pin', 'label' => '12 Chief Road', 'distance_km' => 1.4];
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
            'store_name' => 'Maestro',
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

    public function test_remove_drops_a_line(): void
    {
        [$engine, $catalog] = $this->engine();

        $session = $this->linkedSession($catalog);
        $session['cart'][] = ['menu_item_id' => 'item-2', 'name' => 'Chicken', 'price' => 2000.0, 'quantity' => 1];

        $result = $engine->handle($session, '2348030000000', 'remove 1');

        $this->assertCount(1, $result['cart']);
        $this->assertSame('item-2', $result['cart'][0]['menu_item_id']);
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

    public function test_the_review_shows_both_fees_as_separate_lines(): void
    {
        [$engine, $catalog] = $this->engine();

        $result = $engine->handle($this->linkedSession($catalog), '2348030000000', 'done');

        $body = $result['messages'][0]['body'];
        $this->assertSame('confirm', $result['state']);
        $this->assertStringContainsString('Platform adjustment (6.5%): ₦97.50', $body);
        $this->assertStringContainsString('Service fee (5%): ₦79.88', $body);
        $this->assertStringContainsString('Delivery: ₦500.00', $body);
        $this->assertStringContainsString('Total payable: ₦2,177.38', $body);
        // Never merged into a single 11.5% charge.
        $this->assertStringNotContainsString('11.5', $body);
        $this->assertNotEmpty($catalog->quoteCalls);
    }

    public function test_yes_after_the_review_returns_the_payment_link(): void
    {
        [$engine, $catalog] = $this->engine();

        $review = $engine->handle($this->linkedSession($catalog), '2348030000000', 'done');
        $paid = $engine->handle($review['session'], '2348030000000', 'yes');

        $this->assertSame('done', $paid['state']);
        $this->assertStringContainsString('checkout.paystack.com', $paid['messages'][0]['body']);
        $this->assertSame([], $paid['cart']);
    }

    public function test_the_review_offers_wallet_when_the_balance_covers_it(): void
    {
        [$engine, $catalog] = $this->engine();

        $result = $engine->handle($this->linkedSession($catalog), '2348030000000', 'done');

        $body = $result['messages'][0]['body'];
        $this->assertStringContainsString('Wallet balance: ₦5,000.00', $body);
        $this->assertStringContainsString('WALLET', $body);
    }

    public function test_a_thin_balance_only_offers_card(): void
    {
        $catalog = new FakeCatalog;
        $catalog->balance = 100.0;
        [$engine] = $this->engine($catalog);

        $result = $engine->handle($this->linkedSession($catalog), '2348030000000', 'done');

        $body = $result['messages'][0]['body'];
        $this->assertStringContainsString('does not cover this order', $body);
        $this->assertStringNotContainsString('WALLET', $body);
    }

    public function test_wallet_pays_the_quoted_total_and_closes_the_order(): void
    {
        [$engine, $catalog] = $this->engine();

        $review = $engine->handle($this->linkedSession($catalog), '2348030000000', 'done');
        $paid = $engine->handle($review['session'], '2348030000000', 'wallet');

        $this->assertSame('done', $paid['state']);
        $this->assertSame([], $paid['cart']);
        $this->assertStringContainsString('Paid from your wallet', $paid['messages'][0]['body']);
        // The wallet is debited exactly what the customer was quoted.
        $this->assertSame(2177.38, $catalog->walletPayments[0]['total']);
    }

    public function test_a_failed_wallet_payment_falls_back_to_card(): void
    {
        $catalog = new FakeCatalog;
        $catalog->walletFails = true;
        [$engine] = $this->engine($catalog);

        $review = $engine->handle($this->linkedSession($catalog), '2348030000000', 'done');
        $result = $engine->handle($review['session'], '2348030000000', 'wallet');

        $this->assertSame('confirm', $result['state']);
        $this->assertStringContainsString('CARD', $result['messages'][0]['body']);
        $this->assertNotEmpty($result['cart']);
    }

    public function test_a_shared_pin_becomes_the_delivery_address(): void
    {
        [$engine, $catalog] = $this->engine();

        $result = $engine->handle(
            $this->linkedSession($catalog),
            '2348030000000',
            'location',
            ['latitude' => 5.79, 'longitude' => 6.12],
        );

        $this->assertSame('addr-pin', $result['session']['address_id']);
        $this->assertSame('confirm', $result['state']);
        $this->assertStringContainsString('12 Chief Road', $result['messages'][0]['body']);
    }

    public function test_an_out_of_zone_pin_is_refused(): void
    {
        $catalog = new FakeCatalog;
        $catalog->locationOutOfZone = true;
        [$engine] = $this->engine($catalog);

        $result = $engine->handle(
            $this->linkedSession($catalog),
            '2348030000000',
            'location',
            ['latitude' => 9.06, 'longitude' => 7.49],
        );

        $this->assertStringContainsString('outside our delivery area', $result['messages'][0]['body']);
        $this->assertSame('addr-1', $result['session']['address_id']);
    }

    public function test_no_payment_is_opened_before_confirmation(): void
    {
        [$engine, $catalog] = $this->engine();

        $review = $engine->handle($this->linkedSession($catalog), '2348030000000', 'done');

        $this->assertSame('confirm', $review['state']);
        $this->assertStringNotContainsString('checkout.paystack.com', $review['messages'][0]['body']);
    }
}
