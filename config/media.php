<?php

return [
    'driver' => env('MEDIA_STORAGE_DRIVER', 'legacy'),
    'public_base_url' => env('R2_PUBLIC_URL'),
    'private_url_ttl_minutes' => (int) env('MEDIA_PRIVATE_URL_TTL_MINUTES', 10),
    'limits' => [
        'public_image_kb' => (int) env('MEDIA_PUBLIC_IMAGE_MAX_KB', 5120),
        // Restaurant clips: a 2-minute phone video is 60–120 MB before the app
        // compresses it, so the transport limit is generous and the client-side
        // cap (25 MB post-compression) is what actually governs.
        'public_video_kb' => (int) env('MEDIA_PUBLIC_VIDEO_MAX_KB', 51200),
        'private_document_kb' => (int) env('MEDIA_PRIVATE_DOCUMENT_MAX_KB', 10240),
    ],
];
