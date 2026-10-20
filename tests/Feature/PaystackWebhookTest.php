<?php

use Illuminate\Support\Facades\Log;

it('rejects a paystack webhook with a forged signature', function () {
    config(['services.paystack.webhook_secret' => 'test-webhook-secret']);

    $body = json_encode([
        'event' => 'charge.success',
        'data' => ['reference' => 'PPRC-1'],
    ], JSON_THROW_ON_ERROR);

    Log::spy();

    $this->call(
        'POST',
        route('webhooks.paystack'),
        server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'not-the-secret'),
        ],
        content: $body,
    )->assertUnauthorized();

    Log::shouldNotHaveReceived('info');
});
