<?php

use App\Enums\MembershipStatus;
use App\Enums\RenewalSource;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipType;
use App\Services\Membership\MembershipIssuer;
use App\Services\Membership\RenewalService;

it('reuses an existing unpaid membership instead of issuing a new one', function () {
    $member = Member::factory()->create();
    $type = MembershipType::factory()->create([
        'requires_manual_approval' => false,
        'price_cents' => 50000,
    ]);

    $first = app(MembershipIssuer::class)->issue($member, $type);
    $second = app(MembershipIssuer::class)->issue($member, $type);

    expect($first->id)->toBe($second->id)
        ->and($member->memberships()->count())->toBe(1)
        ->and($first->payments()->count())->toBe(1);
});

it('issues a fresh membership once the first one has been paid or cancelled', function () {
    $member = Member::factory()->create();
    $type = MembershipType::factory()->create([
        'requires_manual_approval' => false,
        'price_cents' => 50000,
    ]);

    $first = app(MembershipIssuer::class)->issue($member, $type);
    $first->update(['status' => MembershipStatus::Active]);

    $second = app(MembershipIssuer::class)->issue($member, $type);

    expect($second->id)->not->toBe($first->id)
        ->and($member->memberships()->count())->toBe(2);
});

it('renewals go through the same dedupe guard', function () {
    $member = Member::factory()->create();
    $type = MembershipType::factory()->create([
        'requires_manual_approval' => false,
        'price_cents' => 50000,
    ]);

    $first = app(RenewalService::class)->renew($member, $type, null, RenewalSource::MemberInitiated);
    $second = app(RenewalService::class)->renew($member, $type, null, RenewalSource::MemberInitiated);

    expect($first->id)->toBe($second->id)
        ->and($member->memberships()->count())->toBe(1);
});

it('still issues separately when the member switches to a different type', function () {
    $member = Member::factory()->create();
    $standard = MembershipType::factory()->create([
        'requires_manual_approval' => false,
        'price_cents' => 50000,
    ]);
    $family = MembershipType::factory()->create([
        'requires_manual_approval' => false,
        'price_cents' => 90000,
    ]);

    $first = app(MembershipIssuer::class)->issue($member, $standard);
    $second = app(MembershipIssuer::class)->issue($member, $family);

    expect($second->id)->not->toBe($first->id)
        ->and($member->memberships()->count())->toBe(2);
});

it('dedupe-pending command collapses duplicates and keeps the oldest', function () {
    $member = Member::factory()->create();
    $type = MembershipType::factory()->create(['price_cents' => 40000]);

    // Three siblings created out-of-order on purpose, to prove the oldest is kept.
    $middle = Membership::factory()->create([
        'member_id' => $member->id,
        'membership_type_id' => $type->id,
        'status' => 'pending_payment',
        'created_at' => now()->subDays(2),
    ]);
    $oldest = Membership::factory()->create([
        'member_id' => $member->id,
        'membership_type_id' => $type->id,
        'status' => 'pending_payment',
        'created_at' => now()->subDays(5),
    ]);
    $newest = Membership::factory()->create([
        'member_id' => $member->id,
        'membership_type_id' => $type->id,
        'status' => 'pending_payment',
        'created_at' => now()->subDay(),
    ]);

    $this->artisan('memberships:dedupe-pending', ['--apply' => true])
        ->assertSuccessful();

    expect(Membership::query()->whereKey($oldest->id)->exists())->toBeTrue()
        ->and(Membership::query()->whereKey($middle->id)->exists())->toBeFalse()
        ->and(Membership::query()->whereKey($newest->id)->exists())->toBeFalse();
});
