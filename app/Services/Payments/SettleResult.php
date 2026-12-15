<?php

namespace App\Services\Payments;

/**
 * Outcome of CardPaymentSettler::settle(). The webhook controller and the
 * return page use these to decide what response to show / return.
 *
 * - Settled:         work was applied in this call.
 * - AlreadySettled:  checkout had settled_at already — idempotent no-op.
 * - Mismatch:        amount paid != amount owed; flagged for an admin, no
 *                    domain change applied.
 */
enum SettleResult: string
{
    case Settled = 'settled';
    case AlreadySettled = 'already_settled';
    case Mismatch = 'mismatch';
}
