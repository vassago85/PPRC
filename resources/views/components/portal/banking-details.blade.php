@props([
    'payment',
    // When true, render the "Pay by card on Shooting Sports" button. The
    // wire:click target is parameterised so the parent component owns the
    // action. Hidden when the four Shooting Sports settings aren't all set.
    'cardEnabled' => false,
    'cardAction' => 'payByCardMembership',
    // When false, the entire EFT panel (reference, bank details, proof
    // upload) collapses and only the card button remains. If both are
    // false the component renders a "contact the club" fallback instead.
    'eftEnabled' => true,
])

@php
    $bankName = \App\Models\SiteSetting::get('payments.bank.bank', '');
    $accountName = \App\Models\SiteSetting::get('payments.bank.account_name', '');
    $accountNumber = \App\Models\SiteSetting::get('payments.bank.account_number', '');
    $branchCode = \App\Models\SiteSetting::get('payments.bank.branch_code', '');
    $accountType = \App\Models\SiteSetting::get('payments.bank.account_type', 'cheque');
    $bankNotes = \App\Models\SiteSetting::get('payments.bank.notes', '');
    $contactEmail = \App\Models\SiteSetting::get('contact.email', '');
    $panelClasses = $eftEnabled
        ? 'rounded-xl border border-amber-500/20 bg-amber-500/5 p-5 space-y-4'
        : 'rounded-xl border border-white/10 bg-white/5 p-5 space-y-4';
@endphp

<div class="{{ $panelClasses }}">
    @if ($cardEnabled)
        {{-- Switch-over notice. Shown above every payment panel while card
             is live, so renewing members who remember the old EFT-only flow
             spot the new partner-site button without having to read
             everything below. --}}
        <div class="rounded-lg border border-emerald-500/20 bg-emerald-500/10 px-4 py-3 text-xs text-emerald-100">
            <span class="font-semibold text-emerald-300">New:</span>
            memberships, renewals, and match entries can all be paid by card through our Shooting Sports partner page — payment confirms in seconds, no proof-of-payment upload needed. The money still lands in the PPRC bank account.
        </div>
    @endif

    @if ($eftEnabled)
        <div class="flex items-center gap-2">
            <svg class="h-5 w-5 text-amber-400" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 21v-8.25M15.75 21v-8.25M8.25 21v-8.25M3 9l9-6 9 6m-1.5 12V10.332A48.36 48.36 0 0 0 12 9.75c-2.551 0-5.056.2-7.5.582V21M3 21h18M12 6.75h.008v.008H12V6.75Z" />
            </svg>
            <p class="text-sm font-semibold text-amber-300">EFT Payment Details</p>
        </div>

        {{-- Reference highlight --}}
        <div class="rounded-lg border border-white/10 bg-white/5 px-4 py-3 text-center">
            <p class="text-[10px] font-semibold uppercase tracking-widest text-slate-500">Your payment reference</p>
            <p class="mt-1 font-mono text-2xl font-bold tracking-wider text-white">{{ $payment->reference }}</p>
            <p class="mt-1 text-xs text-slate-400">Use this EXACT reference when paying</p>
        </div>
    @endif

    {{-- Amount is always shown regardless of payment method --}}
    <div class="text-center">
        <p class="text-sm text-slate-400">Amount to pay</p>
        <p class="text-2xl font-bold text-white">R {{ number_format($payment->amount_cents / 100, 2) }}</p>
        @if (app(\App\Invoices\InvoiceFactory::class)->canGenerate($payment))
            <a href="{{ \App\Invoices\InvoiceUrl::portal(\App\Enums\InvoiceType::Membership, $payment->id) }}"
               target="_blank" rel="noopener"
               class="mt-2 inline-block text-xs font-medium text-amber-300 hover:text-amber-200">
                View / print invoice
            </a>
        @endif
    </div>

    @if ($eftEnabled)
        {{-- Bank details grid --}}
        @if ($bankName || $accountNumber)
            <div class="rounded-lg border border-white/10 bg-white/5 p-4">
                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3 text-sm">
                    @if ($accountName)
                        <div>
                            <dt class="text-xs text-slate-500">Account name</dt>
                            <dd class="font-medium text-white">{{ $accountName }}</dd>
                        </div>
                    @endif
                    @if ($bankName)
                        <div>
                            <dt class="text-xs text-slate-500">Bank</dt>
                            <dd class="font-medium text-white">{{ $bankName }}</dd>
                        </div>
                    @endif
                    @if ($accountNumber)
                        <div>
                            <dt class="text-xs text-slate-500">Account number</dt>
                            <dd class="font-mono font-medium text-white">{{ $accountNumber }}</dd>
                        </div>
                    @endif
                    @if ($branchCode)
                        <div>
                            <dt class="text-xs text-slate-500">Branch code</dt>
                            <dd class="font-mono font-medium text-white">{{ $branchCode }}</dd>
                        </div>
                    @endif
                    @if ($accountType)
                        <div>
                            <dt class="text-xs text-slate-500">Account type</dt>
                            <dd class="font-medium text-white capitalize">{{ $accountType }}</dd>
                        </div>
                    @endif
                </dl>
            </div>
        @endif

        @if ($bankNotes)
            <p class="text-xs text-slate-400">{{ $bankNotes }}</p>
        @endif
    @endif

    @if ($cardEnabled)
        {{-- Prefer-card shortcut. The "Pay by card on Shooting Sports" copy
             makes it explicit that the member leaves PPRC to pay — Shooting
             Sports is the Paystack merchant site for our subaccount. --}}
        <div @class(['border-t border-white/10 pt-4' => $eftEnabled]) data-testid="membership-pay-by-card">
            <div class="rounded-lg border border-emerald-500/20 bg-emerald-500/5 p-4">
                <p class="text-sm font-semibold text-emerald-300">
                    {{ $eftEnabled ? 'Prefer to pay by card?' : 'Pay by card' }}
                </p>
                <p class="mt-1 text-xs text-slate-300">
                    You'll jump to the Shooting Sports pay page to enter your card details, then come straight back here. The money lands in the PPRC account the same way an EFT would.
                </p>
                <button type="button" wire:click="{{ $cardAction }}" wire:loading.attr="disabled" wire:target="{{ $cardAction }}"
                        class="mt-3 inline-flex items-center gap-2 rounded-lg bg-emerald-500 px-4 py-2 text-sm font-semibold text-slate-950 transition hover:bg-emerald-400 disabled:opacity-60">
                    <span wire:loading.remove wire:target="{{ $cardAction }}">Pay by card on Shooting Sports →</span>
                    <span wire:loading wire:target="{{ $cardAction }}" class="h-4 w-4 animate-spin rounded-full border-2 border-slate-950/30 border-t-slate-950"></span>
                </button>
            </div>
        </div>
    @endif

    @if ($eftEnabled)
        {{-- Upload proof --}}
        <div class="border-t border-white/10 pt-4">
            <p class="text-sm font-medium text-slate-300">Or, once paid by EFT, upload your proof of payment:</p>
            <div class="mt-3 flex flex-col sm:flex-row sm:items-center gap-3">
                <input type="file" wire:model="proofUpload"
                    class="text-sm text-slate-400 file:mr-3 file:rounded-lg file:border-0 file:bg-white/10 file:px-3 file:py-2 file:text-sm file:font-medium file:text-white hover:file:bg-white/15" />
                <button type="button" wire:click="uploadProof({{ $payment->id }})" wire:loading.attr="disabled"
                    class="inline-flex items-center gap-2 rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-slate-950 transition hover:bg-amber-400 disabled:opacity-50">
                    <span wire:loading.remove wire:target="uploadProof({{ $payment->id }})">Upload proof</span>
                    <span wire:loading wire:target="uploadProof({{ $payment->id }})" class="h-4 w-4 animate-spin rounded-full border-2 border-slate-950/30 border-t-slate-950"></span>
                </button>
            </div>
            @error('proofUpload') <p class="mt-2 text-xs text-red-400">{{ $message }}</p> @enderror
        </div>
    @endif

    @if (! $eftEnabled && ! $cardEnabled)
        {{-- Both payment methods disabled — show the committee contact fallback
             so a member never hits a dead end. --}}
        <div class="rounded-lg border border-amber-500/30 bg-amber-500/10 px-4 py-3 text-center">
            <p class="text-sm font-semibold text-amber-200">Payment is temporarily unavailable</p>
            <p class="mt-1 text-xs text-slate-300">
                @if ($contactEmail)
                    Please contact the club to arrange payment: <a href="mailto:{{ $contactEmail }}" class="text-amber-300 hover:text-amber-200">{{ $contactEmail }}</a>
                @else
                    Please contact the club to arrange payment.
                @endif
            </p>
        </div>
    @endif
</div>
