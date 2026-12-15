<?php

use App\Enums\AgeRequirementType;
use App\Livewire\Portal\Dashboard;
use App\Livewire\Portal\Membership as PortalMembership;
use App\Livewire\Portal\MyRegistrations;
use App\Livewire\Portal\MyResults;
use App\Models\Member;
use App\Models\MembershipType;
use App\Models\User;
use App\Services\Membership\MembershipTypeService;
use Livewire\Livewire;

/*
 * Guards the "no member profile" path through the portal. Before this fix
 * a logged-in user without a linked Member row (staff / dev / fresh signup
 * still at Choosing plan) hit bare 403 white-pages on /portal/registrations
 * and /portal/results, and the dashboard tiles still linked them there.
 *
 * Also covers the age-gated membership type filter: Pensioner (at_least 65)
 * must only show up for members whose DOB qualifies — not for accounts with
 * no DOB on file, where showing it was a "pick me, then be rejected" trap.
 */

// ---------------------------------------------------------------------------
// /portal/registrations + /portal/results no longer 403
// ---------------------------------------------------------------------------

it('serves /portal/registrations to a signed-in user with no member profile', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)
        ->get('/portal/registrations')
        ->assertOk()
        ->assertSee('Complete your membership to register for matches', false)
        ->assertSee(route('portal.dashboard').'#renew', false);
});

it('serves /portal/results to a signed-in user with no member profile', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)
        ->get('/portal/results')
        ->assertOk()
        ->assertSee('Results appear here once you', false);
});

it('does not expose other household registrations through the empty state', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $this->actingAs($user);

    // No member means no household — the computed must return an empty
    // collection rather than leaking into every member's registrations.
    Livewire::test(MyRegistrations::class)
        ->assertSet('proofUploads', []);

    // The call shouldn't throw, and the internal household should be empty.
    Livewire::test(MyRegistrations::class)
        ->call('withdraw', 999999)
        ->assertStatus(404);
});

// ---------------------------------------------------------------------------
// Dashboard tiles for users with no current membership
// ---------------------------------------------------------------------------

it('rewrites the Registrations and Results tiles to the picker anchor when no membership exists', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    Member::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    $html = Livewire::test(Dashboard::class)->html();

    // Tiles point at the on-page picker anchor, not the registrations/results
    // pages (which would just show an empty state for this user).
    expect($html)->toContain('Pick a membership first');
    expect($html)->toContain('#renew');
});

it('restores the real tile labels and hrefs once a membership is active', function () {
    [$user, $member] = pprcUserWithMember();

    // Give them an active membership so the tiles should route normally.
    $type = MembershipType::factory()->create([
        'slug' => 'tile-test-'.uniqid(),
        'is_active' => true,
        'show_on_registration' => true,
        'is_sub_membership' => false,
        'duration_months' => 12,
    ]);
    \App\Models\Membership::create([
        'member_id' => $member->id,
        'membership_type_id' => $type->id,
        'period_start' => now()->subMonth(),
        'period_end' => now()->addMonths(11),
        'status' => \App\Enums\MembershipStatus::Active,
        'price_cents_snapshot' => $type->price_cents,
        'membership_type_slug_snapshot' => $type->slug,
        'membership_type_name_snapshot' => $type->name,
    ]);

    $this->actingAs($user);
    $html = Livewire::test(Dashboard::class)->html();

    expect($html)->toContain('>Registrations<');
    expect($html)->toContain('>All results<');
    expect($html)->toContain(route('portal.registrations'));
    expect($html)->toContain(route('portal.results'));
});

// ---------------------------------------------------------------------------
// Age-gated membership type filter + DOB nudge
// ---------------------------------------------------------------------------

it('hides age-gated types from the picker when the member has no DOB on file', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $member = Member::factory()->create([
        'user_id' => $user->id,
        'date_of_birth' => null,
    ]);

    // One always-available type, one age-gated.
    MembershipType::factory()->create([
        'slug' => 'standard-'.uniqid(),
        'name' => 'Standard',
        'is_active' => true, 'show_on_registration' => true,
        'is_sub_membership' => false, 'duration_months' => 12,
    ]);
    MembershipType::factory()->create([
        'slug' => 'pensioner-'.uniqid(),
        'name' => 'Pensioner',
        'is_active' => true, 'show_on_registration' => true,
        'is_sub_membership' => false, 'duration_months' => 12,
        'has_age_requirement' => true,
        'age_requirement_type' => AgeRequirementType::AtLeast,
        'age_min' => 65,
    ]);

    $types = app(MembershipTypeService::class)->activeForRegistration($member);

    expect($types->pluck('name')->all())->toContain('Standard')
        ->and($types->pluck('name')->all())->not->toContain('Pensioner');
});

it('shows age-gated types to a member whose DOB qualifies', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $member = Member::factory()->create([
        'user_id' => $user->id,
        'date_of_birth' => now()->subYears(70)->toDateString(),
    ]);

    MembershipType::factory()->create([
        'slug' => 'pensioner-'.uniqid(),
        'name' => 'Senior',
        'is_active' => true, 'show_on_registration' => true,
        'is_sub_membership' => false, 'duration_months' => 12,
        'has_age_requirement' => true,
        'age_requirement_type' => AgeRequirementType::AtLeast,
        'age_min' => 65,
    ]);

    $types = app(MembershipTypeService::class)->activeForRegistration($member);

    expect($types->pluck('name')->all())->toContain('Senior');
});

it('still shows every registration type when called without a member (brochure page)', function () {
    MembershipType::factory()->create([
        'slug' => 'pensioner-anon-'.uniqid(),
        'name' => 'Anon Pensioner',
        'is_active' => true, 'show_on_registration' => true,
        'is_sub_membership' => false, 'duration_months' => 12,
        'has_age_requirement' => true,
        'age_requirement_type' => AgeRequirementType::AtLeast,
        'age_min' => 65,
    ]);

    $types = app(MembershipTypeService::class)->activeForRegistration(null);

    // Legacy "show everything" behaviour preserved for anonymous viewers.
    expect($types->pluck('name')->all())->toContain('Anon Pensioner');
});

it('flags that a DOB nudge is needed when age-gated types exist but DOB is null', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $member = Member::factory()->create([
        'user_id' => $user->id,
        'date_of_birth' => null,
    ]);
    MembershipType::factory()->create([
        'slug' => 'pensioner-'.uniqid(),
        'is_active' => true, 'show_on_registration' => true,
        'is_sub_membership' => false, 'duration_months' => 12,
        'has_age_requirement' => true,
        'age_requirement_type' => AgeRequirementType::AtLeast,
        'age_min' => 65,
    ]);

    expect(app(MembershipTypeService::class)->hasAgeGatedTypesHiddenByMissingDob($member))->toBeTrue();
});

it('does not flag a DOB nudge when the member has a DOB on file', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $member = Member::factory()->create([
        'user_id' => $user->id,
        'date_of_birth' => now()->subYears(40)->toDateString(),
    ]);

    expect(app(MembershipTypeService::class)->hasAgeGatedTypesHiddenByMissingDob($member))->toBeFalse();
});

// ---------------------------------------------------------------------------
// Admin timeline: "Became a member" tied to activation, not sign-up
// ---------------------------------------------------------------------------

it('does not show "Became a member" on the sign-up date for a Pending signup', function () {
    [$user, $member] = pprcUserWithMember();

    // Fresh signup — Pending, no approved membership.
    $view = app(App\Filament\Admin\Resources\Members\Pages\ViewMember::class);
    $view->record = $member->fresh(['memberships']);

    $titles = collect($view->timeline())->pluck('title')->all();

    expect($titles)->toContain('Signed up');
    expect($titles)->not->toContain('Became a member');
});

it('shows "Became a member" on the activation date once the first membership is approved', function () {
    [$user, $member] = pprcUserWithMember();

    $type = MembershipType::factory()->create([
        'slug' => 'activated-'.uniqid(),
        'is_active' => true, 'show_on_registration' => true,
        'is_sub_membership' => false, 'duration_months' => 12,
    ]);

    $approvedAt = now()->subDays(3);
    \App\Models\Membership::create([
        'member_id' => $member->id,
        'membership_type_id' => $type->id,
        'period_start' => now()->subDays(3)->toDateString(),
        'period_end' => now()->addMonths(12)->toDateString(),
        'status' => \App\Enums\MembershipStatus::Active,
        'approved_at' => $approvedAt,
        'price_cents_snapshot' => $type->price_cents,
        'membership_type_slug_snapshot' => $type->slug,
        'membership_type_name_snapshot' => $type->name,
    ]);

    $view = app(App\Filament\Admin\Resources\Members\Pages\ViewMember::class);
    $view->record = $member->fresh(['memberships']);

    $entry = collect($view->timeline())->firstWhere('title', 'Became a member');

    expect($entry)->not->toBeNull();
    expect($entry['at']->toDateString())->toBe($approvedAt->toDateString());
});
