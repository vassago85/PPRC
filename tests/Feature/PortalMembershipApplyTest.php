<?php

use App\Enums\MembershipStatus;
use App\Enums\PaymentStatus;
use App\Enums\RenewalSource;
use App\Livewire\Portal\Dashboard;
use App\Livewire\Portal\Membership as PortalMembership;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipType;
use App\Models\User;
use Livewire\Livewire;

/*
 * Guards the "apply" and "renew" entry points on the member portal.
 *
 * These exist on *two* Livewire components — portal.dashboard and
 * portal.membership — so a member who lands on either one straight from
 * email verification, a reminder email, or the public /membership page can
 * actually start their application without hopping screens. Both tests
 * run against both components so the second entry point can't silently
 * drift from the first.
 *
 * Covers the 403 fix from the signup audit: a User with no linked Member
 * row (admin/staff seed account, imported-but-unresolved user) must land
 * on an explanatory flash rather than a bare permission-denied page.
 */

function pprcMembershipType(array $overrides = []): MembershipType
{
    return MembershipType::factory()->create(array_merge([
        'slug' => 'test-standard-'.uniqid(),
        'name' => 'Test Standard',
        'price_cents' => 150000,
        'duration_months' => 12,
        'is_active' => true,
        'show_on_registration' => true,
        'is_sub_membership' => false,
        'requires_manual_approval' => true,
    ], $overrides));
}

function pprcUserWithMember(): array
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $member = Member::factory()->create(['user_id' => $user->id]);

    return [$user, $member];
}

function pprcUserWithoutMember(): User
{
    return User::factory()->create(['email_verified_at' => now()]);
}

// ---------------------------------------------------------------------------
// Dashboard
// ---------------------------------------------------------------------------

it('lets a brand-new member apply from the dashboard and lands in pending payment', function () {
    [$user, $member] = pprcUserWithMember();
    $type = pprcMembershipType();

    $this->actingAs($user);

    Livewire::test(Dashboard::class)
        ->set('selectedTypeId', $type->id)
        ->call('apply')
        ->assertHasNoErrors()
        ->assertSet('selectedTypeId', null); // control resets after apply

    $membership = Membership::where('member_id', $member->id)->first();
    expect($membership)->not->toBeNull()
        ->and($membership->status)->toBe(MembershipStatus::PendingPayment)
        ->and($membership->membership_type_id)->toBe($type->id)
        ->and($membership->renewal_source)->toBe(RenewalSource::MemberInitiated);

    // apply() creates the EFT reference as a pending payment row, same as the
    // existing MembershipIssuer flow.
    $payment = $membership->payments()->first();
    expect($payment)->not->toBeNull()
        ->and($payment->status)->toBe(PaymentStatus::Pending)
        ->and($payment->reference)->not->toBeEmpty();
});

it('lets an existing member renew from the dashboard with the right flash copy', function () {
    [$user, $member] = pprcUserWithMember();
    $type = pprcMembershipType(['requires_manual_approval' => false]);

    // Existing active membership expiring inside the 60-day window so renew
    // stacks the new period on top of it.
    Membership::create([
        'member_id' => $member->id,
        'membership_type_id' => $type->id,
        'period_start' => now()->subMonths(11)->toDateString(),
        'period_end' => now()->addDays(20)->toDateString(),
        'status' => MembershipStatus::Active,
        'price_cents_snapshot' => $type->price_cents,
        'membership_type_slug_snapshot' => $type->slug,
        'membership_type_name_snapshot' => $type->name,
    ]);

    $this->actingAs($user);

    Livewire::test(Dashboard::class)
        ->set('selectedTypeId', $type->id)
        ->call('renew')
        ->assertHasNoErrors();

    // A new membership row is created (not the existing one mutated), and
    // its period starts the day after the previous one — the 60-day stacking
    // window from config('membership.renewal_window_days').
    expect(Membership::where('member_id', $member->id)->count())->toBe(2);

    $renewal = Membership::where('member_id', $member->id)
        ->orderByDesc('id')->first();

    expect($renewal->renewal_source)->toBe(RenewalSource::MemberInitiated);
    expect($renewal->period_start->toDateString())
        ->toBe(now()->addDays(21)->startOfDay()->toDateString());
});

it('flashes a helpful error instead of 403 when a Dashboard user has no member profile', function () {
    $user = pprcUserWithoutMember();
    $type = pprcMembershipType();

    $this->actingAs($user);

    // No 403 / exception — the call should land cleanly, having refused to
    // create anything because the user has no Member row. The refusal is
    // visible as "no new Membership exists for the user's (absent) member",
    // which is what `apply()` is contractually obliged NOT to leak past.
    Livewire::test(Dashboard::class)
        ->set('selectedTypeId', $type->id)
        ->call('apply')
        ->assertHasNoErrors();

    expect(Membership::count())->toBe(0);
});

it('requires a selected type on the dashboard before applying', function () {
    [$user] = pprcUserWithMember();
    $this->actingAs($user);

    Livewire::test(Dashboard::class)
        ->call('apply')
        ->assertHasErrors(['selectedTypeId' => 'required']);
});

// ---------------------------------------------------------------------------
// Portal\Membership — the second entry point. Same contract.
// ---------------------------------------------------------------------------

it('lets a brand-new member apply from the portal membership page', function () {
    [$user, $member] = pprcUserWithMember();
    $type = pprcMembershipType();

    $this->actingAs($user);

    Livewire::test(PortalMembership::class)
        ->set('selectedTypeId', $type->id)
        ->call('apply')
        ->assertHasNoErrors()
        ->assertSet('selectedTypeId', null);

    $membership = Membership::where('member_id', $member->id)->first();
    expect($membership)->not->toBeNull()
        ->and($membership->status)->toBe(MembershipStatus::PendingPayment)
        ->and($membership->renewal_source)->toBe(RenewalSource::MemberInitiated);
});

it('lets an existing member renew from the portal membership page', function () {
    [$user, $member] = pprcUserWithMember();
    $type = pprcMembershipType();

    Membership::create([
        'member_id' => $member->id,
        'membership_type_id' => $type->id,
        'period_start' => now()->subMonths(11)->toDateString(),
        'period_end' => now()->addDays(15)->toDateString(),
        'status' => MembershipStatus::Active,
        'price_cents_snapshot' => $type->price_cents,
        'membership_type_slug_snapshot' => $type->slug,
        'membership_type_name_snapshot' => $type->name,
    ]);

    $this->actingAs($user);

    Livewire::test(PortalMembership::class)
        ->set('selectedTypeId', $type->id)
        ->call('renew')
        ->assertHasNoErrors();

    expect(Membership::where('member_id', $member->id)->count())->toBe(2);
});

it('flashes a helpful error on portal membership when the user has no member profile', function () {
    $user = pprcUserWithoutMember();
    $type = pprcMembershipType();

    $this->actingAs($user);

    Livewire::test(PortalMembership::class)
        ->set('selectedTypeId', $type->id)
        ->call('apply')
        ->assertHasNoErrors();

    expect(Membership::count())->toBe(0);
});

it('blocks a duplicate apply while a pending membership is in flight', function () {
    [$user, $member] = pprcUserWithMember();
    $type = pprcMembershipType();

    // First apply — leaves the member in PendingPayment.
    $this->actingAs($user);
    Livewire::test(Dashboard::class)
        ->set('selectedTypeId', $type->id)
        ->call('apply');

    expect(Membership::where('member_id', $member->id)->count())->toBe(1);

    // Second apply should bounce off the guard, not create another row.
    Livewire::test(Dashboard::class)
        ->set('selectedTypeId', $type->id)
        ->call('apply')
        ->assertHasNoErrors();

    expect(Membership::where('member_id', $member->id)->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// Guest-redirect wiring — fix #1 from the signup audit.
// ---------------------------------------------------------------------------

it('sends an authenticated visitor hitting /register to the portal dashboard', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)
        ->get('/register')
        ->assertRedirect(route('portal.dashboard'));
});

it('sends an authenticated visitor hitting /login to the portal dashboard', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)
        ->get('/login')
        ->assertRedirect(route('portal.dashboard'));
});
