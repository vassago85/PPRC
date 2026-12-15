<?php

namespace App\Livewire\Portal;

use App\Enums\EventRegistrationStatus;
use App\Models\EventRegistration;
use App\Models\Member;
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

    public function uploadProof(int $registrationId): void
    {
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
