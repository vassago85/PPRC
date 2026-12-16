<?php

use App\Filament\Admin\Resources\People\Pages\ListPeople;
use App\Models\Member;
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

it('shows the person, their stage, and the membership number under the name', function () {
    $member = Member::factory()->active()->create([
        'first_name' => 'Current',
        'last_name' => 'Member',
        'membership_number' => 'PPRC-0181',
    ]);

    Livewire::test(ListPeople::class, ['activeTab' => 'all'])
        ->assertOk()
        ->assertCanSeeTableRecords([$member])
        ->assertSee('Current Member')
        ->assertSee('Active')
        ->assertSee($member->formattedMembershipNumber())
        ->assertSee('Search people');
});
