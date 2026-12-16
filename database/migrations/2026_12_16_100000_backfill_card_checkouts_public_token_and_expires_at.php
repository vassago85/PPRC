<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill two columns on `card_checkouts` that only live in the edited-
 * in-place version of 2026_12_15_100000_create_card_checkouts_table.
 *
 * On 2026-12-15 the create migration was edited in commit b412b88 to add
 * `public_token` (SS's opaque identifier, the authoritative path segment
 * for follow-up GETs) and `expires_at` (when SS stops accepting payment).
 * Laravel tracks migrations by filename, so prod — which had already run
 * the earlier 2992478 version — never picked those up. The webhook
 * controller's resolveCheckout() falls back to `public_token` for any
 * delivery that only carries the token (SS's standard shape) and 500s
 * with "column public_token does not exist".
 *
 * Both column adds are guarded by Schema::hasColumn() so this is a no-op
 * on dev / CI boxes where the edited create migration already produced
 * them, and a real ALTER TABLE on prod where it didn't.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('card_checkouts', function (Blueprint $table) {
            if (! Schema::hasColumn('card_checkouts', 'public_token')) {
                $table->string('public_token')->nullable()->unique();
            }

            if (! Schema::hasColumn('card_checkouts', 'expires_at')) {
                $table->timestampTz('expires_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('card_checkouts', function (Blueprint $table) {
            if (Schema::hasColumn('card_checkouts', 'expires_at')) {
                $table->dropColumn('expires_at');
            }

            if (Schema::hasColumn('card_checkouts', 'public_token')) {
                $table->dropUnique(['public_token']);
                $table->dropColumn('public_token');
            }
        });
    }
};
