<?php

use App\Enums\LifecycleStage;
use App\Enums\MemberLifecycle;
use App\Filament\Admin\Resources\People\Pages\ListPeople;
use App\Models\Member;
use App\Models\Membership;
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

it('puts each lifecycle stage on its own tab', function () {
    $prospect = Member::factory()->create(['first_name' => 'Pat', 'last_name' => 'Prospect']);

    $onboarding = Member::factory()->create(['first_name' => 'Olive', 'last_name' => 'Onboarding']);
    Membership::factory()->create(['member_id' => $onboarding->id, 'status' => 'pending_payment']);

    $active = Member::factory()->active(now()->addMonths(6)->toDateString())->create([
        'first_name' => 'Alex',
        'last_name' => 'Active',
    ]);

    $expiring = Member::factory()->active(now()->addDays(10)->toDateString())->create([
        'first_name' => 'Erin',
        'last_name' => 'Expiring',
    ]);

    $lapsed = Member::factory()->expired(now()->subDays(20)->toDateString())->create([
        'first_name' => 'Lee',
        'last_name' => 'Lapsed',
    ]);

    $life = Member::factory()->expired(now()->subYear()->toDateString())->create([
        'first_name' => 'Leslie',
        'last_name' => 'Life',
    ]);
    Membership::factory()->create([
        'member_id' => $life->id,
        'status' => 'active',
        'membership_type_slug_snapshot' => 'life-member',
        'membership_type_name_snapshot' => 'Life Member',
        'period_end' => now()->addYears(80)->toDateString(),
    ]);

    $abandoned = Member::factory()->abandoned()->create([
        'first_name' => 'Andy',
        'last_name' => 'Abandoned',
    ]);

    $resigned = Member::factory()->resigned()->create([
        'first_name' => 'Riley',
        'last_name' => 'Resigned',
    ]);

    expect($prospect->fresh()->lifecycleStage())->toBe(LifecycleStage::Prospect)
        ->and($onboarding->fresh()->lifecycleStage())->toBe(LifecycleStage::Onboarding)
        ->and($active->fresh()->lifecycleStage())->toBe(LifecycleStage::Active)
        ->and($expiring->fresh()->lifecycleStage())->toBe(LifecycleStage::Expiring)
        ->and($lapsed->fresh()->lifecycleStage())->toBe(LifecycleStage::Lapsed)
        ->and($life->fresh()->lifecycleStage())->toBe(LifecycleStage::Life)
        ->and($abandoned->fresh()->lifecycleStage())->toBe(LifecycleStage::Abandoned)
        ->and($resigned->fresh()->lifecycleStage())->toBe(LifecycleStage::Resigned);

    Livewire::test(ListPeople::class, ['activeTab' => 'prospect'])
        ->assertCanSeeTableRecords([$prospect])
        ->assertCanNotSeeTableRecords([$onboarding, $active, $expiring, $lapsed, $life, $abandoned, $resigned]);

    Livewire::test(ListPeople::class, ['activeTab' => 'onboarding'])
        ->assertCanSeeTableRecords([$onboarding])
        ->assertCanNotSeeTableRecords([$prospect, $active]);

    Livewire::test(ListPeople::class, ['activeTab' => 'active'])
        ->assertCanSeeTableRecords([$active])
        ->assertCanNotSeeTableRecords([$expiring, $life, $lapsed]);

    Livewire::test(ListPeople::class, ['activeTab' => 'expiring'])
        ->assertCanSeeTableRecords([$expiring])
        ->assertCanNotSeeTableRecords([$active, $life]);

    Livewire::test(ListPeople::class, ['activeTab' => 'lapsed'])
        ->assertCanSeeTableRecords([$lapsed])
        ->assertCanNotSeeTableRecords([$life, $resigned, $expiring]);

    Livewire::test(ListPeople::class, ['activeTab' => 'life'])
        ->assertCanSeeTableRecords([$life])
        ->assertCanNotSeeTableRecords([$lapsed, $expiring]);

    Livewire::test(ListPeople::class, ['activeTab' => 'abandoned'])
        ->assertCanSeeTableRecords([$abandoned])
        ->assertCanNotSeeTableRecords([$prospect, $onboarding]);

    Livewire::test(ListPeople::class, ['activeTab' => 'all'])
        ->assertCanSeeTableRecords([$resigned, $life, $prospect]);
});

it('keeps a suspended member on the stage underneath the suspension', function () {
    $member = Member::factory()->active(now()->addMonths(4)->toDateString())->suspended()->create();

    expect($member->fresh()->lifecycleStage())->toBe(LifecycleStage::Active)
        ->and($member->lifecycle)->toBe(MemberLifecycle::Active);

    Livewire::test(ListPeople::class, ['activeTab' => 'active'])
        ->assertCanSeeTableRecords([$member])
        ->assertSee('suspended');
});
