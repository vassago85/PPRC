<?php

use App\Services\Security\TurnstileVerifier;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/*
|--------------------------------------------------------------------------
| TurnstileVerifier
|--------------------------------------------------------------------------
|
| Server-side guard for Cloudflare Turnstile. Local dev and the test suite
| have no secret configured, so the verifier must fail open; a real
| deployment with a secret must reject missing / invalid tokens with a
| validation error keyed to the widget's form field.
|
*/

it('does nothing when no secret is configured', function () {
    Config::set('services.turnstile.secret_key', null);
    Http::fake(); // any call would be an error

    app(TurnstileVerifier::class)->verify(token: null);

    Http::assertNothingSent();
});

it('rejects a missing token when a secret is configured', function () {
    Config::set('services.turnstile.secret_key', 'secret');
    Http::fake();

    try {
        app(TurnstileVerifier::class)->verify(token: null);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('cf-turnstile-response');
    }

    Http::assertNothingSent();
});

it('calls Cloudflare with the token and client IP and passes on success', function () {
    Config::set('services.turnstile.secret_key', 'secret');

    Http::fake([
        'challenges.cloudflare.com/*' => Http::response(['success' => true]),
    ]);

    app(TurnstileVerifier::class)->verify('token-123', '203.0.113.9');

    Http::assertSent(function ($request) {
        return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            && $request['secret'] === 'secret'
            && $request['response'] === 'token-123'
            && $request['remoteip'] === '203.0.113.9';
    });
});

it('rejects a token Cloudflare says is invalid', function () {
    Config::set('services.turnstile.secret_key', 'secret');

    Http::fake([
        'challenges.cloudflare.com/*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']]),
    ]);

    try {
        app(TurnstileVerifier::class)->verify('token-bad', '203.0.113.9');
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('cf-turnstile-response');
    }
});

it('uses the given field name so callers can key the error their own way', function () {
    Config::set('services.turnstile.secret_key', 'secret');

    try {
        app(TurnstileVerifier::class)->verify(token: null, fieldName: 'captcha');
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('captcha')
            ->and($e->errors())->not->toHaveKey('cf-turnstile-response');
    }
});
