<?php

use App\Filament\Admin\Resources\Members\Pages\ListMembers;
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

it('hides empty signup columns and shows how long they have been waiting', function () {
    $choosing = Member::factory()->create([
        'first_name' => 'Ian',
        'last_name' => 'Bakker',
        'membership_number' => null,
        'shooting_disciplines' => ['PRS', 'PR22'],
        'stage_entered_at' => now()->subDays(16),
        'join_date' => now()->subDays(20)->toDateString(),
    ]);

    Livewire::test(ListMembers::class, ['activeTab' => 'onboarding'])
        ->assertOk()
        ->assertTableColumnHidden('membership_number')
        ->assertTableColumnHidden('current_membership_type')
        ->assertTableColumnHidden('expiry_date')
        ->assertTableColumnVisible('waiting')
        ->assertCanSeeTableRecords([$choosing])
        ->assertSee('16 days')
        ->assertSee('PRS')
        ->assertSee('PR22')
        ->assertSee('ui-chip')
        ->assertDontSee('—')
        ->assertSee('Search members');
});

it('shows the same waiting column for people who have not confirmed email', function () {
    $user = User::factory()->unverified()->create();
    $waiting = Member::factory()->create([
        'user_id' => $user->id,
        'membership_number' => null,
        'stage_entered_at' => now()->subDay(),
    ]);

    Livewire::test(ListMembers::class, ['activeTab' => 'awaiting_email'])
        ->assertOk()
        ->assertTableColumnHidden('membership_number')
        ->assertTableColumnVisible('waiting')
        ->assertCanSeeTableRecords([$waiting])
        ->assertSee('1 day');
});

it('keeps number, plan, and expiry on the full roster and leaves gaps blank', function () {
    $current = Member::factory()->active()->create([
        'first_name' => 'Current',
        'last_name' => 'Member',
        'membership_number' => 'PPRC-0181',
    ]);
    $choosing = Member::factory()->create([
        'first_name' => 'Ian',
        'last_name' => 'Bakker',
        'membership_number' => null,
        'expiry_date' => null,
    ]);

    Livewire::test(ListMembers::class, ['activeTab' => 'all'])
        ->assertOk()
        ->assertTableColumnVisible('membership_number')
        ->assertTableColumnVisible('current_membership_type')
        ->assertTableColumnVisible('expiry_date')
        ->assertTableColumnHidden('waiting')
        ->assertCanSeeTableRecords([$current, $choosing])
        ->assertSee($current->formattedMembershipNumber())
        ->assertDontSee('—');
});

it('sorts the signup list longest-waiting first', function () {
    $recent = Member::factory()->create([
        'first_name' => 'Recent',
        'last_name' => 'Signup',
        'stage_entered_at' => now()->subDays(2),
    ]);
    $stuck = Member::factory()->create([
        'first_name' => 'Stuck',
        'last_name' => 'Signup',
        'stage_entered_at' => now()->subDays(40),
    ]);

    Livewire::test(ListMembers::class, ['activeTab' => 'onboarding'])
        ->set('tableSort', 'waiting:desc')
        ->assertCanSeeTableRecords([$stuck, $recent], inOrder: true);
});
