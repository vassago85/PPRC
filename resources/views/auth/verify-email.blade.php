<x-site.auth-layout
    title="Verify email"
    eyebrow="Email verification"
    heading="Enter your verification code."
    subheading="We sent a numeric code to your email. It expires after a while for security — you can request a new one if needed."
>
    @if (session('status') === 'verification-pin-sent')
        <div class="rounded-md border border-emerald-400/30 bg-emerald-400/5 px-4 py-3 text-sm text-emerald-300">
            A new code has been sent to your email.
        </div>
    @endif

    @if (session('status') === 'verification-pin-wait')
        <div class="rounded-md border border-amber-400/30 bg-amber-400/5 px-4 py-3 text-sm text-amber-200">
            Please wait a couple of minutes before requesting another code automatically. You can still use a code from a recent email, or resend below.
        </div>
    @endif

    <form method="POST" action="{{ route('verification.pin.verify') }}" class="mt-6 space-y-5">
        @csrf
        <x-site.input
            name="pin"
            label="Verification code"
            type="text"
            inputmode="numeric"
            autocomplete="one-time-code"
            pattern="[0-9]*"
            maxlength="10"
            required
            autofocus
            data-testid="verification-pin-input"
        />
        <x-site.button type="submit" size="lg" fullWidth data-testid="verify-email-submit">Verify email</x-site.button>
    </form>

    {{-- Resend / sign out row. The helper copy makes the resend button the
         obvious next step when the code didn't arrive, and the contact link
         is the fallback for users whose address is misconfigured on their
         end (bounced welcome mail, Gmail "promotions" filtering, etc). --}}
    <div class="mt-8 space-y-4">
        <p class="text-sm text-slate-300">
            Didn't get the code? Check your spam folder, then request a fresh one.
        </p>
        <div class="flex flex-col sm:flex-row gap-3">
            <form method="POST" action="{{ route('verification.send') }}"
                  x-data="{ cooling: false }"
                  @submit="cooling = true; setTimeout(() => cooling = false, 30000)">
                @csrf
                <x-site.button type="submit" variant="secondary" data-testid="resend-pin-button"
                    ::disabled="cooling"
                    ::class="cooling ? 'opacity-50 cursor-not-allowed' : ''">
                    <span x-show="!cooling">Resend code</span>
                    <span x-show="cooling" x-cloak>Sent — check your inbox</span>
                </x-site.button>
            </form>

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <x-site.button type="submit" variant="secondary">Sign out</x-site.button>
            </form>
        </div>
        <p class="text-xs text-slate-500">
            Still nothing after a minute? Email
            <a href="mailto:membership@pretoriaprc.co.za" class="text-slate-300 hover:text-white">membership@pretoriaprc.co.za</a>
            or <a href="{{ route('contact') }}" class="text-slate-300 hover:text-white">reach the committee</a> — we'll sort it out.
        </p>
    </div>
</x-site.auth-layout>
