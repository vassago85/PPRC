<?php

namespace App\Providers;

use App\Models\SiteSetting;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Overrides certain config() values from the database at boot time, so that
 * changes made in the Admin → Site settings screen take effect without having
 * to redeploy or edit .env.
 *
 * We guard with a schema check because this provider boots on every artisan
 * call, including `migrate` where the site_settings table may not exist yet.
 */
class RuntimeConfigServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        try {
            if (! Schema::hasTable('site_settings')) {
                return;
            }
        } catch (Throwable) {
            return;
        }

        try {
            $this->applyMailConfig();
            $this->applyStorageConfig();
            $this->applyShootingSportsConfig();
            $this->applyEftConfig();
            $this->applyContactConfig();
            $this->applyTurnstileConfig();
        } catch (Throwable) {
            // Never allow a bad / missing setting to crash the framework boot.
        }
    }

    protected function applyMailConfig(): void
    {
        if (blank(config('mail.mailers.mailgun'))) {
            config(['mail.mailers.mailgun' => ['transport' => 'mailgun']]);
        }

        $transport = (string) SiteSetting::get('mail.transport', '');
        $domain = SiteSetting::get('mail.mailgun.domain');
        $secret = SiteSetting::get('mail.mailgun.secret');
        $endpoint = SiteSetting::get('mail.mailgun.endpoint');
        $fromAddress = SiteSetting::get('mail.from.address');
        $fromName = SiteSetting::get('mail.from.name');

        $smtpHost = SiteSetting::get('mail.smtp.host');
        $smtpPort = SiteSetting::get('mail.smtp.port');
        $smtpUser = SiteSetting::get('mail.smtp.username');
        $smtpPass = SiteSetting::get('mail.smtp.password');
        $smtpEnc = SiteSetting::get('mail.smtp.encryption');

        if (filled($domain)) {
            config(['services.mailgun.domain' => $domain]);
        }

        if (filled($secret)) {
            config(['services.mailgun.secret' => $secret]);
        }

        if (filled($endpoint)) {
            config(['services.mailgun.endpoint' => $endpoint]);
        }

        if (filled($fromAddress)) {
            config([
                'mail.from.address' => $fromAddress,
                'mail.from.name' => $fromName ?: config('mail.from.name'),
            ]);
        }

        $smtpMailer = config('mail.mailers.smtp', []);
        if (filled($smtpHost)) {
            $smtpMailer['host'] = $smtpHost;
        }
        if (filled($smtpPort)) {
            $smtpMailer['port'] = (int) $smtpPort;
        }
        if (filled($smtpUser)) {
            $smtpMailer['username'] = $smtpUser;
        }
        if (filled($smtpPass)) {
            $smtpMailer['password'] = $smtpPass;
        }
        if ($smtpEnc !== null && $smtpEnc !== '') {
            $smtpMailer['encryption'] = $smtpEnc;
        }
        config(['mail.mailers.smtp' => $smtpMailer]);

        // Use merged config so .env-only secrets still pair with a domain saved in Site settings.
        $mailgunReady = filled((string) config('services.mailgun.domain'))
            && filled((string) config('services.mailgun.secret'));

        $smtpReady = filled((string) (config('mail.mailers.smtp.host') ?? ''));

        $default = match ($transport) {
            'log' => 'log',
            'smtp' => $smtpReady ? 'smtp' : null,
            'mailgun' => $mailgunReady ? 'mailgun' : null,
            default => null,
        };

        if ($default === null) {
            if ($mailgunReady) {
                $default = 'mailgun';
            } elseif ($smtpReady) {
                $default = 'smtp';
            }
        }

        if ($default !== null) {
            config(['mail.default' => $default]);
        }
    }

    protected function applyStorageConfig(): void
    {
        $endpoint = SiteSetting::get('storage.s3.endpoint');
        $region = SiteSetting::get('storage.s3.region');
        $bucket = SiteSetting::get('storage.s3.bucket');
        $accessKey = SiteSetting::get('storage.s3.access_key');
        $secretKey = SiteSetting::get('storage.s3.secret_key');
        $url = SiteSetting::get('storage.s3.url');
        $usePathStyle = SiteSetting::get('storage.s3.use_path_style');

        $disk = config('filesystems.disks.s3', []);

        if (filled($endpoint)) {
            $disk['endpoint'] = $endpoint;
        }
        if (filled($region)) {
            $disk['region'] = $region;
        }
        if (filled($bucket)) {
            $disk['bucket'] = $bucket;
        }
        if (filled($accessKey)) {
            $disk['key'] = $accessKey;
        }
        if (filled($secretKey)) {
            $disk['secret'] = $secretKey;
        }
        if (filled($url)) {
            $disk['url'] = $url;
            // Presigned S3 uploads (e.g. Livewire temp if disk were s3) use the internal
            // endpoint in the signature; swap scheme/host for the browser to this HTTPS URL.
            $disk['temporary_url'] = rtrim($url, '/');
        }
        if ($usePathStyle !== null) {
            $disk['use_path_style_endpoint'] = (bool) $usePathStyle;
        }

        config(['filesystems.disks.s3' => $disk]);
    }

    /**
     * PPRC no longer talks to Paystack directly. Every card payment is started
     * from the Shooting Sports pay page and settled via a signed notification
     * back to /webhooks/shootingsports. These four values identify this club
     * to Shooting Sports (key_id + signing_secret on outbound requests) and
     * verify notifications coming back (webhook_secret). Base URL is where
     * the partner API lives. All four are editable in Site Settings →
     * Payments (Shooting Sports) with `.env` as a fallback.
     */
    protected function applyShootingSportsConfig(): void
    {
        $baseUrl = SiteSetting::get('payments.shootingsports.base_url');
        $keyId = SiteSetting::get('payments.shootingsports.key_id');
        $signingSecret = SiteSetting::get('payments.shootingsports.signing_secret');
        $webhookSecret = SiteSetting::get('payments.shootingsports.webhook_secret');

        $ss = config('services.shootingsports', []);

        if (filled($baseUrl)) {
            $ss['base_url'] = $baseUrl;
        }
        if (filled($keyId)) {
            $ss['key_id'] = $keyId;
        }
        if (filled($signingSecret)) {
            $ss['signing_secret'] = $signingSecret;
        }
        if (filled($webhookSecret)) {
            $ss['webhook_secret'] = $webhookSecret;
        }

        config(['services.shootingsports' => $ss]);
    }

    /**
     * Member-facing EFT / proof-of-payment is controlled by a single boolean
     * stored in site_settings as `payments.eft_enabled`. When unset we fall
     * back to the config() default, which itself defaults to OFF — a
     * freshly-deployed club is card-only until someone opts back in.
     */
    protected function applyEftConfig(): void
    {
        $eftEnabled = SiteSetting::get('payments.eft_enabled');

        if ($eftEnabled !== null) {
            config(['payments.eft_enabled' => (bool) $eftEnabled]);
        }
    }

    protected function applyContactConfig(): void
    {
        $email = SiteSetting::get('contact.email');

        if (filled($email)) {
            config(['club.contact.email' => $email]);
        }
    }

    protected function applyTurnstileConfig(): void
    {
        $siteKey = SiteSetting::get('security.turnstile.site_key');
        $secretKey = SiteSetting::get('security.turnstile.secret_key');

        if (filled($siteKey)) {
            config(['services.turnstile.site_key' => $siteKey]);
        }
        if (filled($secretKey)) {
            config(['services.turnstile.secret_key' => $secretKey]);
        }
    }
}
