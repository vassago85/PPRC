<?php

namespace App\Console\Commands;

use App\Enums\CardCheckoutStatus;
use App\Models\CardCheckout;
use App\Services\Payments\CardPaymentSettler;
use App\Services\Payments\ShootingSports\CardPaymentsUnavailable;
use App\Services\Payments\ShootingSports\ShootingSportsGateway;
use App\Services\Payments\SettleResult;
use Illuminate\Console\Command;
use Throwable;

/**
 * Safety net for the Shooting Sports card flow. Runs hourly. For every
 * pending card_checkouts row older than --older-than-minutes (default 15),
 * asks Shooting Sports for the authoritative state and settles if paid.
 *
 * This is defence-in-depth, not the happy path: the signed webhook settles
 * most payments within seconds. This command catches the tail cases —
 * PPRC was down when SS called, the webhook queue was stuck, or (the one
 * we care about most) the member closed the pay page before the browser
 * callback fired.
 */
class ReconcileCardPayments extends Command
{
    protected $signature = 'payments:reconcile-card
        {--older-than-minutes=15 : Only check pending checkouts at least this old}
        {--limit=100 : Maximum checkouts to process this run}
        {--dry-run : Report what would happen but do not settle}';

    protected $description = 'Reconcile pending Shooting Sports card checkouts with the partner (hourly safety net).';

    public function handle(ShootingSportsGateway $gateway, CardPaymentSettler $settler): int
    {
        $cutoff = now()->subMinutes((int) $this->option('older-than-minutes'));
        $limit = (int) $this->option('limit');
        $dryRun = (bool) $this->option('dry-run');

        $rows = CardCheckout::query()
            ->where('status', CardCheckoutStatus::Pending->value)
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($rows->isEmpty()) {
            $this->info('No stale pending card checkouts to reconcile.');
            return self::SUCCESS;
        }

        $settled = 0;
        $alreadySettled = 0;
        $mismatched = 0;
        $pending = 0;
        $errors = 0;

        foreach ($rows as $row) {
            if (blank($row->public_token)) {
                // Legacy rows created before the SS contract added public_token
                // can't be reconciled remotely; the member can click Pay by
                // card again to start a fresh checkout.
                $this->warn("Skipping {$row->reference}: no public_token, needs a fresh checkout.");

                continue;
            }

            try {
                $remote = $gateway->fetchCheckout($row->public_token, $row->reference);
            } catch (CardPaymentsUnavailable|Throwable $e) {
                $errors++;
                $this->warn("Fetch failed for {$row->reference}: {$e->getMessage()}");
                continue;
            }

            if ($remote === null) {
                // Shooting Sports has no record of this checkout. Could be an
                // out-of-sync test environment or a signing-secret rotation.
                // Log and move on — don't settle anything we can't confirm.
                $this->warn("Shooting Sports has no record of {$row->reference}; skipping.");
                continue;
            }

            if ($remote->isPaid() && $remote->paidAt && $remote->paystackReference) {
                if ($dryRun) {
                    $this->line("DRY RUN: would settle {$row->reference} for R".number_format($remote->amountCents / 100, 2));
                    $settled++;
                    continue;
                }

                try {
                    $result = $settler->settle(
                        checkout: $row,
                        amountCents: $remote->amountCents,
                        paystackReference: $remote->paystackReference,
                        paidAt: $remote->paidAt,
                    );
                } catch (Throwable $e) {
                    $errors++;
                    $this->error("Settle failed for {$row->reference}: {$e->getMessage()}");
                    continue;
                }

                match ($result) {
                    SettleResult::Settled => $settled++,
                    SettleResult::AlreadySettled => $alreadySettled++,
                    SettleResult::Mismatch => $mismatched++,
                };

                $this->line("{$row->reference}: {$result->value}");

                continue;
            }

            if (in_array($remote->status, ['expired', 'failed'], true) && ! $dryRun) {
                $row->update(['status' => CardCheckoutStatus::Expired]);
                $this->line("{$row->reference}: expired (remote status {$remote->status})");
                continue;
            }

            $pending++;
        }

        $this->newLine();
        $this->info(sprintf(
            'Reconcile complete: %d settled, %d already settled, %d mismatch, %d still pending, %d errors.',
            $settled, $alreadySettled, $mismatched, $pending, $errors,
        ));

        return self::SUCCESS;
    }
}
