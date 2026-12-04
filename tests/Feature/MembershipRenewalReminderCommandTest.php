<?php

use App\Enums\MemberLifecycle;
use App\Enums\MembershipStatus;
use App\Mail\MembershipRenewalReminderMail;
use App\Models\Member;
use App\Models\Membership;
use Illuminate\Support\Facades\Mail;

it('emails a member whose membership expires inside the window', function () {
    Mail::fake();

    Member::factory()->active(now()->addDays(10)->toDateString())->create();

    $this->artisan('members:send-renewal-reminders')->assertSuccessful();

    Mail::assertSent(MembershipRenewalReminderMail::class);
});

it('does not email a lifetime member who still has an expiry date', function () {
    Mail::fake();

    $member = Member::factory()->active(now()->addDays(10)->toDateString())->create();
    $membership = Membership::factory()->create([
        'member_id' => $member->id,
        'status' => MembershipStatus::PendingApproval,
    ]);

    Membership::query()->whereKey($membership->id)->update([
        'status' => MembershipStatus::Active->value,
        'membership_type_slug_snapshot' => 'life-member',
        'membership_type_name_snapshot' => 'Life Member',
        'period_end' => now()->addDays(10)->toDateString(),
    ]);

    Member::query()->whereKey($member->id)->update([
        'lifecycle' => MemberLifecycle::Active->value,
        'expiry_date' => now()->addDays(10)->toDateString(),
    ]);

    $this->artisan('members:send-renewal-reminders')->assertSuccessful();

    Mail::assertNothingSent();
});

it('does not email a lifetime member whose stored expiry has already passed', function () {
    Mail::fake();

    $member = Member::factory()->expired(now()->subDays(20)->toDateString())->create();
    $membership = Membership::factory()->create([
        'member_id' => $member->id,
        'status' => MembershipStatus::PendingApproval,
    ]);

    Membership::query()->whereKey($membership->id)->update([
        'status' => MembershipStatus::Expired->value,
        'membership_type_slug_snapshot' => 'life-member',
        'membership_type_name_snapshot' => 'Life Member',
        'period_end' => now()->subDays(20)->toDateString(),
    ]);

    Member::query()->whereKey($member->id)->update([
        'lifecycle' => MemberLifecycle::Expired->value,
        'expiry_date' => now()->subDays(20)->toDateString(),
    ]);

    $this->artisan('members:send-renewal-reminders')->assertSuccessful();

    Mail::assertNothingSent();
});

it('still emails a member whose later membership is an ordinary one', function () {
    Mail::fake();

    $member = Member::factory()->active(now()->addDays(10)->toDateString())->create();

    $life = Membership::factory()->create([
        'member_id' => $member->id,
        'status' => MembershipStatus::PendingApproval,
    ]);
    $ordinary = Membership::factory()->create([
        'member_id' => $member->id,
        'status' => MembershipStatus::PendingApproval,
    ]);

    Membership::query()->whereKey($life->id)->update([
        'status' => MembershipStatus::Expired->value,
        'membership_type_slug_snapshot' => 'life-member',
        'membership_type_name_snapshot' => 'Life Member',
        'period_end' => now()->subYear()->toDateString(),
        'created_at' => now()->subYears(2),
    ]);

    Membership::query()->whereKey($ordinary->id)->update([
        'status' => MembershipStatus::Active->value,
        'membership_type_slug_snapshot' => 'full-member',
        'membership_type_name_snapshot' => 'Standard Membership',
        'period_end' => now()->addDays(10)->toDateString(),
        'created_at' => now()->subMonth(),
    ]);

    Member::query()->whereKey($member->id)->update([
        'lifecycle' => MemberLifecycle::Active->value,
        'expiry_date' => now()->addDays(10)->toDateString(),
    ]);

    $this->artisan('members:send-renewal-reminders')->assertSuccessful();

    Mail::assertSent(MembershipRenewalReminderMail::class, fn ($mail) => $mail->member->is($member));
});
