<?php

namespace App\Jobs;

use App\Services\WhatsApp\CatalogGateway;
use App\Services\WhatsApp\ConversationEngine;
use App\Services\WhatsApp\SessionStore;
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
    ) {
    }

    public function handle(
        SessionStore $sessions,
        ConversationEngine $engine,
        WhatsAppClient $client,
        CatalogGateway $catalog,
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

        $result = $engine->handle($session, $this->waId, $this->text, $this->pin);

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
                Log::error('whatsapp.delivery_failed wa_id='.$this->waId.' error='.($client->lastError() ?? 'unknown'));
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

        Log::info('whatsapp.handled', ['wa_id' => $this->waId, 'state' => $result['state']]);
    }
}
