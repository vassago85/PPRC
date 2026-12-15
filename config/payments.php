<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Member-facing EFT / proof-of-payment
    |--------------------------------------------------------------------------
    |
    | When OFF the portal hides EFT instructions, bank details and the
    | proof-of-payment upload from every member-facing payment surface
    | (dashboard, membership, match registrations, shop checkout). Members
    | see the Pay-by-card button on its own instead; if card is also off,
    | they see a "contact the club" fallback.
    |
    | Treasurer / admin paths in Filament are unaffected — staff can still
    | record a manual EFT payment for the odd cheque or cash walk-in. This
    | flag is purely about what the portal offers to members.
    |
    | Defaults to OFF so a freshly-deployed club can't accidentally leave
    | EFT running unchecked. Flip to ON only once someone is actively
    | watching the inbox for proof-of-payment uploads.
    |
    */

    'eft_enabled' => env('PAYMENTS_EFT_ENABLED', false),

];
