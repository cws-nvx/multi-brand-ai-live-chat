<?php

/*
| Phase 6: receipt photos.
| The image never leaves our server: it is read by the LOCAL reader container.
*/
return [
    // The local reader (docker-compose service "ocr", internal network only).
    'reader_url' => env('RECEIPT_READER_URL', 'http://ocr:8090'),
    'reader_timeout_seconds' => 8,

    // A field read with less certainty than this is shown to staff as "unclear".
    'min_confidence' => 0.80,

    // A receipt matches a deposit with the same amount whose date is within this many days.
    'match_window_days' => 3,

    // Uploads per player per minute (P6-04).
    'uploads_per_minute' => 5,

    // Where the cleaned copies are kept: the PRIVATE disk (storage/app/private).
    'disk' => 'local',
    'directory' => 'receipts',
];
