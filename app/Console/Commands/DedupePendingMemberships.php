<?php

namespace App\Console\Commands;

use App\Enums\MembershipStatus;
use App\Models\Membership;
use App\Models\MembershipPayment;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Collapse duplicate pending memberships per (member, type). The in-flight
 * fix in MembershipIssuer::existingUnpaid() stops this happening for new
 * clicks; this command cleans up rows produced before the fix shipped.
 *
 * For each (member_id, membership_type_id) pair that has more than one
 * `pending_payment` or `pending_approval` row:
 *   - the oldest one is kept
 *   - the siblings are soft-deleted
 *   - their pending MembershipPayment rows are soft-deleted too, so the
 *     treasurer's "No proof uploaded" queue matches what is actually owed
 *
 * Default is dry-run. Pass --apply to write.
 */
class DedupePendingMemberships extends Command
{
    protected $signature = 'memberships:dedupe-pending
        {--apply : Actually soft-delete the duplicates (default is dry-run)}
        {--since-days=90 : Only consider memberships created in the last N days (0 = no limit)}';

    protected $description = 'Collapse duplicate pending memberships per (member, type) down to the oldest one';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $sinceDays = max(0, (int) $this->option('since-days'));

        if (! $apply) {
            $this->warn('DRY RUN — no rows will change. Re-run with --apply to commit.');
        }

        $query = Membership::query()
            ->whereIn('status', [
                MembershipStatus::PendingPayment->value,
                MembershipStatus::PendingApproval->value,
            ]);

        if ($sinceDays > 0) {
            $query->where('created_at', '>=', Carbon::now()->subDays($sinceDays));
        }

        $all = $query->orderBy('created_at')->get();

        $groups = $all->groupBy(fn (Membership $m) => $m->member_id.'|'.$m->membership_type_id)
            ->filter(fn ($rows) => $rows->count() > 1);

        if ($groups->isEmpty()) {
            $this->info('No duplicate pending memberships found. Nothing to do.');

            return self::SUCCESS;
        }

        $kept = 0;
        $removedMemberships = 0;
        $removedPayments = 0;

        foreach ($groups as $key => $rows) {
            [$memberId, $typeId] = explode('|', (string) $key);
            $rows = $rows->values();
            $keeper = $rows->first();
            $duplicates = $rows->slice(1);

            $kept++;

            $this->line("Member #{$memberId}, type #{$typeId}: keeping membership #{$keeper->id}, removing ".$duplicates->count().' duplicate(s)');

            foreach ($duplicates as $dup) {
                $pendingPayments = MembershipPayment::query()
                    ->where('membership_id', $dup->id)
                    ->whereNull('deleted_at')
                    ->where('status', 'pending')
                    ->get();

                $this->line("  - membership #{$dup->id}: {$pendingPayments->count()} pending payment(s)");

                if ($apply) {
                    foreach ($pendingPayments as $payment) {
                        $payment->delete();
                    }
                    $dup->delete();
                }

                $removedMemberships++;
                $removedPayments += $pendingPayments->count();
            }
        }

        $this->newLine();
        $this->table(['metric', 'count'], [
            ['Groups with duplicates', $groups->count()],
            ['Memberships kept', $kept],
            [$apply ? 'Memberships removed' : 'Would remove memberships', $removedMemberships],
            [$apply ? 'Pending payments removed' : 'Would remove pending payments', $removedPayments],
        ]);

        return self::SUCCESS;
    }
}
