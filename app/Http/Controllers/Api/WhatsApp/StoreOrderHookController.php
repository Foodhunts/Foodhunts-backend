<?php

namespace App\Http\Controllers\Api\WhatsApp;

use App\Http\Controllers\Controller;
use App\Jobs\NotifyStoresOfOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Order-created hook for the restaurant feed.
 *
 * The customer app and Paystack webhook create orders inside Supabase, so the
 * only way to reach this app the instant one lands is for Supabase to call out.
 * Two ways to use it, both optional — a one-minute scheduled sweep is the
 * safety net either way:
 *
 *   Supabase → Database → Webhooks → table `orders`, event INSERT,
 *   POST https://<host>/api/whatsapp/store-orders
 *   header `x-store-hook-secret: <WHATSAPP_STORE_HOOK_SECRET>`
 *
 * The body is ignored beyond an optional order id, so a webhook that sends the
 * whole row works unchanged.
 */
class StoreOrderHookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $secret = trim((string) config('whatsapp.stores.hook_secret'));

        // No secret configured means deny. An unauthenticated endpoint that
        // messages restaurants is an open door.
        if ($secret === '') {
            Log::warning('whatsapp.store_hook_not_configured');

            return response()->json(['error' => 'hook not configured'], 403);
        }

        $provided = (string) ($request->header('x-store-hook-secret') ?? '');

        if (! hash_equals($secret, trim($provided))) {
            Log::warning('whatsapp.store_hook_forbidden ip='.$request->ip());

            return response()->json(['error' => 'forbidden'], 403);
        }

        $orderId = $request->input('record.id')
            ?? $request->input('order_id');

        if (is_string($orderId) && ! preg_match('/^[0-9a-fA-F\-]{16,}$/', $orderId)) {
            $orderId = null; // not an id we can use; fall back to a sweep
        }

        NotifyStoresOfOrders::dispatch($orderId, (int) config('whatsapp.stores.batch', 20));

        return response()->json(['status' => 'queued', 'order_id' => $orderId], 202);
    }
}
