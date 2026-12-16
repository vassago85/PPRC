<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The admin "Test card payment (R10)" button creates a card_checkouts row
 * that isn't tied to a membership payment / match entry / shop order — it's
 * just there to prove the integration works end-to-end. Make the morph
 * columns nullable so those rows don't need a dummy payable.
 *
 * The composite index on (payable_type, payable_id) is left in place; both
 * Postgres and MySQL happily index nullable columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('card_checkouts', function (Blueprint $table) {
            $table->string('payable_type')->nullable()->change();
            $table->unsignedBigInteger('payable_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('card_checkouts', function (Blueprint $table) {
            $table->string('payable_type')->nullable(false)->change();
            $table->unsignedBigInteger('payable_id')->nullable(false)->change();
        });
    }
};
