<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\SessionStore;
use App\Services\WhatsApp\StoreDesk;
use App\Services\WhatsApp\SupabaseStoreGateway;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Console\Command;

/**
 * Send one sample order card to a number an operator can look at.
 *
 * There is no other way to answer "is the restaurant feed actually sending?"
 * without waiting for a real order at a real store: the token, the WABA grant
 * and the 24-hour window all fail only on send, never on a read.
 *
 * Nothing is created, written to an order or charged. The message is labelled
 * TEST and the buttons are inert.
 */
class TestStoreCard extends Command
{
    protected $signature = 'whatsapp:test-card
        {number : WhatsApp number, e.g. 07042988193}
        {--store=Test Kitchen : Store name shown on the card}
        {--ref= : Order reference to print (default: random TESTnnnn)}';

    protected $description = 'Send a sample new-order card to one WhatsApp number (creates no order)';

    public function handle(
        SupabaseStoreGateway $gateway,
        StoreDesk $desk,
        WhatsAppClient $client,
        SessionStore $sessions,
    ): int {
        $input = (string) $this->argument('number');
        $waId = $gateway->toWaId($input);

        if ($waId === null) {
            $this->error("'{$input}' is not a number WhatsApp can accept. Use e.g. 07042988193 or 2347042988193.");

            return self::FAILURE;
        }

        $ref = (string) ($this->option('ref') ?: 'TEST'.strtoupper(substr((string) uniqid(), -4)));

        $order = [
            'id' => 'test-'.strtolower($ref),
            'ref' => $ref,
            'status' => 'pending',
            'total' => 6450.0,
            'items' => [
                ['name' => 'Jollof Rice (Party Pack)', 'quantity' => 2, 'price' => 2500.0],
                ['name' => 'Peppered Chicken', 'quantity' => 1, 'price' => 1450.0],
            ],
            'customer' => ['name' => 'Test Customer', 'phone' => '2348030000001'],
            'recipient' => ['name' => null, 'phone' => null],
            'address' => '12 Obi Road, Abraka, Delta',
            'note' => 'TEST MESSAGE — no order was placed',
            'payment' => 'paid · card',
            'created_at' => now()->toIso8601String(),
            'metadata' => [],
            'restaurant_id' => 'test-store',
            'restaurant_name' => (string) $this->option('store'),
            'restaurant_phone' => $waId,
        ];

        $body = '🆕 New order #'.$order['ref']."\n".$desk->card($order, 5, false);
        $buttons = [
            ['id' => 'ord:'.$order['id'].':accept', 'title' => 'Accept'],
            ['id' => 'ord:'.$order['id'].':reject', 'title' => 'Reject'],
            ['id' => 'ord:'.$order['id'].':details', 'title' => 'Full details'],
        ];

        $this->line("→ {$input} becomes {$waId}");
        $this->newLine();
        $this->line($body);
        $this->newLine();

        $sent = $client->sendButtons($waId, $body, $buttons);

        // The inbox must show the truth, exactly as a real card would.
        $sessions->recordOutbound($waId, $body, $sent ? 'sent' : 'failed', $sent ? null : $client->lastError());

        if ($sent) {
            $this->info('Sent. Check that number for a card with Accept / Reject / Full details.');

            return self::SUCCESS;
        }

        $error = (string) ($client->lastError() ?? 'unknown');
        $this->error('Not sent: '.$error);

        if (str_contains($error, '131047') || str_contains(mb_strtolower($error), 're-engagement')) {
            $this->warn('This number has not messaged the FoodHunts WhatsApp in 24 hours. Send it any message');
            $this->warn('(e.g. "hi"), then run this command again — Meta blocks business-initiated messages');
            $this->warn('outside that window until a utility template is approved.');
        } elseif (str_contains($error, '131030') || str_contains($error, 'allowed list')) {
            $this->warn('This number is not on the test number\'s allow-list. A real business number has no');
            $this->warn('allow-list — if this is the +1 555 test number, WHATSAPP_PHONE_NUMBER_ID is still old.');
        } elseif (str_contains($error, '190') || str_contains($error, 'OAuth')) {
            $this->warn('The access token is dead. Mint a System User token with whatsapp_business_messaging.');
        }

        return self::FAILURE;
    }
}
