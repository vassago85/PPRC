<?php

namespace App\Livewire\Portal;

use App\Enums\EventRegistrationStatus;
use App\Livewire\Concerns\StartsCardCheckout;
use App\Models\CardCheckout;
use App\Models\EventRegistration;
use App\Models\Member;
use App\Services\Payments\ShootingSports\ShootingSportsGateway;
use App\Support\Payments\CardPayments;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('components.portal.layout')]
#[Title('My Registrations')]
class MyRegistrations extends Component
{
    use StartsCardCheckout;
    use WithFileUploads;

    /** @var array<int, mixed> Proof-of-payment uploads keyed by registration id. */
    public array $proofUploads = [];

    public function mount(): void
    {
        // Only require being signed in. A logged-in user with no linked
        // member profile (fresh signup still at Choosing plan, or a staff
        // account seeded without a Member row) used to get a bare 403
        // white-page here with no nav and no way out. The view now
        // handles a null member with a calm empty state + CTA back to
        // the membership picker, matching portal.documents' behaviour.
        abort_unless(auth()->check(), 403);
    }

    #[Computed]
    public function member(): ?Member
    {
        return auth()->user()?->member;
    }

    /**
     * The member ids the logged-in adult may manage — themselves plus every
     * linked sub-member (juniors, spouse). Every query and action here scopes
     * through this set so a tampered id in a wire:call can never touch a
     * stranger's registration. Returns an empty array for accounts with no
     * linked Member row, so every scoped query naturally finds nothing.
     *
     * @return array<int, int>
     */
    protected function householdMemberIds(): array
    {
        return $this->member?->householdMembers()->pluck('id')->all() ?? [];
    }

    #[Computed]
    public function registrations(): Collection
    {
        if ($this->householdMemberIds() === []) {
            return collect();
        }

        return EventRegistration::query()
            ->whereIn('member_id', $this->householdMemberIds())
            ->with([
                'event' => fn ($q) => $q->with('matchFormat'),
                'member' => fn ($q) => $q->select('id', 'first_name', 'last_name', 'linked_adult_member_id'),
            ])
            ->whereHas('event')
            ->get()
            ->sortByDesc(fn (EventRegistration $r) => $r->event->start_date);
    }

    #[Computed]
    public function upcoming(): Collection
    {
        return $this->registrations->filter(
            fn (EventRegistration $r) => $r->event->start_date->gte(today())
        )->values();
    }

    #[Computed]
    public function past(): Collection
    {
        return $this->registrations->filter(
            fn (EventRegistration $r) => $r->event->start_date->lt(today())
        )->values();
    }

    /**
     * Upcoming entries that still owe an entry fee — what the member needs to
     * pay and upload proof for. Entries marked paid drop off automatically.
     */
    #[Computed]
    public function payable(): Collection
    {
        return $this->upcoming->filter(
            fn (EventRegistration $r) => $r->status !== EventRegistrationStatus::Cancelled
                && $r->awaitingPayment()
        )->values();
    }

    public function withdraw(int $registrationId): void
    {
        // Scoped to the household set so a stranger's registration id 404s
        // rather than silently cancelling their entry — same IDOR-hardened
        // shape as the shop / membership proof paths. A caller with no
        // Member row has an empty set, so findOrFail naturally 404s.
        abort_if($this->householdMemberIds() === [], 404);

        $reg = EventRegistration::query()
            ->whereIn('member_id', $this->householdMemberIds())
            ->whereHas('event', fn ($q) => $q->where('start_date', '>=', today()))
            ->findOrFail($registrationId);

        if ($reg->status === EventRegistrationStatus::Cancelled) {
            session()->flash('flash_error', 'This registration is already cancelled.');
            return;
        }

        $reg->update(['status' => EventRegistrationStatus::Cancelled]);

        unset($this->registrations, $this->upcoming, $this->past, $this->payable);
        session()->flash('flash', 'Withdrawn from ' . $reg->event->title . '.');
    }

    /**
     * Whether the Shooting Sports card gateway is wired up on this deploy.
     * Controls the "Pay by card" button on the payment-due match entry card
     * so a half-configured deploy doesn't surface a button that'd 500 on click.
     */
    #[Computed]
    public function cardEnabled(): bool
    {
        return CardPayments::enabled();
    }

    #[Computed]
    public function eftEnabled(): bool
    {
        return \App\Support\Payments\EftPayments::enabled();
    }

    /**
     * Start a Shooting Sports card checkout for a single payment-due match
     * entry. Household-scoped — the id passed by the UI must belong to a
     * member in this adult's household.
     */
    public function payByCardMatchEntry(ShootingSportsGateway $gateway, int $registrationId)
    {
        $reg = EventRegistration::query()
            ->whereIn('member_id', $this->householdMemberIds())
            ->whereHas('event', fn ($q) => $q->where('start_date', '>=', today()))
            ->with(['event', 'member'])
            ->findOrFail($registrationId);

        if (! $reg->awaitingPayment()) {
            session()->flash('flash_error', 'This entry has nothing left to pay.');
            return null;
        }

        $user = auth()->user();
        $amountCents = (int) ($reg->effectiveFeeCents() ?? 0);

        if ($amountCents <= 0) {
            session()->flash('flash_error', 'This entry has no fee to pay by card.');
            return null;
        }

        return $this->startCardCheckout(
            gateway: $gateway,
            purpose: CardCheckout::PURPOSE_MATCH_ENTRY,
            payableType: EventRegistration::class,
            payableId: $reg->id,
            reference: $reg->paymentReference(),
            amountCents: $amountCents,
            email: (string) $user->email,
            customerName: (string) ($reg->shooterName() ?: $user->name ?? 'PPRC member'),
            description: ($reg->event?->title ?? 'PPRC match').' · '.$reg->shooterName(),
        );
    }

    public function uploadProof(int $registrationId): void
    {
        if (! \App\Support\Payments\EftPayments::enabled()) {
            session()->flash('flash_error', 'EFT proof-of-payment uploads are no longer accepted. Please pay by card instead.');
            return;
        }

        abort_if($this->householdMemberIds() === [], 404);

        $this->validate([
            "proofUploads.$registrationId" => ['required', 'file', 'max:8192', 'mimes:pdf,jpg,jpeg,png'],
        ], [], [
            "proofUploads.$registrationId" => 'proof of payment',
        ]);

        $reg = EventRegistration::query()
            ->whereIn('member_id', $this->householdMemberIds())
            ->findOrFail($registrationId);

        $path = $this->proofUploads[$registrationId]->store('events/proofs', \App\Support\ProofDisk::name());

        $reg->update([
            'payment_proof_path' => $path,
            'proof_submitted_at' => now(),
        ]);

        unset($this->proofUploads[$registrationId]);
        unset($this->registrations, $this->upcoming, $this->past, $this->payable);
        session()->flash('flash', 'Proof of payment uploaded for ' . $reg->event->title . '. The committee will confirm shortly.');
    }

    public function render(): mixed
    {
        return view('livewire.portal.my-registrations');
    }
}
