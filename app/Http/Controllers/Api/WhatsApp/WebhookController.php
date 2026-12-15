<?php

namespace App\Http\Controllers\Api\WhatsApp;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessWhatsAppMessage;
use App\Services\WhatsApp\SessionStore;
use App\Services\WhatsApp\WebhookSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Meta's webhook. Public by necessity, so everything here is defensive:
 * verify the challenge, verify the signature, dedupe by message id, then hand
 * the work to a queue.
 */
class WebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        if ($mode === 'subscribe' && $token && hash_equals((string) config('whatsapp.verify_token'), (string) $token)) {
            return response((string) $challenge, 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    public function receive(Request $request, SessionStore $sessions): JsonResponse
    {
        $raw = $request->getContent();

        if (! WebhookSignature::isValid($raw, $request->header('X-Hub-Signature-256'), config('whatsapp.app_secret'))) {
            Log::warning('whatsapp.webhook_signature_invalid', ['ip' => $request->ip()]);

            return response()->json(['error' => 'invalid signature'], 403);
        }

        $payload = json_decode($raw, true) ?: [];

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                foreach ($change['value']['messages'] ?? [] as $message) {
                    $waId = (string) ($message['from'] ?? '');
                    $messageId = (string) ($message['id'] ?? '');
                    $type = (string) ($message['type'] ?? 'text');

                    $text = (string) ($message['text']['body']
                        ?? $message['button']['text']
                        ?? $message['interactive']['button_reply']['title']
                        ?? $message['interactive']['list_reply']['title']
                        ?? '');

                    // A quick-reply button carries a stable id; its title is
                    // display copy that can change. Store buttons put the order
                    // in the id (`ord:<order-id>:accept`), so prefer it — and
                    // fall back to the title for anything else.
                    $buttonId = (string) ($message['interactive']['button_reply']['id']
                        ?? $message['button']['payload']
                        ?? '');

                    if ($buttonId !== '' && str_starts_with($buttonId, 'ord:')) {
                        $text = $buttonId;
                    }

                    // A shared pin is a first-class input: the customer does not
                    // have to type an address.
                    $pin = null;
                    if ($type === 'location' && isset($message['location']['latitude'], $message['location']['longitude'])) {
                        $pin = [
                            'latitude' => (float) $message['location']['latitude'],
                            'longitude' => (float) $message['location']['longitude'],
                            'name' => $message['location']['name'] ?? null,
                            'address' => $message['location']['address'] ?? null,
                        ];
                        $text = 'location';
                    }

                    if ($waId === '' || $messageId === '') {
                        continue;
                    }

                    if ($text === '' && $pin === null) {
                        continue; // stickers, reactions, media we do not handle
                    }

                    $logged = $pin !== null
                        ? 'location:'.$pin['latitude'].','.$pin['longitude']
                        : $text;

                    if (! $sessions->recordInbound($waId, $messageId, $logged)) {
                        continue; // duplicate delivery
                    }

                    ProcessWhatsAppMessage::dispatch($waId, $text, $pin);
                }

                // Delivery receipts. Without these every outbound row stayed
                // at "sent" forever, so "did it arrive?" had no answer in the
                // data — which is how a delivered message got reported as lost.
                foreach ($change['value']['statuses'] ?? [] as $status) {
                    $wamid = (string) ($status['id'] ?? '');
                    $state = (string) ($status['status'] ?? '');

                    if ($wamid === '' || $state === '') {
                        continue;
                    }

                    $errors = $status['errors'] ?? [];
                    $reason = is_array($errors) && isset($errors[0])
                        ? trim(((string) ($errors[0]['title'] ?? '')).' '.((string) ($errors[0]['error_data']['details'] ?? $errors[0]['message'] ?? '')))
                        : null;

                    $sessions->recordStatus($wamid, $state, $reason !== '' ? $reason : null);
                }
            }
        }

        // Always 200 once the payload is authentic: anything else makes Meta retry.
        return response()->json(['status' => 'ok']);
    }
}
