<?php
// Compatibility entry point. Never scan legacy client flags or old unpaid invoices.
require_once __DIR__ . '/../utils/autopay_beta.php';
// Only the off switch here: the Stripe key that decides the mode is not loaded yet.
if (pa_autopay_switched_off()) {
    if (PHP_SAPI === 'cli') fwrite(STDERR, "AutoPay is unavailable and disabled.\n");
    exit(78);
}
require __DIR__ . '/process_autopay_collections.php';
