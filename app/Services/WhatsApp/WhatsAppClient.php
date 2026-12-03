<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin Graph API client. Every send is best-effort: a failed message must never
 * bubble up and make Meta retry the whole webhook.
 */
class WhatsAppClient
{
    public function __construct(
        private readonly ?string $phoneNumberId = null,
        private readonly ?string $token = null,
        private readonly ?string $version = null,
    ) {
    }

    private function cfg(string $key): ?string
    {
        return match ($key) {
            'phone' => $this->phoneNumberId ?? config('whatsapp.phone_number_id'),
            'token' => $this->token ?? config('whatsapp.access_token'),
            'version' => $this->version ?? config('whatsapp.graph_version'),
            default => null,
        };
    }

    public function sendText(string $to, string $body): bool
    {
        return $this->send($to, [
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $body],
        ]);
    }

    /**
     * Up to three quick-reply buttons. WhatsApp caps the label at 20 chars.
     *
     * @param  array<int, array{id: string, title: string}>  $buttons
     */
    public function sendButtons(string $to, string $body, array $buttons): bool
    {
        return $this->send($to, [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button',
                'body' => ['text' => $body],
                'action' => [
                    'buttons' => array_slice(array_map(
                        fn ($b) => [
                            'type' => 'reply',
                            'reply' => ['id' => $b['id'], 'title' => mb_substr($b['title'], 0, 20)],
                        ],
                        $buttons
                    ), 0, 3),
                ],
            ],
        ]);
    }

    /**
     * A list message: one section, up to 10 rows. Used for stores and menus.
     *
     * @param  array<int, array{id: string, title: string, description?: string}>  $rows
     */
    public function sendList(string $to, string $body, string $buttonLabel, array $rows): bool
    {
        return $this->send($to, [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list',
                'body' => ['text' => $body],
                'action' => [
                    'button' => mb_substr($buttonLabel, 0, 20),
                    'sections' => [[
                        'title' => 'Options',
                        'rows' => array_map(fn ($r) => array_filter([
                            'id' => $r['id'],
                            'title' => mb_substr($r['title'], 0, 24),
                            'description' => isset($r['description']) ? mb_substr($r['description'], 0, 72) : null,
                        ]), array_slice($rows, 0, 10)),
                    ]],
                ],
            ],
        ]);
    }

    public function markRead(string $messageId): void
    {
        $this->send(null, ['status' => 'read', 'message_id' => $messageId]);
    }

    private function send(?string $to, array $payload): bool
    {
        $phone = $this->cfg('phone');
        $token = $this->cfg('token');
        $version = $this->cfg('version');

        if (! $phone || ! $token) {
            Log::warning('whatsapp.not_configured');

            return false;
        }

        $body = $payload;
        if ($to !== null) {
            $body = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to] + $payload;
        } else {
            $body = ['messaging_product' => 'whatsapp'] + $payload;
        }

        try {
            $response = Http::withToken($token)
                ->timeout(10)
                ->post("https://graph.facebook.com/{$version}/{$phone}/messages", $body);

            if ($response->failed()) {
                Log::warning('whatsapp.send_failed', [
                    'status' => $response->status(),
                    'error' => $response->json('error.message'),
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('whatsapp.send_threw', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
