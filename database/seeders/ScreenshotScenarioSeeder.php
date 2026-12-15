<?php

namespace Database\Seeders;

use App\Enums\EventPaymentMethod;
use App\Enums\EventRegistrationStatus;
use App\Enums\MembershipStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\ShopOrderStatus;
use App\Enums\ShopRunStatus;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\MatchFormat;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPayment;
use App\Models\ShopOrder;
use App\Models\ShopRun;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Local-only: stages Paul's test account so every "Pay by card" surface
 * (dashboard, membership, my registrations, shop checkout) has a pending
 * item to render against. Idempotent — re-running just refreshes the rows.
 */
class ScreenshotScenarioSeeder extends Seeder
{
    public function run(): void
    {
        $member = Member::query()
            ->whereHas('user', fn ($q) => $q->where('email', 'p.charsley@gmail.com'))
            ->firstOrFail();

        $membership = $member->memberships()->latest('id')->firstOrFail();

        // 1) Flip the active membership into PendingPayment with a MembershipPayment row
        //    so the dashboard + membership views show EFT details + Pay by card.
        $membership->update(['status' => MembershipStatus::PendingPayment]);

        MembershipPayment::query()
            ->where('membership_id', $membership->id)
            ->where('status', PaymentStatus::Pending)
            ->delete();

        MembershipPayment::create([
            'membership_id' => $membership->id,
            'provider' => PaymentProvider::ManualEft,
            'status' => PaymentStatus::Pending,
            'amount_cents' => $membership->price_cents_snapshot ?? 95000,
            'currency' => 'ZAR',
            'reference' => 'DEMO-MEM-'.strtoupper(Str::random(6)),
        ]);

        // 2) An open match registration for the member, unpaid, so MyRegistrations
        //    offers EFT-upload + Pay by card.
        $format = MatchFormat::query()->where('is_active', true)->first()
            ?? MatchFormat::create([
                'slug' => 'demo-prs-'.Str::random(5),
                'name' => 'PRS',
                'short_name' => 'PRS',
                'is_active' => true,
                'sort_order' => 1,
            ]);

        $event = Event::query()
            ->where('title', 'Demo Open Match')
            ->first()
            ?? Event::create([
                'match_format_id' => $format->id,
                'slug' => 'demo-open-match-'.Str::random(5),
                'title' => 'Demo Open Match',
                'description' => 'Local demo match for screenshots.',
                'start_date' => now()->addWeeks(2)->toDateString(),
                'price_cents' => 25000,
            ]);

        EventRegistration::query()
            ->where('event_id', $event->id)
            ->where('member_id', $member->id)
            ->delete();

        EventRegistration::create([
            'event_id' => $event->id,
            'member_id' => $member->id,
            'status' => EventRegistrationStatus::Registered,
            'fee_cents' => $event->price_cents,
            'payment_reference' => 'DEMO-MATCH-'.strtoupper(Str::random(6)),
            'registered_at' => now(),
        ]);

        // 3) An open shop run with a pending order (status PendingPayment, EFT ref
        //    set, not submitted) so ShopCheckout's EFT panel shows Pay by card.
        $run = ShopRun::query()->where('slug', 'demo-run')->first()
            ?? ShopRun::create([
                'title' => 'Demo Merchandise Run',
                'slug' => 'demo-run',
                'status' => ShopRunStatus::Open,
                'preview_visible' => true,
                'orders_open_at' => now()->subDay(),
                'orders_close_at' => now()->addDays(14),
            ]);

        ShopOrder::query()
            ->where('shop_run_id', $run->id)
            ->where('user_id', $member->user_id)
            ->delete();

        ShopOrder::create([
            'shop_run_id' => $run->id,
            'user_id' => $member->user_id,
            'status' => ShopOrderStatus::PendingPayment,
            'ship_to_name' => trim($member->first_name.' '.$member->last_name),
            'ship_phone' => '0821234567',
            'ship_line1' => '1 Demo Street',
            'ship_city' => 'Pretoria',
            'ship_province' => 'Gauteng',
            'ship_postal_code' => '0001',
            'ship_country' => 'South Africa',
            'subtotal_cents' => 45000,
            'shipping_cents' => 5000,
            'total_cents' => 50000,
            'currency' => 'ZAR',
            'eft_reference' => 'DEMO-SHOP-'.strtoupper(Str::random(6)),
        ]);
    }
}
