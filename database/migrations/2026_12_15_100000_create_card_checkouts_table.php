<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_checkouts', function (Blueprint $table) {
            $table->id();

            // Morphable payable — points at MembershipPayment, EventRegistration
            // or ShopOrder depending on purpose. Keeping this generic avoids
            // bolting a paystack_reference and status onto every payable
            // model (the spec rules out that pattern).
            $table->string('payable_type');
            $table->unsignedBigInteger('payable_id');
            $table->index(['payable_type', 'payable_id'], 'card_checkouts_payable_idx');

            // Which product the money is for, mirrored from the request to
            // Shooting Sports so settlement doesn't have to re-derive it from
            // the morph target.
            $table->string('purpose'); // membership | match_entry | shop_order

            // The club's reference sent to Shooting Sports as `partner_reference`
            // — e.g. membership payment reference, registration payment
            // reference, or shop order's eft_reference. Unique per PPRC
            // because Shooting Sports keys the checkout off this plus their
            // partner_site_id.
            $table->string('reference')->unique();

            // Snapshot at the time the checkout was started. If the owed amount
            // ever changes before settlement, CardPaymentSettler flags it as
            // a mismatch instead of silently settling.
            $table->unsignedBigInteger('amount_cents');

            // Shooting Sports' own opaque identifier for the checkout. This
            // is the authoritative path segment on every follow-up GET; our
            // own `reference` is only accepted as a cross-check query string.
            // Nullable because we persist the row before the API returns.
            $table->string('public_token')->nullable()->unique();

            // Returned by Shooting Sports when the checkout is created. Stored
            // so a member clicking "Pay by card" a second time inside the
            // live window gets sent back to the same pay page instead of
            // generating a fresh token.
            $table->string('pay_url');

            // When the SS checkout stops accepting payments. The reconcile
            // command uses this to decide whether an in-doubt checkout is
            // still worth polling or should be flipped to expired locally.
            $table->timestampTz('expires_at')->nullable();

            // pending  → created, member hasn't paid yet
            // paid     → Shooting Sports confirmed the card charge
            // failed   → Paystack declined; SS fires partner_checkout.failed
            // expired  → SS let the checkout expire (hourly job on their side)
            // mismatch → paid amount != owed amount, needs an admin
            $table->string('status')->default('pending');

            // Paystack reference comes back on the notification or via the
            // return-page fetch. Unique when set so a duplicate notification
            // can't pretend to be a second payment.
            $table->string('paystack_reference')->nullable()->unique();

            // paid_at: when Paystack confirmed the charge (from the partner)
            // settled_at: when CardPaymentSettler actually applied it to the
            // payable. Having the two timestamps separate is the idempotency
            // guard — a notification arriving after the return-page settled
            // sees settled_at and no-ops.
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('settled_at')->nullable();

            // Who kicked it off (for admin forensics). Nullable because a
            // system-initiated payment (reconcile command, say) has no user.
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['status', 'created_at'], 'card_checkouts_status_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_checkouts');
    }
};
