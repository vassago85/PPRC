<?php

return [
    /*
    | Legacy flag kept for backwards compatibility. Since 2026-12-15 card
    | payments on PPRC go through Shooting Sports and are enabled whenever
    | the four services.shootingsports.* values are all set in Site Settings
    | — see App\Support\Payments\CardPayments::enabled() for the real check.
    | The shop's "Pay by card" button uses that helper, not this flag.
    */
    'paystack_enabled' => false,
];
