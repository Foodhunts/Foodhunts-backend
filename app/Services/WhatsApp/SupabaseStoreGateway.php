<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Service-role reads and writes for the restaurant side.
 *
 * Two things here are deliberate:
 *
 * 1. Restaurants are matched by *owner link first*, phone number second. A
 *    WhatsApp number is only trusted as a restaurant's own number once it has
 *    been redeemed from a signed-in account; the published store phone is the
 *    bootstrap path so a kitchen can receive orders before anyone links.
 * 2. Status writes are optimistic (`status=eq.<current>`), so a customer
 *    cancelling at the same moment cannot be overwritten by a store tap.
 */
class SupabaseStoreGateway implements StoreGateway
{
    /** Live statuses that still need the kitchen. */
    private const LIVE_STATUSES = ['pending', 'confirmed', 'preparing', 'ready_for_pickup', 'ready'];

    /** @var array<int, array<string,mixed>>|null */
    private ?array $restaurantCache = null;

    /** @var array<string, array<string,mixed>|null> */
    private array $restaurantByIdCache = [];

    /** Only the order columns the desk and notification copy actually read. */
    private const ORDER_FIELDS = 'id,status,total_amount,payment_status,payment_method,recipient_name,recipient_phone,delivery_address_id,special_instructions,created_at,metadata,restaurant_id,user_id';

    private function base(): string
    {
        return rtrim((string) config('whatsapp.supabase.url'), '/');
    }

    private function headers(): array
    {
        $key = (string) config('whatsapp.supabase.service_key');

        return ['apikey' => $key, 'Authorization' => 'Bearer '.$key];
    }

    /** @return array<int, array<string,mixed>> */
    private function get(string $path, array $query = []): array
    {
        try {
            $response = Http::withHeaders($this->headers())->timeout(10)
                ->get($this->base().'/rest/v1/'.$path, $query);
        } catch (\Throwable $e) {
            Log::warning("whatsapp.store_read_threw path={$path} error=".$e->getMessage());

            return [];
        }

        if ($response->failed()) {
            Log::warning("whatsapp.store_read_failed path={$path} status={$response->status()} body=".substr($response->body(), 0, 160));

            return [];
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    /** @return array{ok:bool,status:int,rows:array<int, array<string,mixed>>,body:string} */
    private function patch(string $path, array $query, array $body): array
    {
        // Filters belong in the query string; merging them into the JSON body
        // silently turns `status=eq.pending` into a column write.
        $url = $this->base().'/rest/v1/'.$path.($query === [] ? '' : '?'.http_build_query($query));

        try {
            $response = Http::withHeaders(array_merge($this->headers(), [
                'Prefer' => 'return=representation',
            ]))->timeout(12)->patch($url, $body);
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'rows' => [], 'body' => $e->getMessage()];
        }

        $rows = $response->json();

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'rows' => is_array($rows) ? $rows : [],
            'body' => (string) $response->body(),
        ];
    }

    private function insert(string $path, array $row): array
    {
        try {
            $response = Http::withHeaders($this->headers())->timeout(10)
                ->post($this->base().'/rest/v1/'.$path, $row);
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'body' => $e->getMessage()];
        }

        return ['ok' => $response->successful(), 'status' => $response->status(), 'body' => (string) $response->body()];
    }

    // ── Restaurants ────────────────────────────────────────────────────────

    /**
     * One query, matched in PHP. The live `restaurants` table has no reliable
     * single column to join on (owner_id landed after the generated types, and
     * phone formats are inconsistent), so the rows are read once per request
     * and matched on whichever columns are actually present.
     *
     * @return array<int, array<string,mixed>>
     */
    private function restaurants(): array
    {
        if ($this->restaurantCache !== null) {
            return $this->restaurantCache;
        }

        $rows = $this->get('restaurants', [
            'select' => '*',
            'order' => 'name.asc',
            'limit' => 300,
        ]);

        return $this->restaurantCache = $rows;
    }

    /**
     * One restaurant by id. Avoids reading the full 300-row restaurant list on
     * every notification sweep just to resolve a name/phone/owner.
     *
     * @return array<string,mixed>|null
     */
    private function restaurantById(string $restaurantId): ?array
    {
        if ($restaurantId === '') {
            return null;
        }

        if (array_key_exists($restaurantId, $this->restaurantByIdCache)) {
            return $this->restaurantByIdCache[$restaurantId];
        }

        $rows = $this->get('restaurants', [
            'select' => '*',
            'id' => 'eq.'.$restaurantId,
            'limit' => 1,
        ]);

        return $this->restaurantByIdCache[$restaurantId] = $rows[0] ?? null;
    }

    public function storeForWaId(string $waId): ?array
    {
        $linkedUser = $this->linkedUserId($waId);
        $digits = $this->lastTen($waId);

        // One number can serve several kitchens (a shared manager phone, a
        // group of stores on the same line). Returning the first match made
        // "Accept" answer "I could not find that order for <other store>",
        // so collect every match and let a live order break the tie.
        $candidates = [];

        foreach ($this->restaurants() as $row) {
            $owned = $linkedUser !== null && (string) ($row['owner_id'] ?? '') === $linkedUser;
            $storedPhone = isset($row['phone_number']) ? (string) $row['phone_number'] : null;
            $phone = $this->toWaId($storedPhone) === $waId
                || ($storedPhone !== null && $this->lastTen($storedPhone) === $digits);

            if (! $owned && ! $phone) {
                continue;
            }

            $candidates[] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'city' => $row['city'] ?? null,
                'phone_number' => $row['phone_number'] ?? null,
            ];
        }

        if ($candidates === []) {
            return null;
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        foreach ($candidates as $candidate) {
            if ($this->liveOrders($candidate['id']) !== []) {
                return $candidate;
            }
        }

        return $candidates[0];
    }

    private function linkedUserId(string $waId): ?string
    {
        $rows = $this->get('whatsapp_links', [
            'select' => 'user_id,verified_at',
            'wa_id' => 'eq.'.$waId,
            'limit' => 1,
        ]);

        if (empty($rows[0]['verified_at'])) {
            return null;
        }

        return (string) $rows[0]['user_id'];
    }

    /** Compare phone numbers by their last ten digits: 0803… == 234803… == +234 803… */
    private function lastTen(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);

        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    // ── Orders ─────────────────────────────────────────────────────────────

    /** The kitchen that owns an order — the deterministic answer to "whose desk is this?". */
    public function restaurantIdForOrder(string $orderId): ?string
    {
        $rows = $this->get('orders', [
            'select' => 'id,restaurant_id',
            'id' => 'eq.'.$orderId,
            'limit' => 1,
        ]);

        $id = $rows[0]['restaurant_id'] ?? null;

        return $id !== null ? (string) $id : null;
    }

    /** A store by id, in the same shape storeForWaId() returns. */
    public function storeById(string $restaurantId): ?array
    {
        foreach ($this->restaurants() as $row) {
            if ((string) $row['id'] === $restaurantId) {
                return [
                    'id' => (string) $row['id'],
                    'name' => (string) $row['name'],
                    'city' => $row['city'] ?? null,
                    'phone_number' => $row['phone_number'] ?? null,
                ];
            }
        }

        return null;
    }

    public function liveOrders(string $restaurantId): array
    {
        $rows = $this->get('orders', [
            'select' => self::ORDER_FIELDS,
            'restaurant_id' => 'eq.'.$restaurantId,
            'status' => 'in.('.implode(',', self::LIVE_STATUSES).')',
            'order' => 'created_at.asc',
            'limit' => 10,
        ]);

        return array_map(fn ($row) => $this->describe($row), $rows);
    }

    public function orderFor(string $restaurantId, string $orderId): ?array
    {
        $rows = $this->get('orders', [
            'select' => self::ORDER_FIELDS,
            'id' => 'eq.'.$orderId,
            'restaurant_id' => 'eq.'.$restaurantId,
            'limit' => 1,
        ]);

        if (empty($rows)) {
            return null;
        }

        return $this->describe($rows[0]);
    }

    /**
     * @return array<int, array{name:string,quantity:int,price:float}>
     */
    private function items(string $orderId): array
    {
        $rows = $this->get('order_items', [
            'select' => 'menu_item_id,quantity,price_at_time_of_order',
            'order_id' => 'eq.'.$orderId,
            'limit' => 50,
        ]);

        if (empty($rows)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(array_map(
            fn ($r) => (string) ($r['menu_item_id'] ?? ''),
            $rows,
        ))));

        $names = [];
        if ($ids !== []) {
            foreach ($this->get('menu_items', [
                'select' => 'id,name',
                'id' => 'in.('.implode(',', $ids).')',
            ]) as $item) {
                $names[(string) $item['id']] = (string) $item['name'];
            }
        }

        return array_map(fn ($r) => [
            'name' => $names[(string) ($r['menu_item_id'] ?? '')] ?? 'Item',
            'quantity' => (int) ($r['quantity'] ?? 1),
            'price' => (float) ($r['price_at_time_of_order'] ?? 0),
        ], $rows);
    }

    private function customer(string $userId): array
    {
        if ($userId === '') {
            return ['name' => null, 'phone' => null];
        }

        $rows = $this->get('users', [
            'select' => 'first_name,last_name,phone_number,email',
            'id' => 'eq.'.$userId,
            'limit' => 1,
        ]);

        if (empty($rows)) {
            return ['name' => null, 'phone' => null];
        }

        $row = $rows[0];
        // Profiles store padded names; "henry  falolu" reads as a bug on a
        // kitchen's screen.
        $name = trim((string) preg_replace('/\s+/', ' ', ((string) ($row['first_name'] ?? '')).' '.((string) ($row['last_name'] ?? ''))));

        return [
            'name' => $name !== '' ? $name : null,
            'phone' => $row['phone_number'] ?? null,
        ];
    }

    private function address(string $addressId): ?string
    {
        if ($addressId === '') {
            return null;
        }

        $rows = $this->get('addresses', [
            'select' => '*',
            'id' => 'eq.'.$addressId,
            'limit' => 1,
        ]);

        if (empty($rows)) {
            return null;
        }

        $row = $rows[0];
        $parts = array_filter([
            $row['name'] ?? null,
            trim(((string) ($row['house_number'] ?? '')).' '.((string) ($row['street_address'] ?? $row['street'] ?? ''))),
            $row['city'] ?? null,
            $row['state'] ?? null,
        ], fn ($p) => is_string($p) && trim($p) !== '');

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * The shape the desk and the notification copy both speak.
     *
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function describe(array $row): array
    {
        $orderId = (string) ($row['id'] ?? '');
        $items = $this->items($orderId);
        $customer = $this->customer((string) ($row['user_id'] ?? ''));

        $itemTotal = 0.0;
        foreach ($items as $item) {
            $itemTotal += $item['price'] * $item['quantity'];
        }

        return [
            'id' => $orderId,
            'ref' => $this->orderRef($orderId),
            'status' => (string) ($row['status'] ?? 'pending'),
            'total' => (float) ($row['total_amount'] ?? $itemTotal),
            'items' => $items,
            'customer' => $customer,
            // Present only when the customer ordered for someone else.
            'recipient' => [
                'name' => $row['recipient_name'] ?? null,
                'phone' => $row['recipient_phone'] ?? null,
            ],
            'address' => $this->address((string) ($row['delivery_address_id'] ?? '')),
            'note' => $row['special_instructions'] ?? null,
            'payment' => $this->paymentLabel($row),
            'created_at' => $row['created_at'] ?? null,
            'metadata' => is_array($row['metadata'] ?? null) ? $row['metadata'] : [],
            'restaurant_id' => (string) ($row['restaurant_id'] ?? ''),
            'restaurant_name' => $this->restaurantField((string) ($row['restaurant_id'] ?? ''), 'name'),
            'restaurant_phone' => $this->restaurantField((string) ($row['restaurant_id'] ?? ''), 'phone_number'),
        ];
    }

    private function restaurantField(string $restaurantId, string $field): ?string
    {
        $row = $this->restaurantById($restaurantId);
        $value = $row[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function paymentLabel(array $row): string
    {
        $status = (string) ($row['payment_status'] ?? '');
        $method = (string) ($row['payment_method'] ?? '');

        $paid = $status === 'completed' ? 'paid' : ($status === 'held' ? 'payment held' : 'payment pending');

        return $method !== '' ? $paid.' · '.str_replace('_', ' ', $method) : $paid;
    }

    public function orderRef(string $orderId): string
    {
        return strtoupper(substr((string) preg_replace('/[^a-zA-Z0-9]/', '', $orderId), -8));
    }

    // ── Transitions ────────────────────────────────────────────────────────

    /** @var array<string, array{from:array<int,string>,to:?string}> */
    private const ACTIONS = [
        'accept' => ['from' => ['pending'], 'to' => 'confirmed'],
        'preparing' => ['from' => ['confirmed', 'preparing'], 'to' => 'preparing'],
        'reject' => ['from' => ['pending', 'confirmed'], 'to' => 'rejected'],
        'ready' => ['from' => ['confirmed', 'preparing', 'ready_for_pickup', 'ready'], 'to' => null],
    ];

    public function advance(string $restaurantId, string $orderId, string $action, ?string $note = null): array
    {
        $action = strtolower($action);

        if (! isset(self::ACTIONS[$action])) {
            return ['ok' => false, 'error' => 'unknown_action'];
        }

        $order = $this->orderFor($restaurantId, $orderId);

        if ($order === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        $current = (string) $order['status'];

        if (! in_array($current, self::ACTIONS[$action]['from'], true)) {
            return ['ok' => false, 'error' => 'bad_state', 'status' => $current, 'order' => $order];
        }

        // Already where the store wants it: say so instead of writing a second
        // tracking row (a double-accept must not look like a second event).
        if (self::ACTIONS[$action]['to'] !== null && $current === self::ACTIONS[$action]['to']) {
            return ['ok' => true, 'status' => $current, 'order' => $order];
        }

        if ($action === 'ready' && in_array($current, ['ready_for_pickup', 'ready'], true)) {
            return ['ok' => true, 'status' => $current, 'order' => $order];
        }

        $targets = $action === 'ready'
            ? $this->readyCandidates()
            : [(string) self::ACTIONS[$action]['to']];

        foreach ($targets as $target) {
            $written = $this->writeStatus($order, $target, $current);

            if ($written['ok']) {
                $this->track($orderId, $target, $note);

                return ['ok' => true, 'status' => $target, 'order' => $order];
            }

            if ($written['retry']) {
                continue; // the enum does not have this value; try the next one
            }

            return ['ok' => false, 'error' => 'write_failed', 'status' => $current, 'order' => $order];
        }

        // No ready status exists in the live enum. Record the truth in the
        // timeline instead of inventing a status: the store did mark it ready.
        $this->track($orderId, $current, trim('Ready for pickup. '.($note ?? '')));

        return ['ok' => true, 'status' => $current, 'order' => $order, 'degraded' => true];
    }

    /** @return array<int, string> */
    private function readyCandidates(): array
    {
        $configured = (array) config('whatsapp.stores.ready_statuses', ['ready_for_pickup', 'ready']);
        $candidates = array_values(array_filter(array_map('strval', $configured)));

        return $candidates === [] ? ['ready_for_pickup'] : $candidates;
    }

    /**
     * @return array{ok:bool,retry:bool}
     */
    private function writeStatus(array $order, string $target, string $current): array
    {
        $response = $this->patch('orders', [
            'id' => 'eq.'.$order['id'],
            // Optimistic guard: if the status moved under us, nothing is written.
            'status' => 'eq.'.$current,
        ], [
            'status' => $target,
            'updated_at' => now()->toIso8601String(),
        ]);

        if ($response['ok'] && $response['rows'] !== []) {
            return ['ok' => true, 'retry' => false];
        }

        $body = $response['body'];

        // 22P02 = invalid input value for enum order_status. The live enum has
        // no "ready" state; the caller falls back to a tracking note.
        if ($response['status'] === 400 && (str_contains($body, '22P02') || str_contains($body, 'invalid input value'))) {
            return ['ok' => false, 'retry' => true];
        }

        if ($response['ok'] && $response['rows'] === []) {
            Log::warning("whatsapp.store_status_stale order={$order['id']} expected={$current} target={$target}");

            return ['ok' => false, 'retry' => false];
        }

        Log::warning("whatsapp.store_status_failed order={$order['id']} status={$response['status']} body=".substr($body, 0, 160));

        return ['ok' => false, 'retry' => false];
    }

    private function track(string $orderId, string $status, ?string $note = null): void
    {
        $result = $this->insert('order_tracking', [
            'order_id' => $orderId,
            'status' => $status,
            'location' => null,
            'notes' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 200) : null,
        ]);

        if (! $result['ok']) {
            // The order moved; only the timeline row failed. Say so — support
            // reads this table to reconstruct what happened.
            Log::warning("whatsapp.store_tracking_failed order={$orderId} status={$result['status']} body=".substr($result['body'], 0, 120));
        }
    }

    // ── Notification sweep ─────────────────────────────────────────────────

    public function pendingForNotification(int $limit): array
    {
        $since = now()->subMinutes((int) config('whatsapp.stores.lookback_minutes', 180));

        $rows = $this->get('orders', [
            'select' => self::ORDER_FIELDS,
            'status' => 'eq.pending',
            'created_at' => 'gte.'.$since->toIso8601String(),
            // Card orders are only real once paid; cash orders never carry a
            // completed payment, so both belong here.
            'or' => '(payment_status.eq.completed,payment_method.eq.cash)',
            // Exclude already-notified orders before LIMIT so old stamped rows
            // cannot fill the first page and starve newer orders.
            'metadata->whatsapp_store->>sent_at' => 'is.null',
            'order' => 'created_at.asc',
            'limit' => max(1, $limit),
        ]);

        $fresh = [];
        foreach ($rows as $row) {
            $metadata = is_array($row['metadata'] ?? null) ? $row['metadata'] : [];
            if (isset($metadata['whatsapp_store']['sent_at'])) {
                continue; // already told the kitchen
            }

            $fresh[] = $this->describe($row);
        }

        return $fresh;
    }

    public function storeNumbers(string $restaurantId, ?string $phoneNumber = null): array
    {
        $numbers = [];

        $restaurant = $this->restaurantById($restaurantId);

        $ownerId = $restaurant['owner_id'] ?? null;

        if ($ownerId !== null && $ownerId !== '') {
            foreach ($this->get('whatsapp_links', [
                'select' => 'wa_id,verified_at',
                'user_id' => 'eq.'.$ownerId,
            ]) as $link) {
                if (! empty($link['verified_at']) && ! empty($link['wa_id'])) {
                    $numbers[] = (string) $link['wa_id'];
                }
            }
        }

        $phone = $phoneNumber ?? ($restaurant['phone_number'] ?? null);
        $waId = $this->toWaId($phone);

        if ($waId === null) {
            // A number we cannot turn into something WhatsApp will accept. Say
            // so loudly and send nothing: an order card carries the customer's
            // address and phone, and a mis-normalised number delivers that to a
            // stranger. `store_phone_unusable` is the line to fix the store's
            // record by.
            Log::warning(sprintf(
                'whatsapp.store_phone_unusable store=%s phone=%s',
                $restaurantId,
                $this->maskPhone($phone),
            ));
        } else {
            $business = $this->toWaId((string) config('whatsapp.business_number', ''));

            // The bot must never message itself: a restaurant row carrying the
            // FoodHunts number would otherwise loop cards back into the webhook.
            if ($business === null || $waId !== $business) {
                $numbers[] = $waId;
            }
        }

        return array_values(array_unique($numbers));
    }

    /**
     * A Nigerian mobile number in any of the shapes a form, a spreadsheet and a
     * human actually produce — `0803…`, `803…`, `+234 803…`, `234803…`, and a
     * cell holding two numbers — becomes the `234…` wa_id the Cloud API expects.
     * Anything else returns null, because guessing wrong messages a stranger.
     */
    public function toWaId(?string $phone): ?string
    {
        if (! is_string($phone) || trim($phone) === '') {
            return null;
        }

        $digits = (string) preg_replace('/\D+/', '', $phone);

        if ($digits === '') {
            return null;
        }

        // National significant number: 7/8/9 + 0/1 + 8 digits, with or without
        // the leading 0 and with or without 234.
        if (preg_match('/(?:\+?234|0)?([789][01]\d{8})/', $digits, $m) === 1) {
            return '234'.$m[1];
        }

        // Already country-coded but not a mobile prefix (a landline, say).
        if (preg_match('/^234\d{10}$/', $digits) === 1) {
            return $digits;
        }

        return null;
    }

    private function maskPhone(?string $phone): string
    {
        $digits = is_string($phone) ? (string) preg_replace('/\D+/', '', $phone) : '';

        return $digits === ''
            ? 'empty'
            : 'len='.strlen($digits).' …'.substr($digits, -4);
    }

    public function markNotified(string $orderId, array $waIds): void
    {
        $rows = $this->get('orders', [
            'select' => 'metadata',
            'id' => 'eq.'.$orderId,
            'limit' => 1,
        ]);

        $metadata = is_array($rows[0]['metadata'] ?? null) ? $rows[0]['metadata'] : [];
        $metadata['whatsapp_store'] = [
            'sent_at' => now()->toIso8601String(),
            'wa_ids' => array_values($waIds),
        ];

        $response = $this->patch('orders', ['id' => 'eq.'.$orderId], ['metadata' => $metadata]);

        if (! $response['ok']) {
            // Without the stamp the sweep would send the same order again next
            // minute, so this is the one write that must not fail silently.
            Log::error("whatsapp.store_mark_notified_failed order={$orderId} status={$response['status']}");
        }
    }

    public function markDispatchNotified(string $orderId, array $waIds): void
    {
        $rows = $this->get('orders', [
            'select' => 'metadata',
            'id' => 'eq.'.$orderId,
            'limit' => 1,
        ]);

        $metadata = is_array($rows[0]['metadata'] ?? null) ? $rows[0]['metadata'] : [];
        $metadata['whatsapp_dispatch'] = [
            'sent_at' => now()->toIso8601String(),
            'wa_ids' => array_values($waIds),
        ];

        $response = $this->patch('orders', ['id' => 'eq.'.$orderId], ['metadata' => $metadata]);

        if (! $response['ok']) {
            Log::error("whatsapp.dispatch_mark_failed order={$orderId} status={$response['status']}");
        }
    }
}
