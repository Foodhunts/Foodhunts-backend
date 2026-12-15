<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Conversation state lives in Supabase next to the rest of the platform, so
 * support and admin can see exactly what a customer was told.
 */
class SessionStore
{
    private function headers(): array
    {
        $key = (string) config('whatsapp.supabase.service_key');

        return ['apikey' => $key, 'Authorization' => 'Bearer '.$key, 'Prefer' => 'return=representation'];
    }

    private function url(string $path): string
    {
        return rtrim((string) config('whatsapp.supabase.url'), '/').'/rest/v1/'.$path;
    }

    public function load(string $waId): array
    {
        $response = Http::withHeaders($this->headers())->timeout(8)
            ->get($this->url('whatsapp_sessions'), ['wa_id' => 'eq.'.$waId, 'limit' => 1]);

        if ($response->failed() || empty($response->json())) {
            return ['state' => 'new', 'cart' => []];
        }

        $row = $response->json()[0];

        return is_array($row['state'] ?? null) ? $row['state'] : ['state' => 'new', 'cart' => []];
    }

    public function save(string $waId, array $state): void
    {
        // array_merge, not `+`. With the union operator the LEFT side wins on a
        // shared key, so `Prefer: return=representation` survived and
        // `resolution=merge-duplicates` was dropped — making this a plain INSERT.
        // Every save after the first therefore failed with 409 duplicate key, the
        // session was never persisted, and the bot restarted from scratch on each
        // message: a customer who picked store "3" was told to send "menu".
        $headers = array_merge($this->headers(), ['Prefer' => 'resolution=merge-duplicates']);

        $response = Http::withHeaders($headers)
            ->timeout(8)
            ->post($this->url('whatsapp_sessions').'?on_conflict=wa_id', [[
                'wa_id' => $waId,
                'state' => $state,
                'last_message_at' => now()->toIso8601String(),
            ]]);

        if ($response->failed()) {
            // Status and body in the message: the log view renders the line only.
            Log::warning(
                'whatsapp.session_save_failed status='.$response->status().' body='.substr($response->body(), 0, 160)
            );
        }
    }

    /**
     * Returns false when this WhatsApp message id has already been handled.
     * Meta retries deliveries, and a retried "yes" must not pay twice.
     */
    public function recordInbound(string $waId, string $messageId, ?string $text): bool
    {
        $response = Http::withHeaders($this->headers())->timeout(8)
            ->post($this->url('whatsapp_messages'), [[
                'wa_id' => $waId,
                'wa_message_id' => $messageId,
                'direction' => 'in',
                'body' => $text,
            ]]);

        if ($response->status() === 409) {
            return false;
        }

        if ($response->failed()) {
            Log::warning('whatsapp.message_log_failed', ['status' => $response->status()]);
        }

        return true;
    }

    /**
     * Record what we actually did, not what we intended.
     *
     * This used to write every outbound bubble as if it had been delivered, so
     * the admin inbox showed whole conversations to numbers that Meta was
     * rejecting (#131030 on the test number). Support would read a conversation
     * the customer never saw.
     */
    public function recordOutbound(string $waId, string $body, string $status = 'sent', ?string $error = null, ?string $messageId = null): void
    {
        Http::withHeaders($this->headers())->timeout(8)
            ->post($this->url('whatsapp_messages'), [[
                'wa_id' => $waId,
                'direction' => 'out',
                'body' => mb_substr($body, 0, 2000),
                'status' => $status,
                'error' => $error !== null ? mb_substr($error, 0, 500) : null,
                'wa_message_id' => $messageId,
            ]]);
    }

    /**
     * Meta's status webhook: sent → delivered → read, or failed with a reason.
     * Keyed by the wamid we stored when the send was accepted.
     */
    public function recordStatus(string $messageId, string $status, ?string $error = null): void
    {
        if ($messageId === '') {
            return;
        }

        Http::withHeaders($this->headers())->timeout(8)
            ->patch($this->url('whatsapp_messages').'?wa_message_id=eq.'.urlencode($messageId), [
                'status' => $status,
                'error' => $error !== null ? mb_substr($error, 0, 500) : null,
            ]);
    }
}
