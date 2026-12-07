<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Hourly proof that WhatsApp can actually send.
 *
 * The failure on 7 Dec was invisible from inside: the token was valid, the
 * number read fine, and only a real send returned `#10 Viewer cannot access the
 * provided Paid Message Account`. A status check would have passed while the bot
 * was dead.
 *
 * So this probes with a deliberately invalid recipient. Meta answers
 * `#131030 Recipient phone number not in allowed list` when the token can send,
 * and an auth/asset error when it cannot. No message is delivered to anyone,
 * which is what makes it safe to run every hour.
 */
class WhatsAppProbe extends Command
{
    protected $signature = 'whatsapp:probe';

    protected $description = 'Verify the WhatsApp token can still send (no message is delivered)';

    /** Errors that still prove the token is authorised to send. */
    private const HEALTHY = [131030, 131026, 470, 131047];

    public function handle(): int
    {
        $phone = (string) config('whatsapp.phone_number_id');
        $token = (string) config('whatsapp.access_token');

        if ($phone === '' || $token === '') {
            $this->error('WhatsApp is not configured (WHATSAPP_PHONE_NUMBER_ID / WHATSAPP_TOKEN).');
            Log::error('whatsapp.probe.not_configured');

            return self::FAILURE;
        }

        try {
            $response = Http::withToken($token)->timeout(15)
                ->post('https://graph.facebook.com/'.config('whatsapp.graph_version')."/{$phone}/messages", [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    // Reserved range: Meta rejects it before delivery, always.
                    'to' => '10000000000',
                    'type' => 'text',
                    'text' => ['body' => 'probe'],
                ]);
        } catch (\Throwable $e) {
            $this->error('Probe could not reach Meta: '.$e->getMessage());
            Log::error('whatsapp.probe.threw error='.$e->getMessage());

            return self::FAILURE;
        }

        $code = (int) ($response->json('error.code') ?? 0);

        if (in_array($code, self::HEALTHY, true)) {
            $this->info("WhatsApp can send (Meta answered {$code}, expected).");

            return self::SUCCESS;
        }

        $message = (string) ($response->json('error.message') ?? substr($response->body(), 0, 200));
        $this->error("WhatsApp cannot send: {$code} {$message}");
        Log::error("whatsapp.probe.failed status={$response->status()} code={$code} error={$message}");

        return self::FAILURE;
    }
}
