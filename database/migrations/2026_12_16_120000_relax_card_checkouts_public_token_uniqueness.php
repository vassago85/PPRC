<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Relax `card_checkouts.public_token`: drop the UNIQUE constraint that was
 * attached when the column was back-filled on 2026-12-16, and normalise any
 * empty-string values to NULL.
 *
 * Why the constraint went away:
 *
 * The column started life as "SS's opaque identifier, used as the path
 * segment on every status GET" — a load-bearing key. The 7-item alignment
 * on 2026-12-16 made `reference` the single authoritative key for status
 * lookups, webhook resolution and reconcile. `public_token` is now purely
 * informational metadata ("which SS receipt does this row belong to?") and
 * any attempt to treat it as a unique key crashed on the first response
 * where SS didn't send it: the response DTO fell back to empty string, the
 * insert wrote '', and the next member collided on that same empty string
 * (Postgres treats '' as a value, not a null, so the unique index catches
 * it). That cost us a real-member 500 — see PDOException 23505 on 2026-12-16
 * 11:24 UTC+2.
 *
 * Fix is defence in depth:
 *  - The DTO now returns null when SS omits public_token (see
 *    CardCheckoutResponse::fromArray).
 *  - This migration drops the unique index so if the DTO ever regresses
 *    again we don't 500; worst case we store two rows with the same token,
 *    which is visible in an ops report but never blocks a member.
 *  - And normalises any empty-string rows already in prod to NULL so the
 *    constraint-less column stays clean.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Normalise before we touch the index. Even without the constraint,
        // empty strings are noise and would make "find the checkout for
        // this public_token" queries ambiguous.
        DB::table('card_checkouts')
            ->where('public_token', '')
            ->update(['public_token' => null]);

        Schema::table('card_checkouts', function (Blueprint $table) {
            // dropUnique with the explicit name because Laravel's generated
            // name (card_checkouts_public_token_unique) is what the earlier
            // ->unique() shorthand created.
            $table->dropUnique(['public_token']);
        });
    }

    public function down(): void
    {
        Schema::table('card_checkouts', function (Blueprint $table) {
            $table->unique('public_token');
        });
    }
};
