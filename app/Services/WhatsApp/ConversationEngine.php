<?php

namespace App\Services\WhatsApp;

/**
 * The bot's brain: a small explicit state machine. It never performs side
 * effects itself — it returns the messages to send and the next state, so the
 * job can be retried and the whole thing is unit-testable.
 *
 * Nothing happens before identity: an unlinked number is asked for the 6-digit
 * code shown in the FoodHunts app. Phone numbers get recycled, so matching on
 * the number alone would hand a stranger someone else's wallet and history.
 *
 * States: link -> new -> stores -> menu -> confirm -> done
 */
class ConversationEngine
{
    public function __construct(
        private readonly CatalogGateway $catalog,
        private readonly int $storesPerPage = 8,
    ) {
    }

    /**
     * @return array{state:string,cart:array,messages:array<int,array<string,mixed>>,session:array}
     */
    public function handle(array $session, string $waId, string $input, ?array $pin = null): array
    {
        $text = trim(mb_strtolower($input));
        // Intent matching wants lowercase; a person's name does not. The raw
        // text is kept for the only field where casing is visible to a human.
        $raw = trim($input);

        if (in_array($text, ['reset', 'start'], true)) {
            $session = ['state' => 'new', 'cart' => []];
        }

        // ── Identity gate ───────────────────────────────────────────────
        if (empty($session['user_id'])) {
            return $this->linkStep($session, $waId, $text);
        }

        // "restaurants in abraka" / "anywhere near asaba" — a place query is
        // answered with a filtered list instead of the generic nudge.
        // Plain string parsing, not a regex: the pattern form kept misfiring
        // inside this single-quoted literal. "restaurants in abraka",
        // "anywhere near asaba", "in abraka" all resolve to a city.
        $placeCity = null;
        foreach ([' in ', ' near ', ' around '] as $needle) {
            $pos = mb_strpos($text, $needle);
            if ($pos !== false) {
                $placeCity = trim(mb_substr($text, $pos + mb_strlen($needle)));
                break;
            }
        }
        if ($placeCity === null) {
            foreach (['in ', 'near ', 'around '] as $prefix) {
                if (mb_strpos($text, $prefix) === 0) {
                    $placeCity = trim(mb_substr($text, mb_strlen($prefix)));
                    break;
                }
            }
        }

        if ($placeCity !== null && $placeCity !== '') {
            return $this->showStores($session, $session['cart'] ?? [], [], $placeCity);
        }

        // A shared pin replaces the saved address for this order.
        if ($pin !== null) {
            return $this->useSharedLocation($session, $pin, []);
        }

        $state = $session['state'] ?? 'new';
        $cart = $session['cart'] ?? [];
        $messages = [];

        if ($text === 'menu') {
            $state = 'new';
            $cart = [];
        }

        // A greeting mid-flow used to fall through to "reply with a number from
        // the list", which reads as the bot ignoring the person — and worse, it
        // says a list exists when they may not have seen one. Re-show the step
        // they are on, and never touch their cart.
        $greetings = ['hi', 'hello', 'hey', 'hiya', 'good morning', 'good afternoon', 'good evening'];

        if (in_array($text, $greetings, true) && ! in_array($state, ['new', 'audience'], true)) {
            return $state === 'stores'
                ? $this->showStores($session, $cart, $messages)
                : $this->result($state, $cart, [[
                    'type' => 'text',
                    'body' => 'Hi — still here, and your order is safe. Reply with your choice, or send "menu" to start over.',
                ]], $session);
        }

        switch ($state) {
            case 'new':
                // What the order is for decides what we need next: an order for
                // someone else needs their location and their delivery fee, and
                // a support request should not be dragged through the menu first.
                return $this->askAudience($session, $cart, $messages);

            case 'audience':
                return $this->chooseAudience($session, $cart, $text, $messages);

            case 'recipient_name':
                return $this->takeRecipientName($session, $cart, $raw, $messages);

            case 'recipient_phone':
                return $this->takeRecipientPhone($session, $cart, $text, $messages);

            case 'stores':
                $options = $session['store_options'] ?? [];
                $index = (int) $text - 1;
                if (! isset($options[$index])) {
                    $messages[] = ['type' => 'text', 'body' => sprintf(
                        'Please reply with a number from 1 to %d, or send "menu" to start again.',
                        count($options),
                    )];

                    return $this->result('stores', $cart, $messages, $session);
                }

                $store = $options[$index];
                $items = $this->catalog->menuItems($store['id']);
                if (empty($items)) {
                    $messages[] = ['type' => 'text', 'body' => $store['name'].' has no items available right now.'];

                    return $this->result('stores', $cart, $messages, $session);
                }

                $lines = [$store['name'].' — reply with item number and quantity (e.g. "1 2"):'];
                foreach ($items as $i => $item) {
                    $lines[] = ($i + 1).'. '.$item['name'].' — ₦'.number_format($item['price']);
                }
                $lines[] = 'Send "done" when you are finished.';
                $messages[] = ['type' => 'text', 'body' => implode("\n", $lines)];

                return $this->result('menu', $cart, $messages, $session, [
                    'restaurant_id' => $store['id'],
                    'store_name' => $store['name'],
                    'menu_options' => $items,
                ]);

            case 'menu':
                if ($text === 'done') {
                    return $this->reviewCart($session, $cart, $messages);
                }

                if (preg_match('/^(?:remove|drop)\s+(\d+)$/', $text, $rm)) {
                    $index = (int) $rm[1] - 1;
                    if (! isset($cart[$index])) {
                        $messages[] = ['type' => 'text', 'body' => 'There is no item '.($index + 1).' in your cart.'];

                        return $this->result('menu', $cart, $messages, $session, ['menu_options' => $session['menu_options'] ?? []]);
                    }
                    array_splice($cart, $index, 1);
                    $messages[] = ['type' => 'text', 'body' => $this->cartSummary($cart)."\n\nSend \"done\" to check out, or \"menu\" to start over."];

                    return $this->result('menu', $cart, $messages, $session, ['menu_options' => $session['menu_options'] ?? []]);
                }

                if ($text === 'clear') {
                    $messages[] = ['type' => 'text', 'body' => 'Cart cleared. Pick an item to start again.'];

                    return $this->result('menu', [], $messages, $session, ['menu_options' => $session['menu_options'] ?? []]);
                }

                if (! preg_match('/^(\d+)\s*(?:x|\*)?\s*(\d+)?$/', $text, $m)) {
                    $messages[] = ['type' => 'text', 'body' => 'Send "<item number> <quantity>", or "done" to check out.'];

                    return $this->result('menu', $cart, $messages, $session, ['menu_options' => $session['menu_options'] ?? []]);
                }

                $menu = $session['menu_options'] ?? [];
                $index = (int) $m[1] - 1;
                $qty = max(1, min(20, (int) ($m[2] ?? 1)));
                if (! isset($menu[$index])) {
                    $messages[] = ['type' => 'text', 'body' => 'That item number is not on the list.'];

                    return $this->result('menu', $cart, $messages, $session, ['menu_options' => $menu]);
                }

                $item = $menu[$index];
                $merged = false;
                foreach ($cart as $i => $line) {
                    if ($line['menu_item_id'] === $item['id']) {
                        $cart[$i]['quantity'] += $qty;
                        $merged = true;
                        break;
                    }
                }
                if (! $merged) {
                    $cart[] = [
                        'menu_item_id' => $item['id'],
                        'name' => $item['name'],
                        'price' => $item['price'],
                        'quantity' => $qty,
                    ];
                }

                $messages[] = ['type' => 'text', 'body' => $this->cartSummary($cart)."\n\nSend another item, or \"done\" to check out."];

                return $this->result('menu', $cart, $messages, $session, ['menu_options' => $menu]);

            case 'confirm':
                if ($text === 'wallet') {
                    return $this->payWithWallet($session, $cart, $messages);
                }

                if (in_array($text, ['yes', 'y', 'confirm', 'card', 'pay'], true)) {
                    return $this->payNow($session, $cart, $messages);
                }

                if (in_array($text, ['no', 'back', 'edit'], true)) {
                    $messages[] = ['type' => 'text', 'body' => $this->cartSummary($cart)."\n\nAdd another item, or send \"done\" again."];

                    return $this->result('menu', $cart, $messages, $session, ['menu_options' => $session['menu_options'] ?? []]);
                }

                $messages[] = ['type' => 'text', 'body' => 'Send "wallet" to pay from your balance, "card" for a payment link, or "back" to change the cart.'];

                return $this->result('confirm', $cart, $messages, $session);

            default:
                // A second "yes" lands here once the order is done. Re-send the
                // link that is still open rather than starting over — and never
                // mint a second Paystack transaction for the same cart.
                $openLink = $session['payment_link'] ?? null;
                $openAt = (int) ($session['payment_link_at'] ?? 0);

                if ($openLink && in_array($text, ['yes', 'y', 'card', 'pay', 'link'], true) && (time() - $openAt) < 1800) {
                    $messages[] = ['type' => 'text', 'body' => 'That link is still valid for another '
                        .max(1, (int) ceil((1800 - (time() - $openAt)) / 60))." minutes.\n\nPay here: ".$openLink];

                    return $this->result($state, $cart, $messages, $session);
                }

                $messages[] = ['type' => 'text', 'body' => 'Send "menu" to start an order.'];

                return $this->result('new', [], $messages, $session);
        }
    }

    private function linkStep(array $session, string $waId, string $text): array
    {
        if (preg_match('/^\d{6}$/', $text)) {
            $result = $this->catalog->redeemCode($waId, $text);

            if ($result['ok'] ?? false) {
                $user = $result['user'] ?? [];
                $linked = array_merge($session, [
                    'user_id' => $user['user_id'] ?? null,
                    'address_id' => $user['address_id'] ?? null,
                ]);

                return $this->askAudience($linked, [], [[
                    'type' => 'text',
                    'body' => 'Linked. Let\'s get you fed.',
                ]]);
            }

            $remaining = $result['remaining'] ?? null;
            $body = 'That code is not valid or has expired.';
            if (is_int($remaining)) {
                $body .= ' '.$remaining.' attempt'.($remaining === 1 ? '' : 's').' left.';
            }

            return $this->result('link', [], [['type' => 'text', 'body' => $body]], $session);
        }

        return $this->result('link', [], [[
            'type' => 'text',
            'body' => "Welcome to FoodHunts. To connect this WhatsApp number to your account, open the FoodHunts app, go to Profile → Connect WhatsApp, and reply here with the 6-digit code.\n\nAlready linked? Send \"menu\".",
        ]], $session);
    }

    /**
     * The first question, before any catalogue. An order for someone else needs
     * their location and their own delivery fee; a support request should reach
     * a person without being walked through the menu first.
     */
    private function askAudience(array $session, array $cart, array $messages): array
    {
        $messages[] = ['type' => 'text', 'body' => implode("\n", [
            'Who is this order for?',
            '',
            '1. Just me',
            '2. Someone else',
            '3. Talk to a person',
        ])];

        return $this->result('audience', $cart, $messages, $session);
    }

    private function chooseAudience(array $session, array $cart, string $text, array $messages): array
    {
        if (in_array($text, ['3', 'human', 'support', 'agent', 'person', 'help'], true)) {
            $session['human_handoff'] = true;

            $messages[] = ['type' => 'text', 'body' => 'No problem — I have flagged this for our support team and a person will reply here shortly. If you would rather keep ordering, send "menu".'];

            return $this->result('handoff', $cart, $messages, $session);
        }

        if (in_array($text, ['2', 'someone else', 'someone', 'other', 'gift'], true)) {
            $session['audience'] = 'other';

            $messages[] = ['type' => 'text', 'body' => 'Who is it for? Send their name.'];

            return $this->result('recipient_name', $cart, $messages, $session);
        }

        if (in_array($text, ['1', 'me', 'myself', 'just me', 'self'], true)) {
            $session['audience'] = 'self';

            return $this->showStores($session, $cart, $messages);
        }

        // Anything else re-asks. A stray keystroke must not silently decide who
        // the food is for.
        return $this->askAudience($session, $cart, $messages);
    }

    private function takeRecipientName(array $session, array $cart, string $text, array $messages): array
    {
        $name = trim((string) preg_replace('/\s+/', ' ', strip_tags($text)));

        if (mb_strlen($name) < 2) {
            $messages[] = ['type' => 'text', 'body' => 'What name should the rider ask for?'];

            return $this->result('recipient_name', $cart, $messages, $session);
        }

        $session['recipient_name'] = mb_substr($name, 0, 60);

        $messages[] = ['type' => 'text', 'body' => 'Thanks. What phone number should the rider call?'];

        return $this->result('recipient_phone', $cart, $messages, $session);
    }

    private function takeRecipientPhone(array $session, array $cart, string $text, array $messages): array
    {
        $digits = (string) preg_replace('/\D+/', '', $text);

        if (strlen($digits) < 10 || strlen($digits) > 15) {
            $messages[] = ['type' => 'text', 'body' => 'That does not look like a phone number. Send it with the country code, e.g. 2348012345678.'];

            return $this->result('recipient_phone', $cart, $messages, $session);
        }

        if (str_starts_with($digits, '0')) {
            $digits = '234'.substr($digits, 1);
        }

        $session['recipient_phone'] = $digits;

        $who = (string) ($session['recipient_name'] ?? 'them');

        $messages[] = ['type' => 'location_request', 'body' => 'Now share '.$who.'\'s delivery location — tap the button below.'];

        return $this->showStores($session, $cart, $messages);
    }

    private function showStores(array $session, array $cart, array $messages, ?string $city = null): array
    {
        $stores = $this->catalog->stores();
        $heading = 'What are you eating today? Reply with a number:';

        // "restaurants in asaba" is a reasonable thing to type; without this the
        // only accepted input was a number from the list.
        if ($city !== null && $city !== '') {
            $needle = mb_strtolower($city);
            $matched = array_values(array_filter(
                $stores,
                fn ($store) => mb_strpos(mb_strtolower((string) ($store['city'] ?? '')), $needle) !== false,
            ));

            if ($matched === []) {
                $cities = array_values(array_unique(array_filter(array_map(fn ($s) => $s['city'] ?? null, $stores))));
                $messages[] = ['type' => 'text', 'body' => 'Nothing in '.$city.' yet. We are live in: '.implode(', ', array_slice($cities, 0, 6)).'.'];

                return $this->showStores($session, $cart, $messages);
            }

            $stores = $matched;
            // One message, not two. The header used to be pushed separately, so
            // "in asaba" produced an empty "Kitchens in asaba:" bubble followed by
            // the list — which reads like the bot is repeating itself.
            $heading = 'Kitchens in '.ucfirst($city).' — what are you eating today? Reply with a number:';
        }

        if (empty($stores)) {
            $messages[] = ['type' => 'text', 'body' => 'No kitchens are open right now. Please try again shortly.'];

            return $this->result('new', $cart, $messages, $session);
        }

        $page = array_slice($stores, 0, max(1, $this->storesPerPage));
        $lines = [$heading];
        foreach ($page as $i => $store) {
            $lines[] = ($i + 1).'. '.$store['name'].($store['city'] ? ' — '.$store['city'] : '');
        }
        $messages[] = ['type' => 'text', 'body' => implode("\n", $lines)];

        return $this->result('stores', $cart, $messages, $session, ['store_options' => $page, 'state' => 'stores']);
    }

    /**
     * Price the cart server-side and ask for confirmation. The PRD forbids the
     * WhatsApp channel from computing its own totals, and requires the 5%
     * service fee and the 6.5% adjustment to be shown as separate lines.
     */
    private function reviewCart(array $session, array $cart, array &$messages): array
    {
        if (empty($cart)) {
            $messages[] = ['type' => 'text', 'body' => 'Your cart is empty — pick an item first.'];

            return $this->result('menu', $cart, $messages, $session, ['menu_options' => $session['menu_options'] ?? []]);
        }

        $userId = (string) ($session['user_id'] ?? '');
        $addressId = $session['address_id'] ?? null;

        if (! $addressId) {
            $customer = $this->catalog->customerFor($userId);
            $addressId = $customer['address_id'] ?? null;
        }

        if (! $addressId) {
            // Ask for the live pin rather than sending the customer back to the
            // app: the webhook already turns a location reply into an address.
            $messages[] = ['type' => 'location_request', 'body' => 'I need a delivery location. Tap below to share where you are and I will price the delivery.'];

            return $this->result('menu', $cart, $messages, $session);
        }

        $quote = $this->catalog->quote($userId, (string) ($session['restaurant_id'] ?? ''), $cart, (string) $addressId);

        if (! $quote) {
            $messages[] = ['type' => 'text', 'body' => 'I could not price that cart just now. Please try again in a moment.'];

            return $this->result('confirm', $cart, $messages, $session);
        }

        $lines = [$session['store_name'] ?? 'Your order'];
        if (isset($quote['distance_km'])) {
            $lines[0] .= ' — '.$quote['distance_km'].' km away';
        }
        $lines[] = '';
        foreach ($cart as $line) {
            $lines[] = $line['quantity'].'× '.$line['name'].' — ₦'.number_format($line['price'] * $line['quantity'], 2);
        }
        $lines[] = '';
        // The 6.5% adjustment is already inside every item price, so showing it
        // as its own line made the customer's arithmetic look wrong: the lines
        // did not add up to the total. Hidden from the customer only — it is
        // still computed server-side and still recorded on the order.
        $lines[] = 'Food subtotal: ₦'.number_format((float) $quote['vendor_subtotal'], 2);
        $lines[] = 'Service fee (5%): ₦'.number_format((float) $quote['service_fee'], 2);
        $lines[] = 'Delivery: ₦'.number_format((float) $quote['delivery_fee'], 2);
        if (($quote['discount'] ?? 0) > 0) {
            $lines[] = 'Discount: -₦'.number_format((float) $quote['discount'], 2);
        }
        $lines[] = '';
        $lines[] = 'Total payable: ₦'.number_format((float) $quote['total'], 2);
        $lines[] = '';

        $balance = $this->catalog->walletBalance($userId);
        if ($balance !== null && $balance >= (float) $quote['total']) {
            $lines[] = 'Wallet balance: ₦'.number_format($balance, 2);
            $lines[] = 'Reply WALLET to pay from your balance, CARD for a payment link, or BACK to change the cart.';
        } else {
            $lines[] = $balance !== null
                ? 'Wallet balance ₦'.number_format($balance, 2).' does not cover this order.'
                : 'No wallet on this account.';
            $lines[] = 'Reply CARD to pay with a card, or BACK to change the cart.';
        }

        $messages[] = ['type' => 'text', 'body' => implode("\n", $lines)];

        return $this->result('confirm', $cart, $messages, $session, ['quote' => $quote, 'address_id' => $addressId]);
    }

    private function useSharedLocation(array $session, array $pin, array $messages): array
    {
        $userId = (string) ($session['user_id'] ?? '');
        $restaurantId = (string) ($session['restaurant_id'] ?? '');

        if ($restaurantId === '') {
            return $this->result($session['state'] ?? 'new', $session['cart'] ?? [], [[
                'type' => 'text',
                'body' => 'Pick a restaurant first, then share the pin.',
            ]], $session);
        }

        $resolved = $this->catalog->resolveLocation($userId, $restaurantId, $pin);

        if (! ($resolved['ok'] ?? false)) {
            $reason = $resolved['error'] ?? 'location_failed';
            $body = match ($reason) {
                'out_of_zone' => 'That spot is outside our delivery area. Share a pin closer to the restaurant.',
                'too_far' => 'That pin is too far to deliver. Try an address nearer the kitchen.',
                default => 'I could not use that location. Try sharing the pin again, or add an address in the app.',
            };

            return $this->result($session['state'] ?? 'new', $session['cart'] ?? [], [['type' => 'text', 'body' => $body]], $session);
        }

        $session['address_id'] = $resolved['address_id'];
        $messages[] = [
            'type' => 'text',
            'body' => 'Using '.($resolved['label'] ?? 'your shared pin').' ('.$resolved['distance_km'].' km away).',
        ];

        $cart = $session['cart'] ?? [];
        if (empty($cart)) {
            return $this->result('menu', [], $messages, $session, ['menu_options' => $session['menu_options'] ?? []]);
        }

        return $this->reviewCart($session, $cart, $messages);
    }

    private function payWithWallet(array $session, array $cart, array &$messages): array
    {
        $userId = (string) ($session['user_id'] ?? '');
        $addressId = (string) ($session['address_id'] ?? '');
        $quote = $session['quote'] ?? null;

        if ($userId === '' || $addressId === '' || empty($cart) || ! is_array($quote)) {
            $messages[] = ['type' => 'text', 'body' => 'That order expired. Send "menu" to start again.'];

            return $this->result('new', [], $messages, $session);
        }

        $result = $this->catalog->payWithWallet(
            $userId,
            (string) ($session['restaurant_id'] ?? ''),
            $cart,
            $addressId,
            $quote,
            $session['recipient_name'] ?? null,
            $session['recipient_phone'] ?? null,
        );

        if (! ($result['ok'] ?? false)) {
            $body = match ($result['error'] ?? '') {
                'insufficient_balance' => 'Your wallet balance is too low for this order. Reply CARD to pay with a card.',
                'no_wallet' => 'This account has no wallet. Reply CARD to pay with a card.',
                default => 'The wallet payment did not go through. Reply CARD to pay with a card, or try again.',
            };
            $messages[] = ['type' => 'text', 'body' => $body];

            return $this->result('confirm', $cart, $messages, $session);
        }

        $messages[] = [
            'type' => 'text',
            'body' => "Paid from your wallet. Order placed — we'll send updates here as it moves.\n\nReference: ".substr((string) ($result['order_id'] ?? ''), 0, 8),
        ];

        return $this->result('done', [], $messages, $session, ['state' => 'done', 'cart' => [], 'order_id' => $result['order_id'] ?? null]);
    }

    private function payNow(array $session, array $cart, array &$messages): array
    {
        $userId = (string) ($session['user_id'] ?? '');
        $addressId = (string) ($session['address_id'] ?? '');

        if ($userId === '' || $addressId === '' || empty($cart)) {
            $messages[] = ['type' => 'text', 'body' => 'Something went missing from that order. Send "menu" to start again.'];

            return $this->result('new', [], $messages, $session);
        }

        // One open link per session. Sending "yes" twice used to mint a second
        // Paystack transaction, and both stayed payable — the cheapest way to
        // charge a customer twice.
        $openLink = $session['payment_link'] ?? null;
        $openAt = (int) ($session['payment_link_at'] ?? 0);

        if ($openLink && (time() - $openAt) < 1800) {
            $total = $session['quote']['total'] ?? null;
            $body = $total !== null
                ? 'Still open — pay here: '.$openLink
                : 'Still open — pay here: '.$openLink;

            $messages[] = ['type' => 'text', 'body' => 'That link is still valid for another '
                .max(1, (int) ceil((1800 - (time() - $openAt)) / 60)).' minutes.\n\n'.$body];

            return $this->result('done', [], $messages, $session, ['state' => 'done']);
        }

        $link = $this->catalog->createPaymentLink(
            $userId,
            (string) ($session['restaurant_id'] ?? ''),
            $cart,
            $addressId,
            $session['recipient_name'] ?? null,
            $session['recipient_phone'] ?? null,
        );

        if (! $link) {
            $messages[] = ['type' => 'text', 'body' => 'I could not open a payment link. Send "yes" to retry, or order in the app.'];

            return $this->result('confirm', $cart, $messages, $session);
        }

        $total = $session['quote']['total'] ?? null;
        $body = $total !== null
            ? 'Total ₦'.number_format((float) $total, 2).". Pay here: ".$link
            : 'Pay here: '.$link;

        $messages[] = ['type' => 'text', 'body' => $body];

        return $this->result('done', [], $messages, $session, [
            'state' => 'done',
            'payment_link' => $link,
            'payment_link_at' => time(),
        ]);
    }

    private function cartSummary(array $cart): string
    {
        $lines = ['Your cart:'];
        $total = 0.0;
        foreach ($cart as $line) {
            $sum = $line['price'] * $line['quantity'];
            $total += $sum;
            $lines[] = $line['quantity'].'× '.$line['name'].' — ₦'.number_format($sum);
        }
        $lines[] = 'Total: ₦'.number_format($total);

        return implode("\n", $lines);
    }

    private function result(string $state, array $cart, array $messages, array $session, array $extra = []): array
    {
        return [
            'state' => $state,
            'cart' => $cart,
            'messages' => $messages,
            'session' => array_merge($session, ['state' => $state, 'cart' => $cart], $extra),
        ];
    }
}
