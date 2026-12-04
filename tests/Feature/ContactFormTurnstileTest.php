<?php

use App\Mail\ContactFormMessage;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    SiteSetting::put('contact.email', 'secretary@example.org');
});

/*
|--------------------------------------------------------------------------
| Contact form — Turnstile integration
|--------------------------------------------------------------------------
|
| The verifier is a no-op when no secret is configured, so Laragon / test
| runs don't need a token. Once a secret is set in production, a missing
| or Cloudflare-rejected token must block the submission with a flashed
| validation error and the form must not send the mail.
|
*/

it('sends the contact mail when no Turnstile secret is configured', function () {
    Config::set('services.turnstile.secret_key', null);
    Mail::fake();

    $this->post('/contact', validContactPayload())
        ->assertRedirect(route('contact'))
        ->assertSessionHas('contact.status', 'sent');

    Mail::assertSent(ContactFormMessage::class);
});

it('blocks the submission when a Turnstile secret is set and the token is missing', function () {
    Config::set('services.turnstile.secret_key', 'secret');
    Mail::fake();
    Http::fake(); // any outbound call would be an error

    $this->post('/contact', validContactPayload())
        ->assertSessionHasErrors('cf-turnstile-response');

    Mail::assertNothingSent();
    Http::assertNothingSent();
});

it('sends the contact mail when Cloudflare accepts the token', function () {
    Config::set('services.turnstile.secret_key', 'secret');
    Mail::fake();
    Http::fake([
        'challenges.cloudflare.com/*' => Http::response(['success' => true]),
    ]);

    $this->post('/contact', validContactPayload(['cf-turnstile-response' => 'ok-token']))
        ->assertRedirect(route('contact'))
        ->assertSessionHas('contact.status', 'sent');

    Mail::assertSent(ContactFormMessage::class);
});

it('blocks the submission when Cloudflare rejects the token', function () {
    Config::set('services.turnstile.secret_key', 'secret');
    Mail::fake();
    Http::fake([
        'challenges.cloudflare.com/*' => Http::response(['success' => false]),
    ]);

    $this->post('/contact', validContactPayload(['cf-turnstile-response' => 'bad-token']))
        ->assertSessionHasErrors('cf-turnstile-response');

    Mail::assertNothingSent();
});

it('renders the Turnstile widget on the contact page when a site key is configured', function () {
    Config::set('services.turnstile.site_key', 'public-key-abc');

    $this->get('/contact')
        ->assertOk()
        ->assertSee('cf-turnstile', false)
        ->assertSee('public-key-abc', false);
});

it('leaves the Turnstile widget off the contact page when no site key is configured', function () {
    Config::set('services.turnstile.site_key', null);

    $this->get('/contact')
        ->assertOk()
        ->assertDontSee('cf-turnstile', false);
});

/**
 * Keep every test honest about the honeypot and the DNS-validated email, so
 * failures here are about Turnstile rather than the form's other defences.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function validContactPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Paul Charsley',
        'email' => 'paul@pretoriaprc.co.za',
        'subject' => 'Range opening hours',
        'message' => 'Hi committee, what are the opening hours this long weekend?',
        'website' => '',
    ], $overrides);
}
