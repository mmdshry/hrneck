<?php

return [
    // Largest accepted file for training media, checklist files and ticket attachments.
    // Kilobytes, because Laravel's `max` rule counts in kilobytes (100 MB = 102400 KB).
    // Keep in sync with UPLOAD_MAX_BYTES in apps/web/src/lib/uploads.ts.
    'max_kb' => 102400,

    // Raster images are decoded and re-encoded in memory, so they keep a smaller cap.
    'image_max_kb' => 10240,
];
