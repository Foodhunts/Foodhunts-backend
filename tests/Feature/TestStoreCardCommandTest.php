<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TestStoreCardCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('whatsapp.supabase.url', 'https://example.supabase.co');
        config()->set('whatsapp.supabase.service_key', 'service-key');
        config()->set('whatsapp.phone_number_id', '1527736190422553');
        config()->set('whatsapp.access_token', 'test-token');
        config()->set('whatsapp.graph_version', 'v21.0');
    }

    public function test_it_sends_a_card_to_the_normalised_number(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEST']]], 200),
            '*' => Http::response([], 201),
        ]);

        $this->artisan('whatsapp:test-card', ['number' => '07042988193', '--ref' => 'TEST0001'])
            ->assertSuccessful();

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), '/messages')) {
                return false;
            }

            return $request['to'] === '2347042988193'
                && $request['type'] === 'interactive'
                && str_contains($request['interactive']['body']['text'], '#TEST0001')
                && $request['interactive']['action']['buttons'][0]['reply']['title'] === 'Accept';
        });
    }

    public function test_a_number_whatsapp_cannot_use_is_refused_before_any_call(): void
    {
        Http::fake();

        $this->artisan('whatsapp:test-card', ['number' => '0803123456'])->assertFailed();

        Http::assertNothingSent();
    }

    public function test_a_refused_send_says_why_and_offers_the_fix(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'error' => ['message' => '(#131047) Re-engagement message', 'code' => 131047],
            ], 400),
            '*' => Http::response([], 201),
        ]);

        $this->artisan('whatsapp:test-card', ['number' => '07042988193'])
            ->expectsOutputToContain('Not sent')
            ->assertFailed();
    }
}
