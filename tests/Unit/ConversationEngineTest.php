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

    public int $linkCalls = 0;

    /** @var array{0:?string,1:?string}|null */
    public ?array $linkRecipient = null;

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

    public function payWithWallet(
        string $userId,
        string $restaurantId,
        array $items,
        string $addressId,
        array $quote,
        ?string $recipientName = null,
        ?string $recipientPhone = null,
    ): array {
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

    public function createPaymentLink(
        string $userId,
        string $restaurantId,
        array $items,
        string $addressId,
        ?string $recipientName = null,
        ?string $recipientPhone = null,
    ): ?string {
        $this->linkCalls++;
        $this->linkRecipient = [$recipientName, $recipientPhone];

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

    public function test_a_valid_code_links_the_account_and_asks_who_the_order_is_for(): void
    {
        [$engine] = $this->engine();

        $result = $engine->handle([], '2348030000000', '123456');

        $this->assertSame('user-1', $result['session']['user_id']);
        $this->assertSame('audience', $result['state']);

        $body = $result['messages'][1]['body'];
        $this->assertStringContainsString('Who is this order for?', $body);
        $this->assertStringContainsString('Just me', $body);
        $this->assertStringContainsString('Someone else', $body);
        $this->assertStringContainsString('Talk to a person', $body);
    }

    public function test_choosing_just_me_shows_the_stores(): void
    {
        [$engine] = $this->engine();

        $linked = $engine->handle([], '2348030000000', '123456');
        $picked = $engine->handle($linked['session'], '2348030000000', '1');

        $this->assertSame('stores', $picked['state']);
        $this->assertSame('self', $picked['session']['audience']);
        $this->assertStringContainsString('1. Maestro', $picked['messages'][0]['body']);
    }

    public function test_picking_a_store_shows_the_menu(): void
    {
        [$engine] = $this->engine();

        $linked = $engine->handle([], '2348030000000', '123456');
        $audience = $engine->handle($linked['session'], '2348030000000', '1');
        $second = $engine->handle($audience['session'], '2348030000000', '1');

        $this->assertSame('menu', $second['state']);
        $this->assertSame('store-1', $second['session']['restaurant_id']);
        $this->assertStringContainsString('Jollof', $second['messages'][0]['body']);
    }

    public function test_ordering_for_someone_else_collects_name_phone_and_location(): void
    {
        [$engine] = $this->engine();

        $linked = $engine->handle([], '2348030000000', '123456');
        $askName = $engine->handle($linked['session'], '2348030000000', '2');

        $this->assertSame('recipient_name', $askName['state']);
        $this->assertStringContainsString('Who is it for', $askName['messages'][0]['body']);

        $askPhone = $engine->handle($askName['session'], '2348030000000', 'Ada Okafor');

        $this->assertSame('recipient_phone', $askPhone['state']);
        $this->assertSame('Ada Okafor', $askPhone['session']['recipient_name']);

        $stores = $engine->handle($askPhone['session'], '2348030000000', '08031234567');

        // Local format is normalised, and the location is requested natively
        // before the catalogue, because delivery is priced to their address.
        $this->assertSame('2348031234567', $stores['session']['recipient_phone']);
        $this->assertSame('location_request', $stores['messages'][0]['type']);
        $this->assertSame('stores', $stores['state']);
        $this->assertStringContainsString('1. Maestro', $stores['messages'][1]['body']);
    }

    public function test_a_bad_recipient_phone_is_rejected(): void
    {
        [$engine] = $this->engine();

        $linked = $engine->handle([], '2348030000000', '123456');
        $askName = $engine->handle($linked['session'], '2348030000000', '2');
        $askPhone = $engine->handle($askName['session'], '2348030000000', 'Ada');

        $result = $engine->handle($askPhone['session'], '2348030000000', '123');

        $this->assertSame('recipient_phone', $result['state']);
        $this->assertStringContainsString('does not look like a phone number', $result['messages'][0]['body']);
        $this->assertArrayNotHasKey('recipient_phone', $result['session']);
    }

    public function test_asking_for_a_person_hands_the_chat_over(): void
    {
        [$engine] = $this->engine();

        $linked = $engine->handle([], '2348030000000', '123456');
        $result = $engine->handle($linked['session'], '2348030000000', '3');

        $this->assertSame('handoff', $result['state']);
        $this->assertTrue($result['session']['human_handoff']);
        $this->assertStringContainsString('support team', $result['messages'][0]['body']);
    }

    public function test_an_unrecognised_answer_re_asks_instead_of_guessing(): void
    {
        [$engine] = $this->engine();

        $linked = $engine->handle([], '2348030000000', '123456');
        $result = $engine->handle($linked['session'], '2348030000000', 'banana');

        $this->assertSame('audience', $result['state']);
        $this->assertStringContainsString('Who is this order for?', $result['messages'][0]['body']);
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
        $this->assertSame('location_request', $result['messages'][0]['type']);
        $this->assertStringContainsString('delivery location', $result['messages'][0]['body']);
    }

    public function test_the_review_hides_the_platform_adjustment(): void
    {
        [$engine, $catalog] = $this->engine();

        $result = $engine->handle($this->linkedSession($catalog), '2348030000000', 'done');

        $body = $result['messages'][0]['body'];
        $this->assertSame('confirm', $result['state']);

        // The 6.5% adjustment is inside every item price. Showing it as its own
        // line made the customer's arithmetic look wrong, so it is not shown.
        $this->assertStringNotContainsString('Platform adjustment', $body);
        $this->assertStringNotContainsString('6.5', $body);

        // What the customer still sees, and it reconciles: 1,500 + 79.88 + 500.
        $this->assertStringContainsString('Service fee (5%): ₦79.88', $body);
        $this->assertStringContainsString('Delivery: ₦500.00', $body);
        $this->assertStringContainsString('Total payable: ₦2,177.38', $body);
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

    public function test_a_second_yes_reuses_the_open_link_instead_of_minting_another(): void
    {
        [$engine, $catalog] = $this->engine();

        $review = $engine->handle($this->linkedSession($catalog), '2348030000000', 'done');
        $first = $engine->handle($review['session'], '2348030000000', 'yes');
        $second = $engine->handle($first['session'], '2348030000000', 'yes');

        // One Paystack transaction, not two. Both used to stay payable.
        $this->assertSame(1, $catalog->linkCalls);
        $this->assertStringContainsString('still valid', $second['messages'][0]['body']);
        $this->assertStringContainsString($catalog->link, $second['messages'][0]['body']);
    }

    public function test_the_recipient_travels_with_the_payment_link(): void
    {
        [$engine, $catalog] = $this->engine();

        $session = $this->linkedSession($catalog);
        $session['recipient_name'] = 'Ada Okafor';
        $session['recipient_phone'] = '2348031234567';

        $review = $engine->handle($session, '2348030000000', 'done');
        $engine->handle($review['session'], '2348030000000', 'yes');

        $this->assertSame(['Ada Okafor', '2348031234567'], $catalog->linkRecipient);
    }

    public function test_a_greeting_mid_flow_re_shows_the_step_instead_of_a_nudge(): void
    {
        [$engine] = $this->engine();

        $linked = $engine->handle([], '2348030000000', '123456');
        $stores = $engine->handle($linked['session'], '2348030000000', '1');
        $greeted = $engine->handle($stores['session'], '2348030000000', 'hello');

        // Same list again, not "reply with a number from 1 to 8" out of nowhere.
        $this->assertSame('stores', $greeted['state']);
        $this->assertStringContainsString('1. Maestro', $greeted['messages'][0]['body']);
    }

    public function test_a_greeting_during_confirmation_keeps_the_cart(): void
    {
        [$engine, $catalog] = $this->engine();

        $review = $engine->handle($this->linkedSession($catalog), '2348030000000', 'done');
        $greeted = $engine->handle($review['session'], '2348030000000', 'hi');

        $this->assertSame('confirm', $greeted['state']);
        $this->assertCount(1, $greeted['cart']);
        $this->assertStringContainsString('still here', $greeted['messages'][0]['body']);
    }
}
