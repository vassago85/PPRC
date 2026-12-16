<?php

use App\Enums\PaymentStatus;
use App\Filament\Admin\Widgets\Actions\ExpiringMembersWidget;
use App\Filament\Admin\Widgets\Actions\PendingEndorsementsWidget;
use App\Filament\Admin\Widgets\Actions\SaprfUnregisteredWidget;
use App\Filament\Admin\Widgets\Actions\StuckOnboardingWidget;
use App\Filament\Admin\Widgets\Actions\UnmatchedPaymentsWidget;
use App\Filament\Admin\Widgets\Actions\WinBackWidget;
use App\Models\EndorsementRequest;
use App\Models\Member;
use App\Models\Membership;
use App\Models\SaprfShooter;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $admin = User::factory()->create(['email_verified_at' => now()]);
    $admin->assignRole('developer');
    $this->actingAs($admin);
});

it('lists only people stuck in onboarding for more than a week', function () {
    $stuck = Member::factory()->create([
        'stage_entered_at' => now()->subDays(10),
    ]);
    Membership::factory()->create(['member_id' => $stuck->id, 'status' => 'pending_payment']);

    $fresh = Member::factory()->create([
        'stage_entered_at' => now()->subDay(),
    ]);
    Membership::factory()->create(['member_id' => $fresh->id, 'status' => 'pending_payment']);

    Livewire::test(StuckOnboardingWidget::class)
        ->assertCanSeeTableRecords([$stuck])
        ->assertCanNotSeeTableRecords([$fresh]);
});

it('lists members expiring inside 30 days and leaves life members out', function () {
    $expiring = Member::factory()->active(now()->addDays(12)->toDateString())->create();
    $later = Member::factory()->active(now()->addMonths(8)->toDateString())->create();
    $life = Member::factory()->active(now()->addDays(5)->toDateString())->create();
    Membership::factory()->create([
        'member_id' => $life->id,
        'status' => 'active',
        'membership_type_slug_snapshot' => 'life-member',
        'membership_type_name_snapshot' => 'Life Member',
        'period_end' => now()->addYears(90)->toDateString(),
    ]);

    Livewire::test(ExpiringMembersWidget::class)
        ->assertCanSeeTableRecords([$expiring])
        ->assertCanNotSeeTableRecords([$later, $life]);
});

it('lists people who expired in the last 90 days', function () {
    $recent = Member::factory()->expired(now()->subDays(30)->toDateString())->create();
    $old = Member::factory()->expired(now()->subDays(200)->toDateString())->create();

    Livewire::test(WinBackWidget::class)
        ->assertCanSeeTableRecords([$recent])
        ->assertCanNotSeeTableRecords([$old]);
});

it('lists people with an endorsement still awaiting approval', function () {
    $waiting = Member::factory()->active()->create();
    EndorsementRequest::create([
        'member_id' => $waiting->id,
        'reason' => 'Barrel',
        'status' => 'pending',
    ]);

    $done = Member::factory()->active()->create();
    EndorsementRequest::create([
        'member_id' => $done->id,
        'reason' => 'Already issued',
        'status' => 'approved',
    ]);

    Livewire::test(PendingEndorsementsWidget::class)
        ->assertCanSeeTableRecords([$waiting])
        ->assertCanNotSeeTableRecords([$done]);
});

it('lists SAPRF numbers that are not on the federation whitelist', function () {
    $missing = Member::factory()->active()->create([
        'saprf_membership_number' => 'SAPRF-MISSING',
        'saprf_verified_at' => null,
    ]);
    $confirmed = Member::factory()->active()->create([
        'saprf_membership_number' => 'SAPRF-LISTED',
        'saprf_verified_at' => null,
    ]);
    SaprfShooter::create([
        'membership_number' => 'SAPRF-LISTED',
        'first_name' => 'Listed',
        'last_name' => 'Shooter',
    ]);

    Livewire::test(SaprfUnregisteredWidget::class)
        ->assertCanSeeTableRecords([$missing])
        ->assertCanNotSeeTableRecords([$confirmed]);
});

it('lists submitted proofs that have not been confirmed', function () {
    $waiting = Member::factory()->active()->create();
    $submitted = refMembershipPayment($waiting, 'PPRC-WAIT', PaymentStatus::Submitted);

    $paid = Member::factory()->active()->create();
    $confirmed = refMembershipPayment($paid, 'PPRC-DONE', PaymentStatus::Confirmed);

    Livewire::test(UnmatchedPaymentsWidget::class)
        ->assertCanSeeTableRecords([$submitted])
        ->assertCanNotSeeTableRecords([$confirmed]);
});
