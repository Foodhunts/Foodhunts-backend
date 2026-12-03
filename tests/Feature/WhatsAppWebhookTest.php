<?php

namespace Tests\Feature;

use App\Jobs\ProcessWhatsAppMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    private function payload(string $messageId = 'wamid.TEST1', string $text = 'hi'): string
    {
        return json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'messages' => [[
                            'from' => '2348030000000',
                            'id' => $messageId,
                            'timestamp' => '1730000000',
                            'type' => 'text',
                            'text' => ['body' => $text],
                        ]],
                    ],
                ]],
            ]],
        ]);
    }

    private function sign(string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $body, 'test-secret');
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('whatsapp.app_secret', 'test-secret');
        config()->set('whatsapp.verify_token', 'verify-me');
        config()->set('whatsapp.supabase.url', 'https://example.supabase.co');
        config()->set('whatsapp.supabase.service_key', 'service-key');

        Http::fake(['*' => Http::response([], 201)]);
        Queue::fake();
    }

    public function test_verification_echoes_the_challenge(): void
    {
        $this->get('/api/whatsapp/webhook?hub_mode=subscribe&hub_verify_token=verify-me&hub_challenge=12345')
            ->assertOk()
            ->assertSee('12345');
    }

    public function test_verification_rejects_a_wrong_token(): void
    {
        $this->get('/api/whatsapp/webhook?hub_mode=subscribe&hub_verify_token=nope&hub_challenge=12345')
            ->assertForbidden();
    }

    public function test_unsigned_deliveries_are_rejected_and_never_queued(): void
    {
        $this->call('POST', '/api/whatsapp/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json'], $this->payload())
            ->assertStatus(403);

        Queue::assertNothingPushed();
    }

    public function test_a_signed_message_is_queued(): void
    {
        $body = $this->payload('wamid.OK1');

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $this->sign($body),
        ], $body)->assertOk();

        Queue::assertPushed(ProcessWhatsAppMessage::class, fn ($job) => $job->waId === '2348030000000');
    }

    public function test_a_replayed_message_is_ignored(): void
    {
        $body = $this->payload('wamid.DUP');

        // The first insert succeeds, the second hits the unique index (409).
        Http::fakeSequence()
            ->push([], 201)
            ->push(['message' => 'duplicate key'], 409);

        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $this->sign($body)];

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], $headers, $body)->assertOk();
        $this->call('POST', '/api/whatsapp/webhook', [], [], [], $headers, $body)->assertOk();

        Queue::assertPushed(ProcessWhatsAppMessage::class, 1);
    }
}
