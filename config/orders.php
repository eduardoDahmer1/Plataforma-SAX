<?php

return [
    // Presentation only: older orders may have been validated over WhatsApp.
    // Keep the cutoff fixed so their neutral message does not change over time.
    'validation_notice_from' => env('ORDER_VALIDATION_NOTICE_FROM', '2026-12-14T15:17:21+00:00'),
];
