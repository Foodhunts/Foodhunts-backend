<?php

namespace App\Services\WhatsApp;

/**
 * The bot's brain: a small explicit state machine. It never performs side
 * effects itself — it returns the messages to send and the next state, so the
 * job can be retried and the whole thing is unit-testable.
 *
 * States: new -> stores -> menu -> confirm -> paying -> done
 */
class ConversationEngine
{
    public function __construct(
        private readonly CatalogGateway $catalog,
        private readonly int $storesPerPage = 8,
    ) {
    }

    /**
     * @param  array{state?:string,restaurant_id?:?string,store_name?:?string,cart?:array,address_id?:?string,user_id?:?string}  $session
     * @return array{state:string,cart:array,messages:array<int,array<string,mixed>>,session:array}
     */
    public function handle(array $session, string $waId, string $input): array
    {
        $state = $session['state'] ?? 'new';
        $cart = $session['cart'] ?? [];
        $text = trim(mb_strtolower($input));
        $messages = [];

        if (in_array($text, ['reset', 'start', 'hi', 'hello', 'menu'], true) && $state !== 'new') {
            $state = 'new';
            $cart = [];
        }

        switch ($state) {
            case 'new':
                $stores = $this->catalog->stores();
                if (empty($stores)) {
                    $messages[] = ['type' => 'text', 'body' => 'No kitchens are open right now. Please try again shortly.'];

                    return $this->result('new', $cart, $messages, $session);
                }

                $lines = ["What are you eating today? Reply with a number:"];
                $page = array_slice($stores, 0, max(1, $this->storesPerPage));
                foreach ($page as $i => $store) {
                    $lines[] = ($i + 1).'. '.$store['name'].($store['city'] ? ' — '.$store['city'] : '');
                }
                $messages[] = ['type' => 'text', 'body' => implode("\n", $lines)];

                return $this->result('stores', $cart, $messages, $session, ['store_options' => $page]);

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
                    return $this->beginCheckout($session, $waId, $cart, $messages);
                }

                if (! preg_match('/^(\d+)\s*(?:x|\*)?\s*(\d+)?$/', $text, $m)) {
                    $messages[] = ['type' => 'text', 'body' => 'Send "<item number> <quantity>", or "done" to check out.'];

                    return $this->result('menu', $cart, $messages, $session);
                }

                $menu = $session['menu_options'] ?? [];
                $index = (int) $m[1] - 1;
                $qty = max(1, min(20, (int) ($m[2] ?? 1)));
                if (! isset($menu[$index])) {
                    $messages[] = ['type' => 'text', 'body' => 'That item number is not on the list.'];

                    return $this->result('menu', $cart, $messages, $session);
                }

                $item = $menu[$index];
                $merged = false;
                foreach ($cart as $index => $line) {
                    if ($line['menu_item_id'] === $item['id']) {
                        $cart[$index]['quantity'] += $qty;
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

                return $this->result('menu', $cart, $messages, $session);

            case 'confirm':
                if (in_array($text, ['yes', 'y', 'confirm'], true)) {
                    return $this->beginCheckout($session, $waId, $cart, $messages);
                }

                $messages[] = ['type' => 'text', 'body' => 'Send "yes" to continue, or "reset" to start over.'];

                return $this->result('confirm', $cart, $messages, $session);

            default:
                $messages[] = ['type' => 'text', 'body' => 'Send "menu" to start an order.'];

                return $this->result('new', [], $messages, $session);
        }
    }

    private function beginCheckout(array $session, string $waId, array $cart, array &$messages): array
    {
        if (empty($cart)) {
            $messages[] = ['type' => 'text', 'body' => 'Your cart is empty — pick an item first.'];

            return $this->result('menu', $cart, $messages, $session);
        }

        $customer = $this->catalog->customerFor($waId);
        if (! $customer || empty($customer['address_id'])) {
            $messages[] = ['type' => 'text', 'body' => 'I need a delivery address first. Add one in the FoodHunts app, then send "menu" here.'];

            return $this->result('menu', $cart, $messages, $session);
        }

        $link = $this->catalog->createPaymentLink(
            $waId,
            (string) ($session['restaurant_id'] ?? ''),
            $cart,
            (string) $customer['address_id'],
        );

        if (! $link) {
            $messages[] = ['type' => 'text', 'body' => 'I could not open a payment link. Please try again, or order in the app.'];

            return $this->result('confirm', $cart, $messages, $session);
        }

        $messages[] = ['type' => 'text', 'body' => $this->cartSummary($cart)."\n\nPay here to confirm: ".$link];

        return $this->result('done', [], $messages, $session, ['cart' => [], 'payment_link' => $link]);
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
            // The session carries its own state so the caller can persist it
            // directly without rebuilding the array.
            'session' => array_merge($session, ['state' => $state, 'cart' => $cart], $extra),
        ];
    }
}
