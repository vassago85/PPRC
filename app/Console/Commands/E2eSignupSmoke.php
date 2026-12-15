<?php

namespace App\Console\Commands;

use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPayment;
use App\Models\User;
use App\Services\Auth\EmailVerificationPinService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Helper for the signup Playwright smoke test (`tests/e2e/signup-smoke.spec.ts`).
 *
 * The smoke test drives the real browser flow — click "Join PPRC", register,
 * verify email, pick a membership — and needs two things the browser alone
 * can't do:
 *
 *   1. Guarantee the throwaway test email is NOT already registered
 *      (otherwise `/register` fails validation).
 *   2. Retrieve the numeric PIN that Fortify would normally only reveal to
 *      the user via email, so the test can type it into the verify page.
 *
 * Both are gated behind APP_ENV = local/testing so this can never run in
 * production.
 *
 * Usage (from Playwright's beforeAll):
 *
 *   php artisan e2e:signup-smoke reset --email=e2e-signup@example.test
 *   php artisan e2e:signup-smoke issue-pin --email=e2e-signup@example.test
 *
 * `issue-pin` prints the fresh PIN on stdout as the only line, so the test
 * can capture it with `execFile().stdout.trim()`.
 */
class E2eSignupSmoke extends Command
{
    protected $signature = 'e2e:signup-smoke
                            {mode : One of: reset | issue-pin}
                            {--email=e2e-signup@example.test : The throwaway email to operate on}';

    protected $description = 'Helpers for the signup Playwright smoke test (reset the test user, issue a fresh PIN).';

    public function handle(EmailVerificationPinService $pins): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Refusing to run e2e:signup-smoke outside local/testing.');
            return self::FAILURE;
        }

        $mode = (string) $this->argument('mode');
        $email = strtolower(trim((string) $this->option('email')));

        if ($email === '') {
            $this->error('An --email is required.');
            return self::FAILURE;
        }

        return match ($mode) {
            'reset' => $this->reset($email),
            'issue-pin' => $this->issuePin($pins, $email),
            default => $this->invalidMode($mode),
        };
    }

    protected function reset(string $email): int
    {
        DB::transaction(function () use ($email) {
            $user = User::where('email', $email)->first();

            if (! $user) {
                return;
            }

            // Hard-delete every row the signup flow could have produced:
            // the user, any linked member, their memberships, and payments.
            // soft-deletes would leave the email reserved against the unique
            // index, which is exactly the trap this reset is meant to avoid.
            $member = Member::withTrashed()->where('user_id', $user->id)->first();

            if ($member) {
                $membershipIds = Membership::where('member_id', $member->id)->pluck('id');
                MembershipPayment::whereIn('membership_id', $membershipIds)->delete();
                Membership::where('member_id', $member->id)->forceDelete();
                $member->forceDelete();
            }

            $user->forceDelete();
        });

        $this->info("Reset signup state for {$email}.");

        return self::SUCCESS;
    }

    protected function issuePin(EmailVerificationPinService $pins, string $email): int
    {
        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("No user with email {$email}; did you POST /register first?");
            return self::FAILURE;
        }

        if ($user->hasVerifiedEmail()) {
            $this->error("User {$email} is already verified.");
            return self::FAILURE;
        }

        $pin = $pins->issueAndSend($user);

        // Stdout: plaintext PIN only, so the test can capture it directly
        // with `execFile().stdout.trim()` without parsing around log lines.
        $this->line($pin);

        return self::SUCCESS;
    }

    protected function invalidMode(string $mode): int
    {
        $this->error("Unknown mode '{$mode}'. Use 'reset' or 'issue-pin'.");
        return self::FAILURE;
    }
}
