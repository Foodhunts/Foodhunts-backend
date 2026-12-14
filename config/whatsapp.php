<?php

return [
    /*
    |--------------------------------------------------------------------------
    | WhatsApp Cloud API
    |--------------------------------------------------------------------------
    |
    | The bot is an orchestrator, not a second source of truth. Catalogue,
    | orders, payments and wallets stay in Supabase; this config only holds
    | what Laravel needs to talk to Meta and to Supabase's service role.
    |
    */
    'enabled' => env('WHATSAPP_ENABLED', false),

    'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v21.0'),
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),

    // Where "talk to a person" alerts land. Internal: this is our own WhatsApp
    // number, not the customer's.
    'support_number' => env('WHATSAPP_SUPPORT_NUMBER'),
    'access_token' => env('WHATSAPP_ACCESS_TOKEN'),

    // Language the approved templates were created in. Store order alerts
    // are business-initiated, so they must use a template and it must match
    // the locale the template was approved for.
    'template_language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'en_US'),

    // Meta signs every webhook POST with the app secret; without this the
    // endpoint is an open door that can spend money.
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),

    'supabase' => [
        'url' => env('SUPABASE_URL'),
        'service_key' => env('SUPABASE_SERVICE_ROLE_KEY'),
    ],

    // Conversation tuning.
    'cart_ttl_minutes' => (int) env('WHATSAPP_CART_TTL_MINUTES', 45),
    'max_items_per_order' => (int) env('WHATSAPP_MAX_ITEMS', 20),
    'stores_per_page' => (int) env('WHATSAPP_STORES_PER_PAGE', 8),

    /*
    |--------------------------------------------------------------------------
    | Restaurant side
    |--------------------------------------------------------------------------
    |
    | Paid orders are announced to the kitchen, which pushes them along its own
    | lifecycle from the chat. The live Supabase enum today has no "ready"
    | state, so ready_statuses is tried in order and a value the platform
    | rejects falls through to the next; if none land, the desk records a
    | "Ready for pickup" note on the order timeline instead of inventing a
    | status the customer app cannot render.
    |
    */
    'stores' => [
        'notify' => filter_var(env('WHATSAPP_NOTIFY_STORES', true), FILTER_VALIDATE_BOOL),
        'lookback_minutes' => (int) env('WHATSAPP_STORE_ORDER_LOOKBACK', 180),
        'batch' => (int) env('WHATSAPP_STORE_ORDER_BATCH', 20),
        'ready_statuses' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('WHATSAPP_STORE_READY_STATUSES', 'ready_for_pickup,ready')),
        ))),
        // Shared secret for the Supabase row webhook. Empty means the endpoint
        // answers 403 — never "skip the check".
        'hook_secret' => env('WHATSAPP_STORE_HOOK_SECRET'),

        // People who call the rider: told about every paid order with the
        // customer and restaurant numbers, so a rider can be lined up before
        // the kitchen has even opened the app.
        'dispatch' => [
            'numbers' => array_values(array_filter(array_map(
                static fn (string $n): string => (string) preg_replace('/\D+/', '', $n),
                explode(',', (string) env('WHATSAPP_DISPATCH_NUMBERS', '+2348145467121,+2348087356498,+2348168976367,+2348076346745')),
            ))),
            'template' => env('WHATSAPP_DISPATCH_TEMPLATE', 'dispatch_order_alert'),
        ],

        // Utility template used when a store's number is outside the 24-hour
        // window. Carries Accept / Details quick replies so a kitchen can work
        // the order straight from the notification without opening the app.
        'template' => env('WHATSAPP_STORE_ORDER_TEMPLATE', 'store_new_order_v2'),

        // The FoodHunts WhatsApp number itself. A restaurant row that carries
        // this number must never be messaged — it would loop cards back into
        // our own webhook.
        'business_number' => env('WHATSAPP_BUSINESS_NUMBER', ''),
    ],
];
