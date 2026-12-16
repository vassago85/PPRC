<?php

use App\Filament\Admin\Resources\Members\Pages\ViewMember;
use App\Filament\Admin\Resources\Members\RelationManagers\ClubBadgesRelationManager;
use App\Filament\Admin\Resources\Members\RelationManagers\MembershipsRelationManager;
use App\Filament\Admin\Resources\People\PeopleResource;
use App\Filament\Admin\Resources\People\RelationManagers\EndorsementsRelationManager;
use App\Filament\Admin\Resources\People\RelationManagers\MatchesRelationManager;
use App\Filament\Admin\Resources\People\RelationManagers\PaymentsRelationManager;
use App\Models\EndorsementRequest;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->admin = User::factory()->create(['email_verified_at' => now()]);
    $this->admin->assignRole('developer');
    $this->actingAs($this->admin);
});

it('loads every person detail tab', function () {
    $member = Member::factory()->active()->create([
        'saprf_membership_number' => 'SAPRF-42',
        'saprf_notes' => 'Waiting on the federation',
    ]);
    EndorsementRequest::create([
        'member_id' => $member->id,
        'reason' => 'New rifle',
        'status' => 'pending',
    ]);

    $relations = PeopleResource::getRelations();
    expect($relations)->toContain(
        MembershipsRelationManager::class,
        EndorsementsRelationManager::class,
        ClubBadgesRelationManager::class,
        PaymentsRelationManager::class,
        MatchesRelationManager::class,
    );

    foreach ([
        'overview' => 'At a glance',
        'memberships' => 'No memberships on file yet',
        'onboarding' => 'Current stage',
        'endorsements' => 'New rifle',
        'badges' => 'No badges awarded yet',
        'saprf' => 'Waiting on the federation',
        'payments' => 'No payments on file',
        'matches' => 'entered a match yet',
        'notes' => 'Committee notes',
    ] as $tab => $needle) {
        Livewire::test(ViewMember::class, ['record' => $member->id, 'tab' => $tab])
            ->assertOk()
            ->assertSet('tab', $tab)
            ->assertSee($needle);
    }
});

it('redirects the old member url to people', function () {
    $member = Member::factory()->create();

    $this->get('/admin/members/'.$member->id)
        ->assertRedirect('/admin/people/'.$member->id);
});
