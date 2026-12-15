import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { expect, test } from '@playwright/test';

const execFileAsync = promisify(execFile);

/**
 * Signup happy path — "Join PPRC" → register → verify email → apply for a
 * membership → pending-payment state.
 *
 * Mirrors the family-household spec's shape: an artisan helper handles the
 * things the browser can't (resetting the throwaway user, revealing the
 * PIN that would otherwise only reach the member via email). The test uses
 * `data-testid` selectors on everything that really matters so a UI refresh
 * won't silently stop asserting the real control.
 *
 * Requires `TURNSTILE_SITE_KEY` to be empty in the env this runs against —
 * otherwise the register form will block on the Cloudflare widget. Locally
 * on Laragon the .env leaves it blank, and the CI wrapper is expected to
 * do the same.
 */

const SIGNUP_EMAIL = 'e2e-signup@example.test';
const SIGNUP_PASSWORD = 'Password123!';
const SIGNUP_NAME = 'E2E Signup';

async function resetSignupState(): Promise<void> {
    await execFileAsync('php', ['artisan', 'e2e:signup-smoke', 'reset', `--email=${SIGNUP_EMAIL}`], {
        cwd: process.cwd(),
        env: process.env,
    });
}

async function issuePin(): Promise<string> {
    const { stdout } = await execFileAsync('php', ['artisan', 'e2e:signup-smoke', 'issue-pin', `--email=${SIGNUP_EMAIL}`], {
        cwd: process.cwd(),
        env: process.env,
    });

    const pin = stdout.trim().split(/\r?\n/).pop()?.trim() ?? '';

    if (!/^\d{4,10}$/.test(pin)) {
        throw new Error(`Expected a numeric PIN from e2e:signup-smoke issue-pin, got "${stdout}"`);
    }

    return pin;
}

test.beforeEach(async () => {
    await resetSignupState();
});

test.afterAll(async () => {
    await resetSignupState();
});

test('a prospect can sign up, verify email, and land in pending payment', async ({ page }) => {
    // 1. Public home page → click Join PPRC → lands on /register.
    await page.goto('/');
    await page.locator('[data-testid="home-join-cta"]').first().click();
    await expect(page).toHaveURL(/\/register$/);

    // 2. Fill the register form. The guest "purpose-picker" defaults to
    //    "join", so the real Fortify form is already visible.
    await page.getByLabel('Full name').fill(SIGNUP_NAME);
    await page.getByLabel('Email').fill(SIGNUP_EMAIL);
    await page.getByLabel('Password', { exact: true }).fill(SIGNUP_PASSWORD);
    await page.getByLabel('Confirm password').fill(SIGNUP_PASSWORD);

    await page.locator('[data-testid="register-submit"]').click();

    // 3. Fortify should send us to /email/verify. The verify page auto-issues
    //    a PIN on load; we throw it away and mint a new one via the helper so
    //    we know its plaintext value.
    await expect(page).toHaveURL(/\/email\/verify$/);

    const pin = await issuePin();

    await page.locator('[data-testid="verification-pin-input"]').fill(pin);
    await page.locator('[data-testid="verify-email-submit"]').click();

    // 4. After verify the controller redirects to the Membership picker (no
    //    current membership). The picker should be visible and populated.
    await expect(page).toHaveURL(/\/portal\/membership/);
    const picker = page.locator('[data-testid="membership-picker"]');
    await expect(picker).toBeVisible();

    // Pick the cheapest *paid* offered type — skip R 0.00 rows because
    // MembershipIssuer routes a free type straight to PendingApproval
    // (no money owed, no banking details page), which short-circuits the
    // "banking details visible" leg this spec is supposed to assert. The
    // legacy "Full member — R 0.00" row in the production seed lives in
    // the dropdown for now and would be picked otherwise.
    const select = picker.locator('[data-testid="membership-type-select"]');
    const options = await select.locator('option').all();
    let cheapestIndex = -1;
    let cheapestPrice = Number.POSITIVE_INFINITY;
    for (let i = 1; i < options.length; i++) {
        const text = (await options[i].textContent()) ?? '';
        const match = text.match(/R\s*([\d,.]+)/);
        if (!match) continue;
        const price = Number.parseFloat(match[1].replace(/,/g, ''));
        if (!Number.isFinite(price) || price <= 0) continue;
        if (price < cheapestPrice) {
            cheapestPrice = price;
            cheapestIndex = i;
        }
    }
    if (cheapestIndex < 0) {
        throw new Error('Spec requires at least one paid membership type in the picker.');
    }
    const cheapestValue = await options[cheapestIndex].getAttribute('value');
    if (!cheapestValue) {
        throw new Error('Could not resolve a membership-type <option> value to apply with.');
    }
    await select.selectOption(cheapestValue);

    await picker.locator('[data-testid="membership-submit"]').click();

    // 5. The flash message confirms the application landed; the Current
    //    membership section flips to pending state with banking details for
    //    a paid type. The seeded Standard Membership is R1,500, so this
    //    asserts the PendingPayment branch. (A R0 type would land in
    //    PendingApproval instead — see the cheapest-type filter above.)
    await expect(page.getByText(/Application submitted/i)).toBeVisible();
    await expect(page.getByText(/Pending payment/i).first()).toBeVisible();
});
