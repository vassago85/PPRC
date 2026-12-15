<?php

namespace App\Livewire\Portal;

use App\Enums\MembershipStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\RenewalSource;
use App\Models\Event;
use App\Models\EventResult;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPayment;
use App\Models\MembershipType;
use App\Services\Membership\MembershipTypeService;
use App\Services\Membership\PaymentReferenceGenerator;
use App\Services\Membership\RenewalService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('components.portal.layout')]
#[Title('Dashboard')]
class Dashboard extends Component
{
    use WithFileUploads;

    /**
     * The type the member picked in the Join / Renew dropdown. Covers both
     * the first-time "apply" path and the "renew" path — `renewIntoTypeId`
     * was misleading when a brand-new member with no prior membership
     * clicked the same control.
     */
    public ?int $selectedTypeId = null;

    public $proofUpload = null;

    #[Url(as: 'via', keep: false)]
    public ?string $via = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
    }

    #[Computed]
    public function member(): ?Member
    {
        return auth()->user()?->member;
    }

    #[Computed]
    public function membership(): ?Membership
    {
        return $this->member?->currentMembership();
    }

    #[Computed]
    public function pendingPayment(): ?MembershipPayment
    {
        $m = $this->membership;
        if (! $m || $m->status !== MembershipStatus::PendingPayment) {
            return null;
        }

        return $m->payments->firstWhere('status', PaymentStatus::Pending);
    }

    #[Computed]
    public function needsRenewal(): bool
    {
        $m = $this->membership;

        if (! $m) {
            return true;
        }

        if (in_array($m->status, [MembershipStatus::Expired, MembershipStatus::Cancelled])) {
            return true;
        }

        $window = (int) config('membership.renewal_due_days', 60);
        if ($m->period_end && $m->period_end->diffInDays(now(), absolute: false) > -$window) {
            return true;
        }

        return false;
    }

    /**
     * Granular renewal state for the portal UI:
     *   - 'expiring_soon': active but within membership.renewal_due_days of
     *     period_end, with no pending renewal
     *   - 'pending_payment': renewal started, awaiting EFT
     *   - 'pending_approval': proof uploaded, admin must confirm
     *   - 'expired': membership lapsed, renew to continue
     *   - 'active': membership is fine, no action needed
     *   - 'none': no membership at all
     */
    #[Computed]
    public function renewalState(): string
    {
        $m = $this->membership;

        if (! $m) {
            return 'none';
        }

        $window = (int) config('membership.renewal_due_days', 60);

        return match (true) {
            $m->status === MembershipStatus::PendingApproval => 'pending_approval',
            $m->status === MembershipStatus::PendingPayment => 'pending_payment',
            in_array($m->status, [MembershipStatus::Expired, MembershipStatus::Cancelled]) => 'expired',
            $m->status === MembershipStatus::Active && $m->period_end && $m->period_end->diffInDays(now(), absolute: false) > -$window => 'expiring_soon',
            default => 'active',
        };
    }

    /**
     * When the current membership is still inside its paid period, this is the
     * date the renewal's new period would start — i.e. the day after today's
     * period_end. Shown in the renew CTA so members understand renewing early
     * doesn't shorten their paid time.
     *
     * Returns null for members who have no membership, whose membership has
     * already lapsed, or who are lifetime members (no period_end). In those
     * cases the new period simply starts today, so no reassurance is needed.
     */
    #[Computed]
    public function renewalStartsOn(): ?\Illuminate\Support\Carbon
    {
        $m = $this->membership;

        if (! $m || ! $m->period_end) {
            return null;
        }

        if ($m->period_end->lt(now()->startOfDay())) {
            return null;
        }

        return $m->period_end->copy()->addDay();
    }

    #[Computed]
    public function types(): Collection
    {
        // Pass the member so age-gated types the DOB can't satisfy (e.g.
        // Pensioner at_least 65) are hidden instead of lying about what's
        // available. See MembershipTypeService for the filter semantics.
        return app(MembershipTypeService::class)->activeForRegistration($this->member);
    }

    /**
     * True when the member has no DOB on file and that's hiding age-gated
     * types from the picker. The view uses this to show an "Add your date
     * of birth under Account to see more options" line next to the select,
     * so the member knows why Pensioner (and friends) aren't listed.
     */
    #[Computed]
    public function dobNudgeNeeded(): bool
    {
        return app(MembershipTypeService::class)->hasAgeGatedTypesHiddenByMissingDob($this->member);
    }

    #[Computed]
    public function upcomingMatches(): Collection
    {
        return Event::upcoming()
            ->with('matchFormat')
            ->limit(5)
            ->get();
    }

    #[Computed]
    public function recentResults(): Collection
    {
        $member = $this->member;

        if (! $member) {
            return collect();
        }

        return EventResult::where('member_id', $member->id)
            ->with(['event' => fn ($q) => $q->withTrashed()])
            ->latest('id')
            ->limit(5)
            ->get();
    }

    /**
     * First-time join: the member has no current membership and is choosing
     * a type for the first time. Internally still calls `RenewalService::renew`
     * because the service already handles "no previous membership" correctly
     * (start date = today), but keeping the methods separate lets the UI
     * flash the right message ("application submitted" vs "renewal requested")
     * and lets us slot in anything apply-only later without touching renew.
     */
    public function apply(RenewalService $renewal): void
    {
        $this->submitMembership($renewal, isRenewal: false);
    }

    /**
     * Renew the existing membership into a chosen type. Separate entry point
     * from apply() so the UI can show renewal-flavoured copy and so future
     * renewal-only policies (e.g. "renewing members skip X") don't drift into
     * the first-time path.
     */
    public function renew(RenewalService $renewal): void
    {
        $this->submitMembership($renewal, isRenewal: true);
    }

    protected function submitMembership(RenewalService $renewal, bool $isRenewal): void
    {
        $this->validate(['selectedTypeId' => ['required', 'exists:membership_types,id']]);

        $member = $this->member;

        // A user account that has never been linked to a Member profile
        // (admin/staff seed accounts, imported-but-unresolved users) has
        // nothing to attach a Membership to. Surface it instead of 403ing
        // so the UI can explain, and so Developer / tester accounts don't
        // see a bare permission-denied page.
        if (! $member) {
            session()->flash('flash_error', 'Your account doesn\'t have a member profile yet. Contact the club to get one set up.');
            return;
        }

        if (in_array($this->membership?->status, [MembershipStatus::PendingPayment, MembershipStatus::PendingApproval], true)) {
            session()->flash('flash_error', 'You already have a pending membership — complete the current process first.');
            return;
        }

        $type = MembershipType::findOrFail($this->selectedTypeId);
        $source = $this->via === 'reminder' ? RenewalSource::Reminder : RenewalSource::MemberInitiated;
        $renewal->renew($member, $type, source: $source);

        $this->selectedTypeId = null;
        $this->via = null;
        unset($this->membership, $this->pendingPayment, $this->needsRenewal, $this->renewalState);
        session()->flash('flash', $isRenewal
            ? 'Renewal requested — see your payment details below.'
            : 'Application submitted — see your payment details below.');
    }

    public function uploadProof(int $paymentId): void
    {
        $this->validate(['proofUpload' => ['required', 'file', 'max:8192', 'mimes:pdf,jpg,jpeg,png']]);

        $payment = MembershipPayment::whereHas(
            'membership',
            fn ($q) => $q->where('member_id', $this->member?->id),
        )->findOrFail($paymentId);

        $path = $this->proofUpload->store('memberships/proofs', \App\Support\ProofDisk::name());

        $payment->update([
            'proof_path' => $path,
            'status' => PaymentStatus::Submitted,
            'submitted_at' => now(),
        ]);

        $payment->membership->update(['status' => MembershipStatus::PendingApproval]);

        $this->proofUpload = null;
        unset($this->membership, $this->pendingPayment);
        session()->flash('flash', 'Proof uploaded — the committee will verify shortly.');
    }

    public function render(): mixed
    {
        return view('livewire.portal.dashboard');
    }
}
