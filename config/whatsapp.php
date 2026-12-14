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

    // Language the approved templates were created in, and the shared secret the
    // orders pipeline uses to call /api/whatsapp/store-order server-to-server.
    'template_language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'en_US'),
    'internal_token' => env('WHATSAPP_INTERNAL_TOKEN'),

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
];
