<x-site.layout
    title="Membership"
    description="Join Pretoria Precision Rifle Club — register online, pay by card through our Shooting Sports partner page, and start shooting PRS and PR22 matches."
>
    <x-site.section padding="lg">
        <x-site.eyebrow>Membership</x-site.eyebrow>
        <h1 class="mt-3 text-4xl sm:text-5xl font-semibold tracking-tight">Join Pretoria Precision Rifle Club.</h1>
        <p class="mt-5 max-w-2xl text-lg text-slate-300">
            PPRC membership is managed online through the member portal. Register an account, choose a membership
            option, and a committee member will approve your application and issue your membership number.
        </p>
    </x-site.section>

    <x-site.section tone="muted" padding="default">
        <div class="grid gap-6 md:grid-cols-3">
            <x-site.card padding="lg">
                <div class="flex items-center gap-3">
                    <span class="flex h-8 w-8 items-center justify-center rounded-full bg-brand-500/15 text-sm font-semibold text-brand-200 ring-1 ring-inset ring-brand-400/30">1</span>
                    <h3 class="font-semibold text-white">Register an account</h3>
                </div>
                <p class="mt-3 text-sm text-slate-400">
                    Create a login and fill in your shooter profile. Takes a couple of minutes.
                </p>
            </x-site.card>

            <x-site.card padding="lg">
                <div class="flex items-center gap-3">
                    <span class="flex h-8 w-8 items-center justify-center rounded-full bg-brand-500/15 text-sm font-semibold text-brand-200 ring-1 ring-inset ring-brand-400/30">2</span>
                    <h3 class="font-semibold text-white">Pick a membership</h3>
                </div>
                <p class="mt-3 text-sm text-slate-400">
                    Full membership or a pensioner rate for yourself. Juniors and a spouse can be linked to
                    your account once you're joined up — see the tiers below.
                </p>
            </x-site.card>

            <x-site.card padding="lg">
                <div class="flex items-center gap-3">
                    <span class="flex h-8 w-8 items-center justify-center rounded-full bg-brand-500/15 text-sm font-semibold text-brand-200 ring-1 ring-inset ring-brand-400/30">3</span>
                    <h3 class="font-semibold text-white">Pay &amp; get approved</h3>
                </div>
                <p class="mt-3 text-sm text-slate-400">
                    Pay by card on our Shooting Sports partner page — the money lands in the PPRC account the same
                    way an EFT would, and payment confirms within seconds so you're not waiting on an admin to match
                    your proof of payment. A committee member approves your profile and issues your membership number.
                </p>
            </x-site.card>
        </div>

        <div class="mt-12 flex flex-col items-start gap-3 sm:flex-row sm:items-center">
            <x-site.button :href="url('/register')" data-testid="membership-start-cta">Start my application</x-site.button>
            <x-site.button :href="url('/login')" variant="secondary">Sign in to the portal</x-site.button>
            <p class="text-sm text-slate-500 sm:ml-3">Already a member? Sign in to renew or update your details.</p>
        </div>
    </x-site.section>

    <x-site.section padding="default">
        {{-- Example of what the Shooting Sports redirect looks like. Shown
             once on the public page so prospects know card payments live on
             a partner domain, not on pretoriaprc.co.za — and so they're not
             surprised when the portal bounces them there for a match entry. --}}
        <div class="grid gap-10 lg:grid-cols-5 lg:items-center">
            <div class="space-y-4 text-slate-300 lg:col-span-2">
                <x-site.eyebrow>What payment looks like</x-site.eyebrow>
                <h2 class="text-2xl font-semibold tracking-tight text-white sm:text-3xl">The card page lives on Shooting Sports.</h2>
                <p>
                    When you pay — for your membership, a renewal, or a match entry — the portal hands you off to our Shooting Sports partner page with the amount and a PPRC reference already filled in. You pay there, bounce straight back to PPRC, and the money lands in the PPRC bank account the same way an EFT would.
                </p>
                <p>
                    The same page handles every match entry too: book a match in the portal, press <span class="font-semibold text-white">Pay by card on Shooting Sports</span>, and you're entered the moment the card clears.
                </p>
                <p class="text-xs text-slate-500">
                    The example below is an R10 admin smoke-test payment; in production the amount reflects what you're actually paying for.
                </p>
            </div>
            <div class="lg:col-span-3">
                <img
                    src="{{ asset('card-pay-example.png') }}"
                    alt="Example of the Shooting Sports partner payment page branded for Pretoria Precision Rifle Club"
                    class="w-full rounded-xl border border-slate-700/60 shadow-lg"
                    loading="lazy"
                />
            </div>
        </div>
    </x-site.section>

    @if ($types->isNotEmpty())
        {{-- Live tier prices pulled from the same source the portal uses, so
             prospects see the real numbers before they register. Keeps the
             "what does this cost?" question from being a signup-wall. --}}
        <x-site.section padding="default">
            <x-site.eyebrow>Tiers</x-site.eyebrow>
            <h2 class="mt-3 text-2xl font-semibold tracking-tight text-white sm:text-3xl">Membership options</h2>
            <p class="mt-3 max-w-2xl text-slate-300">
                Prices below are the current annual subscription. Juniors and spouses
                linked to a paid-up adult member may qualify for a reduced or free sub-membership.
            </p>

            <div class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($types as $type)
                    <x-site.card padding="lg">
                        <div class="flex items-baseline justify-between gap-3">
                            <h3 class="text-base font-semibold text-white">{{ $type->name }}</h3>
                            <span class="text-right text-lg font-bold text-white">
                                @if ((int) $type->price_cents === 0)
                                    Free
                                @else
                                    R {{ number_format($type->price_cents / 100, 2) }}
                                @endif
                            </span>
                        </div>
                        @if ($type->description)
                            <p class="mt-2 text-sm text-slate-400">{{ $type->description }}</p>
                        @endif
                        @if ($type->duration_months > 0)
                            <p class="mt-3 text-xs text-slate-500">
                                {{ $type->duration_months === 12 ? 'Annual' : $type->duration_months.' months' }}
                            </p>
                        @else
                            <p class="mt-3 text-xs text-slate-500">No expiry</p>
                        @endif
                    </x-site.card>
                @endforeach
            </div>

            <p class="mt-6 text-xs text-slate-500">
                Prices are set by the committee and may change between seasons.
            </p>
        </x-site.section>
    @endif

    <x-site.section tone="muted" padding="default">
        <x-site.eyebrow>Already a member?</x-site.eyebrow>
        <h2 class="mt-3 text-2xl font-semibold tracking-tight text-white sm:text-3xl">Renewing is a one-page job.</h2>
        <p class="mt-3 max-w-2xl text-slate-300">
            Sign in to the member portal, hit "Renew" on your dashboard, and pay by card on our Shooting Sports partner page — renewal confirms in seconds, no proof-of-payment uploads to chase. You can renew up to 60 days before your membership expires; your new year stacks on top of what's left, so you never lose paid time.
        </p>
        <div class="mt-6 flex flex-col items-start gap-3 sm:flex-row sm:items-center">
            <x-site.button :href="route('portal.dashboard')">Sign in &amp; renew</x-site.button>
            <p class="text-sm text-slate-500 sm:ml-3">We'll also email you a reminder when your renewal window opens.</p>
        </div>
    </x-site.section>

    <x-site.section padding="default">
        <div class="grid gap-10 lg:grid-cols-2">
            <div class="space-y-4 text-slate-300">
                <h2 class="text-2xl font-semibold tracking-tight text-white sm:text-3xl">What you get</h2>
                <ul class="space-y-3 text-slate-300">
                    <li class="flex gap-3">
                        <span class="mt-1 block h-1.5 w-1.5 shrink-0 rounded-full bg-brand-400"></span>
                        <span>Entry to PPRC-hosted PRS (centerfire) and PR22 matches at member pricing.</span>
                    </li>
                    <li class="flex gap-3">
                        <span class="mt-1 block h-1.5 w-1.5 shrink-0 rounded-full bg-brand-400"></span>
                        <span>Results and rankings recorded against your profile over the season.</span>
                    </li>
                    <li class="flex gap-3">
                        <span class="mt-1 block h-1.5 w-1.5 shrink-0 rounded-full bg-brand-400"></span>
                        <span>Club comms and match notifications by email.</span>
                    </li>
                    <li class="flex gap-3">
                        <span class="mt-1 block h-1.5 w-1.5 shrink-0 rounded-full bg-brand-400"></span>
                        <span>Junior and sub-member options for family members shooting under an adult.</span>
                    </li>
                </ul>
            </div>
            <div class="space-y-4 text-slate-300">
                <h2 class="text-2xl font-semibold tracking-tight text-white sm:text-3xl">Got a question first?</h2>
                <p>
                    If you'd like to know more before applying — whether PRS is right for you, what gear you need,
                    or how matches are run — drop us a line.
                </p>
                <div class="pt-2">
                    <x-site.button :href="url('/contact')" variant="secondary">Contact the committee</x-site.button>
                </div>
            </div>
        </div>
    </x-site.section>
</x-site.layout>
