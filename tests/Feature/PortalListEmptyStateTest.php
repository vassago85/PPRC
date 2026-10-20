<?php

use App\Livewire\Portal\MyRegistrations;
use App\Livewire\Portal\MyResults;
use App\Models\Member;
use App\Models\User;
use Livewire\Livewire;

it('shows the shared empty state when a member has no registrations', function () {
    $user = User::factory()->create();
    Member::factory()->create(['user_id' => $user->id]);

    Livewire::actingAs($user)
        ->test(MyRegistrations::class)
        ->assertOk()
        ->assertSee('No upcoming registrations.')
        ->assertSee('No past registrations.');
});

it('shows the shared empty state when a member has no results', function () {
    $user = User::factory()->create();
    Member::factory()->create(['user_id' => $user->id]);

    Livewire::actingAs($user)
        ->test(MyResults::class)
        ->assertOk()
        ->assertSee('No results yet.')
        ->assertSee('Once you shoot, your scores will appear here.');
});
