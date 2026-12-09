<?php

namespace App\Services\WhatsApp;

/**
 * The restaurant side of the chat: a partner desk that sits next to the
 * customer engine and never mixes with it.
 *
 * Same discipline as ConversationEngine — no network here. It reads the orders
 * the caller already loaded, asks the StoreGateway to move one, and returns the
 * copy to send. That keeps every branch unit-testable without WhatsApp, a queue
 * or a database, and a retried job cannot half-apply an action.
 *
 * Commands: ORDERS · ACCEPT · PREPARING · READY · REJECT · DETAILS · HELP
 */
class StoreDesk
{
    public function __construct(private readonly StoreGateway $orders) {}

    /**
     * @param  array<string,mixed>  $store
     * @param  array<int, array<string,mixed>>  $liveOrders
     * @param  array<string,mixed>  $session
     * @return array{handled:bool,messages:array<int, array<string,mixed>>,session:array<string,mixed>}
     */
    public function handle(array $store, array $liveOrders, array $session, string $input): array
    {
        $text = trim($input);
        $lower = mb_strtolower($text);

        // A button press carries the order id, which is unambiguous.
        if (preg_match('/^ord:([A-Za-z0-9\-]{6,}):([a-z_]+)$/', $text, $m) === 1) {
            return $this->act($store, $liveOrders, $session, $m[2], $m[1], null);
        }

        // A store that was asked why it is rejecting an order answers with free
        // text; that answer is the reason, not a new command.
        $pendingReject = $session['store_reject'] ?? null;
        if (is_array($pendingReject) && ! $this->looksLikeCommand($lower)) {
            $session = $this->without($session, 'store_reject');

            if (in_array($lower, ['cancel', 'no', 'stop'], true)) {
                return $this->reply($session, 'Reject cancelled — the order is untouched.',
                    [[
                        'id' => 'ord:'.$pendingReject['order_id'].':accept',
                        'title' => 'Accept instead',
                    ]]);
            }

            return $this->act($store, $liveOrders, $session, 'reject', (string) $pendingReject['order_id'], $text);
        }

        if (preg_match('/^(accept|accepted|confirm|preparing|prepare|prep|ready|reject|orders|status|details|help)\b\s*(.*)$/', $lower, $m) !== 1) {
            // "menu" is not a partner command: it hands the number back to the
            // customer engine so a store owner can still order their own food.
            // A half-finished reject must not swallow the next customer message.
            if (isset($session['store_reject'])) {
                $session = $this->without($session, 'store_reject');
            }

            return ['handled' => false, 'messages' => [], 'session' => $session];
        }

        $command = $m[1];
        // "ready for pickup" is what a person types; the filler words are not
        // an order reference.
        $argument = trim((string) preg_replace('/\b(for|pickup|pick|up|now|please|order)\b/i', ' ', $m[2]));

        return match ($command) {
            'accept', 'accepted', 'confirm' => $this->act($store, $liveOrders, $session, 'accept', $argument, null),
            'preparing', 'prepare', 'prep' => $this->act($store, $liveOrders, $session, 'preparing', $argument, null),
            'ready' => $this->act($store, $liveOrders, $session, 'ready', $argument, null),
            'reject' => $this->reject($store, $liveOrders, $session, $argument),
            'details' => $this->details($store, $liveOrders, $session, $argument),
            'orders', 'status' => $this->listOrders($store, $liveOrders, $session),
            default => $this->help($store, $session),
        };
    }

    /** The partner menu, sent to a store number that has nothing in flight. */
    public function welcome(array $store, array $liveOrders, array $session): array
    {
        if ($liveOrders !== []) {
            return $this->listOrders($store, $liveOrders, $session);
        }

        $messages = [[
            'type' => 'text',
            'body' => $store['name']." partner desk.\n\n"
                ."New orders arrive here and you can accept them, mark them preparing and mark them ready for pickup without opening the app.\n\n"
                .'Reply HELP for the commands.',
        ]];

        return ['handled' => true, 'messages' => $messages, 'session' => $session];
    }

    private function looksLikeCommand(string $lower): bool
    {
        return preg_match('/^(accept|accepted|confirm|preparing|prepare|prep|ready|reject|orders|status|details|help|menu)\b/', $lower) === 1;
    }

    // ── Actions ────────────────────────────────────────────────────────────

    private function act(array $store, array $liveOrders, array $session, string $action, string $argument, ?string $note): array
    {
        $target = $this->resolve($store, $liveOrders, $argument);

        if ($target['error'] === 'ambiguous') {
            return $this->listOrders($store, $target['orders'], $session, sprintf(
                'Which order? Reply %s 1, %s 2 — the numbers below are live right now.',
                strtoupper($action),
                strtoupper($action),
            ));
        }

        if ($target['error'] === 'none') {
            return $this->reply($session, 'No live order to '.$this->verb($action).'. Reply ORDERS to see what is open.');
        }

        if ($target['error'] !== null || $target['order'] === null) {
            return $this->reply($session, 'I could not find that order for '.$store['name'].'. Reply ORDERS to see the live ones.');
        }

        $order = $target['order'];
        $result = $this->orders->advance((string) $store['id'], (string) $order['id'], $action, $note);

        if (! ($result['ok'] ?? false)) {
            $status = (string) ($result['status'] ?? $order['status']);

            $message = match ($result['error'] ?? '') {
                'bad_state' => $status === 'pending' && $action !== 'accept'
                    // The store skipped the first step; name the one that works
                    // instead of a nudge it cannot act on.
                    ? sprintf('Order #%s is still new — accept it first, then it can be prepared.', $order['ref'])
                    : sprintf(
                        'Order #%s is already %s — nothing to do. Reply ORDERS to see the rest.',
                        $order['ref'],
                        $this->label($status),
                    ),
                'not_found' => sprintf('Order #%s is not one of yours.', $order['ref']),
                default => 'That did not go through. Try again, or open the store app.',
            };

            return $this->reply($session, $message);
        }

        $status = (string) ($result['status'] ?? $order['status']);

        return match ($action) {
            'accept' => $this->reply($session, $this->accepted($order), [
                ['id' => 'ord:'.$order['id'].':preparing', 'title' => 'Start preparing'],
                ['id' => 'ord:'.$order['id'].':ready', 'title' => 'Ready for pickup'],
            ]),
            'preparing' => $this->reply($session, sprintf(
                "👨🏾‍🍳 #%s is now preparing (\u{20A6}%s · %s).\n\nTap READY when the food is packed.",
                $order['ref'],
                number_format($order['total']),
                $this->itemCount($order),
            ), [
                ['id' => 'ord:'.$order['id'].':ready', 'title' => 'Ready for pickup'],
            ]),
            'ready' => $this->reply($session, $this->readyCopy($order, $status, (bool) ($result['degraded'] ?? false))),
            'reject' => $this->reply($session, sprintf(
                'Order #%s rejected. The customer and support have been told through the order timeline.',
                $order['ref'],
            )),
            default => $this->reply($session, 'Done.'),
        };
    }

    private function reject(array $store, array $liveOrders, array $session, string $argument): array
    {
        $target = $this->resolve($store, $liveOrders, $argument);

        if ($target['order'] === null) {
            return $target['error'] === 'ambiguous'
                ? $this->listOrders($store, $target['orders'], $session, 'Which order are you rejecting? Reply REJECT 1 or REJECT 2.')
                : $this->reply($session, 'No live order to reject.');
        }

        $order = $target['order'];
        $session['store_reject'] = ['order_id' => (string) $order['id'], 'ref' => $order['ref']];

        return $this->reply($session, sprintf(
            "Why is order #%s being rejected? Send one short reason — it goes on the order timeline.\n\nReply CANCEL to keep the order.",
            $order['ref'],
        ));
    }

    private function details(array $store, array $liveOrders, array $session, string $argument): array
    {
        $target = $this->resolve($store, $liveOrders, $argument);

        if ($target['order'] === null) {
            return $this->listOrders($store, $liveOrders, $session);
        }

        return $this->reply($session, $this->card($target['order']));
    }

    private function listOrders(array $store, array $orders, array $session, ?string $heading = null): array
    {
        if ($orders === []) {
            return $this->reply($session, 'No live orders for '.$store['name'].' right now. I will message you the moment one lands.');
        }

        $lines = [$heading ?? ($store['name'].' — '.count($orders).' live order'.(count($orders) === 1 ? '' : 's').':'), ''];

        foreach (array_values($orders) as $i => $order) {
            $lines[] = sprintf(
                '%d. #%s · %s · ₦%s · %s (%s)',
                $i + 1,
                $order['ref'],
                $this->label((string) $order['status']),
                number_format((float) $order['total']),
                $order['customer']['name'] ?? 'Customer',
                $this->itemCount($order),
            );
        }

        $lines[] = '';
        $lines[] = count($orders) === 1
            ? 'Reply ACCEPT, PREPARING or READY — or tap the buttons on the order message.'
            : 'Reply with the number: ACCEPT 1, PREPARING 2, READY 3.';

        return $this->reply($session, implode("\n", $lines));
    }

    private function help(array $store, array $session): array
    {
        return $this->reply($session, implode("\n", [
            $store['name'].' partner desk — commands:',
            '',
            'ORDERS — live orders',
            'ACCEPT <number|ref> — accept a new order',
            'PREPARING <number|ref> — start cooking',
            'READY <number|ref> — order is packed, ready for pickup',
            'REJECT <number|ref> — refuse an order (with a reason)',
            'DETAILS <number|ref> — customer, address and items',
            'MENU — order food yourself as a customer',
        ]));
    }

    // ── Resolution ─────────────────────────────────────────────────────────

    /**
     * @return array{order:?array<string,mixed>,orders:array<int,array<string,mixed>>,error:?string}
     */
    private function resolve(array $store, array $liveOrders, string $argument): array
    {
        $argument = trim($argument);

        if ($argument === '') {
            if (count($liveOrders) === 1) {
                return ['order' => $liveOrders[0], 'orders' => $liveOrders, 'error' => null];
            }

            return [
                'order' => null,
                'orders' => $liveOrders,
                'error' => $liveOrders === [] ? 'none' : 'ambiguous',
            ];
        }

        // A position in the list the store is looking at.
        if (ctype_digit($argument)) {
            $index = (int) $argument - 1;

            return isset(array_values($liveOrders)[$index])
                ? ['order' => array_values($liveOrders)[$index], 'orders' => $liveOrders, 'error' => null]
                : ['order' => null, 'orders' => $liveOrders, 'error' => 'not_found'];
        }

        // The 8-character reference printed on every message.
        foreach ($liveOrders as $order) {
            if (strcasecmp((string) $order['ref'], $argument) === 0) {
                return ['order' => $order, 'orders' => $liveOrders, 'error' => null];
            }
        }

        // A full id (button payload) that is still in the live list.
        foreach ($liveOrders as $order) {
            if (strcasecmp((string) $order['id'], $argument) === 0) {
                return ['order' => $order, 'orders' => $liveOrders, 'error' => null];
            }
        }

        // A full id (button payload). The order may have left the live list in
        // the seconds between the message and the tap, so ask the platform.
        if (preg_match('/^[A-Za-z0-9\-]{16,}$/', $argument) === 1) {
            $order = $this->orders->orderFor((string) $store['id'], $argument);

            return $order === null
                ? ['order' => null, 'orders' => $liveOrders, 'error' => 'not_found']
                : ['order' => $order, 'orders' => $liveOrders, 'error' => null];
        }

        return ['order' => null, 'orders' => $liveOrders, 'error' => 'not_found'];
    }

    // ── Copy ───────────────────────────────────────────────────────────────

    private function accepted(array $order): string
    {
        return sprintf(
            "✅ Order #%s accepted.\n\n%s\n\nTotal ₦%s · %s\n%s\n\nStart preparing, and tap READY when it is packed.",
            $order['ref'],
            $this->itemsBlock($order),
            number_format((float) $order['total']),
            $order['payment'],
            $this->deliveryBlock($order),
        );
    }

    /** The order card — what the kitchen needs and nothing else. */
    public function card(array $order, int $maxItems = 8, bool $withHeading = true): string
    {
        $lines = array_filter([
            $withHeading ? sprintf('Order #%s · %s', $order['ref'], $this->label((string) $order['status'])) : null,
            $this->itemsBlock($order, $maxItems),
            '',
            'Total ₦'.number_format((float) $order['total']).' · '.$order['payment'],
            $this->deliveryBlock($order),
        ], fn ($l) => $l !== null);

        if (! empty($order['note'])) {
            $lines[] = 'Note: '.$order['note'];
        }

        return implode("\n", array_filter($lines, fn ($l) => $l !== null));
    }

    private function readyCopy(array $order, string $status, bool $degraded): string
    {
        if ($degraded) {
            return sprintf(
                "🛍️ Order #%s is packed and marked ready for pickup.\n\nHeads up: your dashboard has no 'ready' status yet, so the order stays in preparing with a ready note on the timeline.",
                $order['ref'],
            );
        }

        // "is ready for pickup (ready for pickup)" reads as a bot glitch, and
        // the platform has no handover code — do not invent one.
        $label = $this->label($status);
        $suffix = $label === 'ready for pickup' ? '' : ' ('.$label.')';

        return sprintf(
            '🛍️ Order #%s is ready for pickup%s. Hand it to the rider when they arrive.',
            $order['ref'],
            $suffix,
        );
    }

    private function itemsBlock(array $order, int $maxItems = 8): string
    {
        $lines = [];
        foreach (array_slice((array) $order['items'], 0, $maxItems) as $item) {
            $lines[] = sprintf(
                '%d× %s — ₦%s',
                (int) $item['quantity'],
                $item['name'],
                number_format(((float) $item['price']) * ((int) $item['quantity'])),
            );
        }

        if (count((array) $order['items']) > $maxItems) {
            $lines[] = '…and '.(count((array) $order['items']) - $maxItems).' more';
        }

        return implode("\n", $lines);
    }

    private function deliveryBlock(array $order): string
    {
        $lines = [];

        $name = $order['customer']['name'] ?? null;
        $phone = $order['customer']['phone'] ?? null;
        $lines[] = 'Customer: '.($name ?? 'FoodHunts customer').($phone ? ' · '.$phone : '');

        $recipient = $order['recipient'] ?? [];
        if (! empty($recipient['name']) || ! empty($recipient['phone'])) {
            $lines[] = 'For: '.trim(((string) ($recipient['name'] ?? '')).' '.((string) ($recipient['phone'] ?? '')));
        }

        if (! empty($order['address'])) {
            $lines[] = 'Deliver to: '.$order['address'];
        }

        return implode("\n", $lines);
    }

    private function itemCount(array $order): string
    {
        $count = 0;
        foreach ((array) $order['items'] as $item) {
            $count += (int) $item['quantity'];
        }

        return $count.' item'.($count === 1 ? '' : 's');
    }

    private function label(string $status): string
    {
        return match ($status) {
            'pending' => 'new',
            'confirmed' => 'accepted',
            'preparing' => 'preparing',
            'ready_for_pickup', 'ready' => 'ready for pickup',
            'out_for_delivery' => 'out for delivery',
            'delivered' => 'delivered',
            'rejected' => 'rejected',
            'cancelled' => 'cancelled',
            default => str_replace('_', ' ', $status),
        };
    }

    private function verb(string $action): string
    {
        return match ($action) {
            'accept' => 'accept',
            'preparing' => 'move to preparing',
            'ready' => 'mark ready',
            'reject' => 'reject',
            default => 'update',
        };
    }

    private function reply(array $session, string $body, array $buttons = []): array
    {
        $message = $buttons === []
            ? ['type' => 'text', 'body' => $body]
            : ['type' => 'buttons', 'body' => $body, 'buttons' => array_slice($buttons, 0, 3)];

        return ['handled' => true, 'messages' => [$message], 'session' => $session];
    }

    private function without(array $session, string $key): array
    {
        unset($session[$key]);

        return $session;
    }
}
