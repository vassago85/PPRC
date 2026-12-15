<?php

use App\Models\SiteSetting;
use Illuminate\Database\Migrations\Migration;

/**
 * The direct-to-Paystack integration on PPRC was replaced by the Shooting
 * Sports partner-checkout flow (see docs/superpowers/specs/2026-12-15-pprc-
 * partner-payments-design.md). Any leftover payments.paystack.* rows in
 * site_settings would be unread by the new code but still visible if a
 * developer went hunting — drop them so the table only shows what's live.
 */
return new class extends Migration
{
    public function up(): void
    {
        $keys = [
            'payments.paystack.public_key',
            'payments.paystack.secret_key',
            'payments.paystack.webhook_secret',
            'payments.paystack.currency',
        ];

        try {
            SiteSetting::whereIn('key', $keys)->delete();
        } catch (\Throwable) {
            // Running in a context where site_settings doesn't exist yet
            // (early CI boot) is fine — nothing to clean up.
        }
    }

    public function down(): void
    {
        // No restore — the old settings were plaintext keys we don't want
        // round-tripping back in on rollback.
    }
};
