<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds `confirmed_at` to shop_orders so CardPaymentSettler can stamp when
 * Paystack confirmed the card charge — distinct from `submitted_at`, which
 * is the manual EFT proof-upload timestamp. Nullable; no backfill needed
 * for the manual-EFT flow, where confirmation is implicit in status=paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->timestampTz('confirmed_at')->nullable()->after('submitted_at');
        });
    }

    public function down(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dropColumn('confirmed_at');
        });
    }
};
