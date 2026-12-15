<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Log;

/**
 * Tells the kitchen about a paid order.
 *
 * The order itself is created by the platform's payment path, so this does not
 * hook order creation — it sweeps for paid orders that no store number has been
 * told about yet, which means a store that links its number late still receives
 * the orders still waiting (within the lookback window).
 *
 * Idempotency lives on the order (`metadata.whatsapp_store.sent_at`), not in
 * memory: the sweep runs every minute and must never double-message a kitchen.
 */
class StoreOrderNotifier
{
    public function __construct(
        private readonly StoreGateway $gateway,
        private readonly StoreDesk $desk,
        private readonly WhatsAppClient $client,
        private readonly SessionStore $sessions,
    ) {}

    /**
     * @return array{sent:int,skipped:int,failed:int}
     */
    public function run(int $limit = 20, ?string $onlyOrderId = null): array
    {
        $stats = ['sent' => 0, 'skipped' => 0, 'failed' => 0];

        if (! config('whatsapp.stores.notify', true)) {
            return $stats;
        }

        foreach ($this->gateway->pendingForNotification($limit) as $order) {
            if ($onlyOrderId !== null && $onlyOrderId !== $order['id']) {
                continue;
            }

            if (($order['status'] ?? '') !== 'pending') {
                $stats['skipped']++;

                continue;
            }

            $numbers = $this->gateway->storeNumbers(
                (string) $order['restaurant_id'],
                $order['restaurant_phone'] ?? null,
            );

            if ($numbers === []) {
                // Not stamped: the store may link its number in a minute and
                // still get the order. This is the one skip worth a log line,
                // because it is the difference between "bot is broken" and
                // "this kitchen has no WhatsApp number on file".
                $stats['skipped']++;
                Log::warning("whatsapp.store_notify_no_number order={$order['ref']} store={$order['restaurant_id']} name=".($order['restaurant_name'] ?? ''));

                continue;
            }

            // The card repeats the ref in its own heading; the kitchen should
            // read the order number once, then the food.
            $body = '🆕 New order #'.$order['ref']."\n".$this->desk->card($order, 5, false);
            $buttons = [
                ['id' => 'ord:'.$order['id'].':accept', 'title' => 'Accept'],
                ['id' => 'ord:'.$order['id'].':reject', 'title' => 'Reject'],
                ['id' => 'ord:'.$order['id'].':details', 'title' => 'Full details'],
            ];

            $deliveredTo = [];
            foreach ($numbers as $waId) {
                $sent = $this->client->sendButtons($waId, $this->clip($body), $buttons);

                if (! $sent && $this->isColdNumber((string) ($this->client->lastError() ?? ''))) {
                    // Outside the 24-hour window Meta refuses free-form text.
                    // That is the normal state for a kitchen that has never
                    // messaged the bot, so it is not an error — it is what
                    // templates exist for. No linking, no opt-in: the number
                    // on the restaurant record is the identity.
                    $sent = $this->client->sendTemplate($waId, (string) config('whatsapp.stores.template', 'store_new_order_v2'), [
                        (string) $order['ref'],
                        (string) ($order['restaurant_name'] ?? 'your store'),
                        '₦'.number_format((float) ($order['total'] ?? 0)),
                    ]);
                }

                $this->sessions->recordOutbound(
                    $waId,
                    $this->clip($body),
                    $sent ? 'sent' : 'failed',
                    $sent ? null : $this->client->lastError(),
                    $sent ? $this->client->lastMessageId() : null,
                );

                if ($sent) {
                    $deliveredTo[] = $waId;
                } else {
                    $error = (string) ($this->client->lastError() ?? 'unknown');

                    // 131047: the store has not messaged in 24 hours, so Meta
                    // refuses a business-initiated message without an approved
                    // utility template. Name it, because "send failed" would
                    // send someone hunting the token.
                    if (str_contains($error, '131047') || str_contains(mb_strtolower($error), 're-engagement')) {
                        Log::warning("whatsapp.store_cold_number order={$order['ref']} wa={$waId} — outside the 24h window; a utility template is required");
                    } else {
                        Log::error("whatsapp.store_notify_send_failed order={$order['ref']} wa={$waId} error={$error}");
                    }
                }
            }

            $this->notifyDispatch($order);

            if ($deliveredTo === []) {
                // Nothing reached the kitchen. Leave the order unstamped so the
                // next sweep retries once the transport is healthy again.
                $stats['failed']++;

                continue;
            }

            $this->gateway->markNotified((string) $order['id'], $deliveredTo);
            $stats['sent']++;

            Log::info("whatsapp.store_notified order={$order['ref']} store=".($order['restaurant_name'] ?? '').' recipients='.count($deliveredTo));
        }

        return $stats;
    }

    /** Interactive bodies are capped at 1024 characters by the Cloud API. */
    private function clip(string $body): string
    {
        if (mb_strlen($body) <= 1000) {
            return $body;
        }

        return mb_substr($body, 0, 960)."\n…open DETAILS for the rest.";
    }

    /**
     * Tell the dispatch numbers about a paid order — customer and restaurant
     * phones included, so a rider can be lined up early. Best effort: this
     * never blocks or fails the order, and it is stamped separately from the
     * store stamp so an unreachable kitchen cannot silence it.
     */
    private function notifyDispatch(array $order): void
    {
        $metadata = is_array($order['metadata'] ?? null) ? $order['metadata'] : [];

        if (isset($metadata['whatsapp_dispatch']['sent_at'])) {
            return;
        }

        $numbers = (array) config('whatsapp.stores.dispatch.numbers', []);

        if ($numbers === []) {
            return;
        }

        $restaurantPhone = (string) ($order['restaurant_phone'] ?? 'n/a');
        $customerPhone = (string) (($order['customer']['phone'] ?? null) ?: 'n/a');
        $restaurantName = (string) ($order['restaurant_name'] ?? 'FoodHunts');
        $total = '₦'.number_format((float) ($order['total'] ?? 0));

        $text = 'New order #'.$order['ref'].' at '.$restaurantName
            ."\nRestaurant phone: ".$restaurantPhone
            ."\nCustomer phone: ".$customerPhone
            ."\nTotal: ".$total
            ."\n\nAlert a rider now.";

        $template = (string) config('whatsapp.stores.dispatch.template', 'dispatch_order_alert');
        $params = [(string) $order['ref'], $restaurantName, $restaurantPhone, $customerPhone, $total];

        $told = [];

        foreach ($numbers as $waId) {
            $sent = $this->client->sendText((string) $waId, $text);

            if (! $sent) {
                $sent = $this->client->sendTemplate((string) $waId, $template, $params);
            }

            $this->sessions->recordOutbound(
                (string) $waId,
                'dispatch alert #'.$order['ref'],
                $sent ? 'sent' : 'failed',
                $sent ? null : $this->client->lastError(),
                $sent ? $this->client->lastMessageId() : null,
            );

            if ($sent) {
                $told[] = (string) $waId;
            } else {
                Log::error('whatsapp.dispatch_alert_failed wa='.$waId.' order='.$order['ref'].' error='.($this->client->lastError() ?? 'unknown'));
            }
        }

        if ($told !== []) {
            $this->gateway->markDispatchNotified((string) $order['id'], $told);
        }
    }
    /**
     * 131047 / "re-engagement": the recipient has not written to us in 24h,
     * so only a template may be sent. Matched loosely because Meta words it
     * differently across API versions.
     */
    private function isColdNumber(string $error): bool
    {
        if ($error === '') {
            return false;
        }

        return str_contains($error, '131047')
            || str_contains(mb_strtolower($error), 're-engagement')
            || str_contains(mb_strtolower($error), '24 hour');
    }
}
