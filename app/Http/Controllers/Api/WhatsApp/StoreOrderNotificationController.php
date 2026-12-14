<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\WhatsApp;

use App\Http\Controllers\Controller;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Notify a store about a new order over WhatsApp, using the store's own phone
 * number as the identity — no linking step, no opt-in code.
 *
 * That only works because the message is a pre-approved TEMPLATE: Meta refuses
 * business-initiated free-form text (error 131047) to anyone who has not messaged
 * the bot in the last 24 hours, and a store has usually done no such thing.
 *
 * Called server-to-server by the orders notification path, so it is guarded by a
 * shared secret rather than a user session.
 */
final class StoreOrderNotificationController extends Controller
{
    private const TEMPLATE = 'store_new_order';

    public function __construct(private readonly WhatsAppClient $client) {}

    public function __invoke(Request $request): JsonResponse
    {
        $expected = (string) config('whatsapp.internal_token', '');
        $provided = (string) $request->header('X-Internal-Token', '');

        if ($expected === '' || ! hash_equals($expected, $provided)) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'order_code' => ['required', 'string', 'max:64'],
            'restaurant_name' => ['required', 'string', 'max:120'],
            'total' => ['required', 'string', 'max:40'],
        ]);

        $to = $this->toWhatsAppNumber($data['phone']);
        if ($to === null) {
            // A store with a landline (or a blank number) simply has no WhatsApp.
            return response()->json(['delivered' => false, 'reason' => 'invalid_phone'], 202);
        }

        if (! config('whatsapp.enabled')) {
            return response()->json(['delivered' => false, 'reason' => 'whatsapp_disabled'], 202);
        }

        $delivered = $this->client->sendTemplate($to, self::TEMPLATE, [
            $data['order_code'],
            $data['restaurant_name'],
            $data['total'],
        ]);

        return response()->json([
            'delivered' => $delivered,
            'reason' => $delivered ? null : ($this->client->lastError() ?: 'send_failed'),
        ], $delivered ? 200 : 502);
    }

    /**
     * Numbers reach us as 0803…, +234803…, 234803… or with spaces/dashes. Meta
     * wants digits only, country code included, no plus.
     */
    private function toWhatsAppNumber(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0') && strlen($digits) === 11) {
            $digits = '234'.substr($digits, 1);
        } elseif (str_starts_with($digits, '0')) {
            $digits = '234'.ltrim($digits, '0');
        }

        $length = strlen($digits);
        if ($length < 10 || $length > 15) {
            return null;
        }

        return $digits;
    }
}
