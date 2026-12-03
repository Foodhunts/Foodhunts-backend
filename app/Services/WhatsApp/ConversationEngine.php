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
    public function handle(array $session, string $waId, string $input): array
    {
        $text = trim(mb_strtolower($input));

        if (in_array($text, ['reset', 'start'], true)) {
            $session = ['state' => 'new', 'cart' => []];
        }

        // ── Identity gate ───────────────────────────────────────────────
        if (empty($session['user_id'])) {
            return $this->linkStep($session, $waId, $text);
        }

        $state = $session['state'] ?? 'new';
        $cart = $session['cart'] ?? [];
        $messages = [];

        if ($text === 'menu') {
            $state = 'new';
            $cart = [];
        }

        switch ($state) {
            case 'new':
                return $this->showStores($session, $cart, $messages);

            case 'stores':
                $options = $session['store_options'] ?? [];
                $index = (int) $text - 1;
                if (! isset($options[$index])) {
                    $messages[] = ['type' => 'text', 'body' => 'Please reply with a number from the list, or send "menu" to start again.'];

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
                    return $this->beginCheckout($session, $cart, $messages);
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
                if (in_array($text, ['yes', 'y', 'confirm'], true)) {
                    return $this->beginCheckout($session, $cart, $messages);
                }

                $messages[] = ['type' => 'text', 'body' => 'Send "yes" to continue, or "reset" to start over.'];

                return $this->result('confirm', $cart, $messages, $session);

            default:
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
                $messages = [['type' => 'text', 'body' => 'Linked. Let\'s get you fed.']];

                return $this->showStores(
                    array_merge($session, ['user_id' => $user['user_id'] ?? null, 'address_id' => $user['address_id'] ?? null]),
                    [],
                    $messages,
                );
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

    private function showStores(array $session, array $cart, array $messages): array
    {
        $stores = $this->catalog->stores();
        if (empty($stores)) {
            $messages[] = ['type' => 'text', 'body' => 'No kitchens are open right now. Please try again shortly.'];

            return $this->result('new', $cart, $messages, $session);
        }

        $page = array_slice($stores, 0, max(1, $this->storesPerPage));
        $lines = ['What are you eating today? Reply with a number:'];
        foreach ($page as $i => $store) {
            $lines[] = ($i + 1).'. '.$store['name'].($store['city'] ? ' — '.$store['city'] : '');
        }
        $messages[] = ['type' => 'text', 'body' => implode("\n", $lines)];

        return $this->result('stores', $cart, $messages, $session, ['store_options' => $page, 'state' => 'stores']);
    }

    private function beginCheckout(array $session, array $cart, array &$messages): array
    {
        if (empty($cart)) {
            $messages[] = ['type' => 'text', 'body' => 'Your cart is empty — pick an item first.'];

            return $this->result('menu', $cart, $messages, $session);
        }

        $userId = (string) ($session['user_id'] ?? '');
        $addressId = $session['address_id'] ?? null;

        if (! $addressId) {
            $customer = $this->catalog->customerFor($userId);
            $addressId = $customer['address_id'] ?? null;
        }

        if (! $addressId) {
            $messages[] = ['type' => 'text', 'body' => 'I need a delivery address first. Add one in the FoodHunts app, then send "menu" here.'];

            return $this->result('menu', $cart, $messages, $session);
        }

        $link = $this->catalog->createPaymentLink(
            $userId,
            (string) ($session['restaurant_id'] ?? ''),
            $cart,
            (string) $addressId,
        );

        if (! $link) {
            $messages[] = ['type' => 'text', 'body' => 'I could not open a payment link. Please try again, or order in the app.'];

            return $this->result('confirm', $cart, $messages, $session);
        }

        $messages[] = ['type' => 'text', 'body' => $this->cartSummary($cart)."\n\nPay here to confirm: ".$link];

        return $this->result('done', [], $messages, $session, ['state' => 'done']);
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
