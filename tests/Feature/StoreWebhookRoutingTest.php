<?php

namespace Tests\Feature;

use App\Jobs\ProcessWhatsAppMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The store's Accept button must reach the desk as the order it belongs to, not
 * as the word "Accept" — the title is display copy.
 */
class StoreWebhookRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('whatsapp.app_secret', 'test-secret');
        config()->set('whatsapp.verify_token', 'verify-me');
        config()->set('whatsapp.supabase.url', 'https://example.supabase.co');
        config()->set('whatsapp.supabase.service_key', 'service-key');
        config()->set('cache.default', 'array');

        Http::fake(['*' => Http::response([], 201)]);
        Queue::fake();
    }

    private function deliver(array $message): void
    {
        $body = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'messages' => [array_merge([
                            'from' => '2348030000000',
                            'id' => 'wamid.'.bin2hex(random_bytes(6)),
                            'timestamp' => '1730000000',
                        ], $message)],
                    ],
                ]],
            ]],
        ]);

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
        ], $body)->assertOk();
    }

    public function test_an_accept_button_reaches_the_job_as_the_order_id(): void
    {
        $this->deliver([
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button_reply',
                'button_reply' => [
                    'id' => 'ord:11111111-2222-3333-4444-555555555555:accept',
                    'title' => 'Accept',
                ],
            ],
        ]);

        Queue::assertPushed(ProcessWhatsAppMessage::class, function (ProcessWhatsAppMessage $job) {
            return $job->text === 'ord:11111111-2222-3333-4444-555555555555:accept';
        });
    }

    public function test_a_customer_button_still_arrives_as_its_title(): void
    {
        $this->deliver([
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button_reply',
                'button_reply' => ['id' => 'wallet', 'title' => 'Pay with wallet'],
            ],
        ]);

        Queue::assertPushed(ProcessWhatsAppMessage::class, function (ProcessWhatsAppMessage $job) {
            return $job->text === 'Pay with wallet';
        });
    }
}
