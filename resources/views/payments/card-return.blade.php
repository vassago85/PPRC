@php
    use App\Enums\CardCheckoutStatus;
    $isPaid = $status === CardCheckoutStatus::Paid;
    $isMismatch = $status === CardCheckoutStatus::Mismatch;
    $isExpired = $status === CardCheckoutStatus::Expired;
@endphp

<x-portal.layout>
    <div class="max-w-xl mx-auto">
        <div class="rounded-2xl border border-white/10 bg-white/[0.03] p-8 text-center">
            @if ($isPaid)
                <div class="flex justify-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-full bg-emerald-500/20 text-emerald-400">
                        <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                        </svg>
                    </div>
                </div>
                <h1 class="mt-5 text-2xl font-bold text-white">Payment received</h1>
                <p class="mt-3 text-sm text-slate-300">
                    Thanks — we've received <span class="font-semibold text-white">R {{ number_format($amountCents / 100, 2) }}</span>
                    for <span class="font-medium">{{ $checkout->reference }}</span>.
                    @if ($paidAt)
                        Paid {{ $paidAt->format('d M Y H:i') }}.
                    @endif
                </p>
                <p class="mt-2 text-xs text-slate-500">
                    Processed by Shooting Sports · Paystack reference
                    <span class="font-mono text-slate-400">{{ $checkout->paystack_reference }}</span>
                </p>
            @elseif ($isMismatch)
                <div class="flex justify-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-full bg-amber-500/20 text-amber-400">
                        <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
                        </svg>
                    </div>
                </div>
                <h1 class="mt-5 text-2xl font-bold text-white">We've flagged this for the treasurer</h1>
                <p class="mt-3 text-sm text-slate-300">
                    The amount Paystack confirmed didn't match what we expected. A committee member will review it and get back to you.
                </p>
            @elseif ($isExpired)
                <div class="flex justify-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-full bg-slate-500/20 text-slate-300">
                        <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6l4 2M12 22a10 10 0 1 1 0-20 10 10 0 0 1 0 20Z" />
                        </svg>
                    </div>
                </div>
                <h1 class="mt-5 text-2xl font-bold text-white">This payment link has expired</h1>
                <p class="mt-3 text-sm text-slate-300">
                    You can try again from the portal — press "Pay by card" one more time and a fresh pay page will open.
                </p>
            @else
                {{-- Pending: the webhook hasn't caught up and fetchCheckout() couldn't confirm. --}}
                <div class="flex justify-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-full bg-sky-500/20 text-sky-300">
                        <svg class="h-7 w-7 animate-spin" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4.75 12a7.25 7.25 0 0 1 12.38-5.12" />
                        </svg>
                    </div>
                </div>
                <h1 class="mt-5 text-2xl font-bold text-white">Still confirming your payment</h1>
                <p class="mt-3 text-sm text-slate-300">
                    Card payments usually confirm straight away. If something's slower than that, we'll email you as soon as Paystack signs it off — no action needed on your side.
                </p>
                <p class="mt-2 text-xs text-slate-500">
                    Reference <span class="font-mono text-slate-400">{{ $checkout->reference }}</span>
                </p>
            @endif

            <div class="mt-8 flex flex-wrap items-center justify-center gap-3">
                <a href="{{ $nextAction['href'] }}"
                   class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-950 transition hover:bg-slate-200">
                    {{ $nextAction['label'] }}
                </a>
                @if (! $isPaid)
                    <a href="{{ route('contact') }}"
                       class="inline-flex items-center gap-2 rounded-lg border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-white transition hover:bg-white/10">
                        Contact the club
                    </a>
                @endif
            </div>
        </div>
    </div>
</x-portal.layout>
