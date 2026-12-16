<?php

namespace App\Models;

use App\Enums\CardCheckoutStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One row per card payment started from PPRC through the Shooting Sports
 * partner-checkout gateway. See docs/superpowers/specs/2026-12-15-pprc-
 * partner-payments-design.md for the full flow.
 *
 * The morph target is the thing being paid for — a MembershipPayment, an
 * EventRegistration or a ShopOrder — so the settler can act on the right
 * domain object without needing to know what triggered the payment.
 *
 * @property string $payable_type
 * @property int $payable_id
 * @property string $purpose
 * @property string $reference
 * @property int $amount_cents
 * @property string $pay_url
 * @property CardCheckoutStatus $status
 * @property ?string $paystack_reference
 * @property ?\Carbon\CarbonImmutable $paid_at
 * @property ?\Carbon\CarbonImmutable $settled_at
 * @property ?int $created_by_user_id
 */
class CardCheckout extends Model
{
    use HasFactory;

    protected $fillable = [
        'payable_type',
        'payable_id',
        'purpose',
        'reference',
        'amount_cents',
        'public_token',
        'pay_url',
        'expires_at',
        'status',
        'paystack_reference',
        'paid_at',
        'settled_at',
        'created_by_user_id',
    ];

    protected $casts = [
        'amount_cents' => 'integer',
        'status' => CardCheckoutStatus::class,
        'expires_at' => 'immutable_datetime',
        'paid_at' => 'immutable_datetime',
        'settled_at' => 'immutable_datetime',
    ];

    public const PURPOSE_MEMBERSHIP = 'membership';
    public const PURPOSE_MATCH_ENTRY = 'match_entry';
    public const PURPOSE_SHOP_ORDER = 'shop_order';

    /**
     * Admin-triggered smoke test from Site Settings → Payments (Shooting
     * Sports) → "Test card payment (R10)". No payable is attached; the
     * settler no-ops and just stamps paid_at / settled_at so the full
     * webhook round-trip is still exercised against production.
     */
    public const PURPOSE_TEST = 'test';

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * True when settlement has already been applied by webhook or return page
     * or reconcile command. `settled_at` is the idempotency guard — reading
     * it inside the locked transaction stops a duplicate notification from
     * double-settling the same payment.
     */
    public function isSettled(): bool
    {
        return $this->settled_at !== null;
    }

    public function isPending(): bool
    {
        return $this->status === CardCheckoutStatus::Pending;
    }
}
