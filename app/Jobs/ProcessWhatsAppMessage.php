<?php

namespace App\Jobs;

use App\Services\WhatsApp\CatalogGateway;
use App\Services\WhatsApp\ConversationEngine;
use App\Services\WhatsApp\SessionStore;
use App\Services\WhatsApp\StoreDesk;
use App\Services\WhatsApp\StoreGateway;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Runs off the request so Meta always gets its 200 within a second, and so a
 * slow catalogue query cannot turn into a webhook retry storm.
 *
 * Two audiences share one number: customers order, restaurants work their
 * orders. The restaurant is resolved first — an explicit partner command
 * (ACCEPT, READY, or a button press) is never mistaken for a customer input,
 * and `menu` always hands the number back to the customer engine.
 */
class ProcessWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [5, 30];

    public function __construct(
        public readonly string $waId,
        public readonly string $text,
        public readonly ?array $pin = null,
    ) {}

    public function handle(
        SessionStore $sessions,
        ConversationEngine $engine,
        WhatsAppClient $client,
        CatalogGateway $catalog,
        StoreGateway $stores,
        StoreDesk $desk,
    ): void {
        $session = $sessions->load($this->waId);

        // A verified link outranks session state: if the customer linked their
        // account (or the session was reset), trust whatsapp_links.
        if (empty($session['user_id'])) {
            $linked = $catalog->linkedUser($this->waId);
            if ($linked && ! empty($linked['user_id'])) {
                $session['user_id'] = $linked['user_id'];
                $session['address_id'] = $linked['address_id'] ?? null;
            }
        }

        $result = null;

        // ── Restaurant desk ─────────────────────────────────────────────
        //
        // Only resolved when the message is not part of an active customer
        // order: two extra reads on every inbound message would slow down the
        // people who are actually buying food. An explicit partner command
        // always wins, so a store owner mid-cart can still accept a real order.
        $lookUpStore = ! $this->customerFlowInProgress($session) || $this->isExplicitStoreCommand($this->text);
        $store = $lookUpStore ? $stores->storeForWaId($this->waId) : null;

        // A button press names the order it belongs to (`ord:<id>:accept`).
        // Several kitchens can share one phone number, so the order — not the
        // number — decides which desk this is. Only a number that may work
        // that kitchen (its own line or a verified link) can act on it.
        if ($store !== null && str_starts_with($this->text, 'ord:')) {
            $orderId = explode(':', $this->text)[1] ?? null;
            $ownerId = $orderId !== null ? $stores->restaurantIdForOrder($orderId) : null;
            if ($ownerId !== null) {
                $owned = $stores->storeById($ownerId);
                if ($owned !== null && in_array($this->waId, $stores->storeNumbers($ownerId), true)) {
                    $store = $owned;
                }
            }
        }

        if ($store !== null) {
            $live = $stores->liveOrders((string) $store['id']);
            $deskResult = $desk->handle($store, $live, $session, $this->text);

            // A store number that just says "hi" gets the partner desk, not the
            // customer menu — unless that person already has a cart open.
            if (! $deskResult['handled']
                && $this->isPartnerGreeting($this->text)
                && ! $this->customerFlowInProgress($session)) {
                $deskResult = $desk->welcome($store, $live, $session);
            }

            if ($deskResult['handled']) {
                $result = [
                    'state' => (string) ($session['state'] ?? 'new'),
                    'cart' => $session['cart'] ?? [],
                    'messages' => $deskResult['messages'],
                    // The desk's session is the same blob the customer engine
                    // uses; merge so neither side erases the other's keys.
                    'session' => array_merge($session, $deskResult['session']),
                ];
            }
        }

        $result ??= $engine->handle($session, $this->waId, $this->text, $this->pin);

        $failed = 0;

        foreach ($result['messages'] as $message) {
            $delivered = (bool) match ($message['type'] ?? 'text') {
                'buttons' => $client->sendButtons($this->waId, $message['body'], $message['buttons'] ?? []),
                'list' => $client->sendList($this->waId, $message['body'], $message['button'] ?? 'Choose', $message['rows'] ?? []),
                'location_request' => $client->requestLocation($this->waId, (string) ($message['body'] ?? 'Share your location')),
                default => $client->sendText($this->waId, $message['body']),
            };

            // The inbox must reflect reality: a message Meta refused is not a
            // message the customer read.
            $sessions->recordOutbound(
                $this->waId,
                (string) ($message['body'] ?? ''),
                $delivered ? 'sent' : 'failed',
                $delivered ? null : $client->lastError(),
            );

            if (! $delivered) {
                $failed++;
                Log::error('whatsapp.delivery_failed wa_id='.$this->waId.' role='.($store !== null ? 'store' : 'customer').' error='.($client->lastError() ?? 'unknown'));
            }
        }

        if ($failed > 0 && $failed === count($result['messages'])) {
            // Nothing reached the customer. Retrying will not help — the usual
            // causes are the test-number allow-list (#131030) or a revoked
            // asset grant (#10) — so fail the job outright instead of spending
            // the three attempts on sends that cannot succeed.
            $sessions->save($this->waId, $result['session']);

            $this->fail(new \RuntimeException(
                'All WhatsApp messages failed to send: '.($client->lastError() ?? 'unknown'),
            ));

            return;
        }

        $sessions->save($this->waId, $result['session']);

        // The bot has just promised a human. Nothing else in the system knows,
        // so the promise is only kept if this alert reaches someone.
        if (($result['session']['human_handoff'] ?? false) === true) {
            $support = (string) config('whatsapp.support_number');

            if ($support !== '') {
                $client->sendText($support, sprintf(
                    "Handoff: %s asked for a person.\nLast message: %s",
                    $this->waId,
                    mb_substr($this->text, 0, 120),
                ));
            }

            Log::warning('whatsapp.handoff wa_id='.$this->waId);
        }

        Log::info('whatsapp.handled', [
            'wa_id' => $this->waId,
            'state' => $result['state'],
            'role' => $store !== null ? 'store' : 'customer',
        ]);
    }

    private function isPartnerGreeting(string $text): bool
    {
        return in_array(trim(mb_strtolower($text)), [
            'hi', 'hello', 'hey', 'hiya', 'good morning', 'good afternoon', 'good evening',
            'orders', 'order', 'partner', 'store', 'dashboard', 'help', '',
        ], true);
    }

    /** A press or a typed partner command: never mistaken for a customer input. */
    private function isExplicitStoreCommand(string $text): bool
    {
        return preg_match('/^(ord:|accept|accepted|confirm|preparing|prepare|prep|ready|reject|orders|status|details)\b/i', trim($text)) === 1;
    }

    /**
     * A cart or a menu on screen belongs to the person ordering, even when that
     * person also owns the restaurant.
     */
    private function customerFlowInProgress(array $session): bool
    {
        if (empty($session['user_id'])) {
            return false;
        }

        return in_array((string) ($session['state'] ?? 'new'), [
            'audience', 'recipient_name', 'recipient_phone', 'stores', 'menu', 'confirm', 'handoff',
        ], true);
    }
}
