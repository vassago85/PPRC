<?php

namespace App\Filament\Admin\Pages;

use App\Enums\CardCheckoutStatus;
use App\Mail\SiteConfigTestMail;
use App\Models\CardCheckout;
use App\Models\SiteSetting;
use App\Providers\RuntimeConfigServiceProvider;
use App\Services\Payments\ShootingSports\CardCheckoutRequest;
use App\Services\Payments\ShootingSports\CardPaymentsUnavailable;
use App\Services\Payments\ShootingSports\ShootingSportsGateway;
use App\Support\MediaDisk;
use App\Support\Payments\CardPayments;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/**
 * Single consolidated settings page for runtime-configurable values:
 *  - Contact & social links (public site)
 *  - Bank details (manual EFT)
 *  - Mailgun credentials
 *  - S3 / MinIO storage credentials
 *  - Shooting Sports partner credentials
 *
 * All values are stored via SiteSetting::put(), which automatically
 * encrypts anything flagged `is_secret`. RuntimeConfigServiceProvider
 * reads these back on boot and overrides config() so the DB values
 * actually take effect at runtime (no .env changes required after deploy).
 *
 * Form fields are intentionally optional so you can save one area at a time
 * (e.g. mail only while testing). Empty values persist; features that need
 * a setting should fail gracefully or show in-app guidance until configured.
 */
class SiteSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Club';

    protected static ?int $navigationSort = 99;

    protected static ?string $title = 'Site settings';

    protected static ?string $slug = 'settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('settings.site.manage')
            || auth()->user()?->can('settings.integrations.manage')
            || auth()->user()?->hasRole('developer');
    }

    public function mount(): void
    {
        // Only users who can manage integrations may see/edit the secret-bearing
        // tabs (mail, storage, Shooting Sports, Turnstile). Never decrypt those secrets
        // into this Livewire component's state for site-only editors, otherwise
        // the plaintext values leak into the Livewire snapshot even though the
        // tabs are hidden. See save() for the matching write-side guard.
        $canManageIntegrations = $this->canManageIntegrations();

        $state = [
            // Contact & social
            'contact' => [
                'email' => (string) SiteSetting::get('contact.email', ''),
                'physical_address' => (string) SiteSetting::get('contact.physical_address', ''),
                'social' => [
                    'facebook' => (string) SiteSetting::get('contact.social.facebook', ''),
                    'instagram' => (string) SiteSetting::get('contact.social.instagram', ''),
                    'whatsapp' => (string) SiteSetting::get('contact.social.whatsapp', ''),
                ],
            ],

            // Bank / EFT (payment settings — not an integration secret)
            'bank' => [
                'account_name' => (string) SiteSetting::get('payments.bank.account_name', ''),
                'bank' => (string) SiteSetting::get('payments.bank.bank', ''),
                'account_number' => (string) SiteSetting::get('payments.bank.account_number', ''),
                'branch_code' => (string) SiteSetting::get('payments.bank.branch_code', ''),
                'account_type' => (string) SiteSetting::get('payments.bank.account_type', 'cheque'),
                'reference_prefix' => (string) SiteSetting::get('payments.bank.reference_prefix', 'PPRC'),
                'reference_format' => (string) SiteSetting::get('payments.bank.reference_format', 'PPRC-MEM-{id}'),
                'notes' => (string) SiteSetting::get('payments.bank.notes', ''),
            ],

            'invoice' => [
                'legal_name' => (string) SiteSetting::get('invoice.legal_name', ''),
                'vat_number' => (string) SiteSetting::get('invoice.vat_number', ''),
                'company_reg' => (string) SiteSetting::get('invoice.company_reg', ''),
            ],

            // Member-facing EFT toggle. Defaults to the config value, which
            // itself defaults to OFF — a fresh deploy is card-only until
            // someone actively opts into reviewing EFT proofs.
            'payment_methods' => [
                'eft_enabled' => (bool) SiteSetting::get('payments.eft_enabled', config('payments.eft_enabled', false)),
            ],
        ];

        if ($canManageIntegrations) {
            // Email delivery (runtime overrides — see RuntimeConfigServiceProvider)
            $state['mail'] = [
                'transport' => (string) SiteSetting::get('mail.transport', ''),
                'from_address' => (string) SiteSetting::get('mail.from.address', ''),
                'from_name' => (string) SiteSetting::get('mail.from.name', 'PPRC'),
                'mailgun_domain' => (string) SiteSetting::get('mail.mailgun.domain', ''),
                'mailgun_secret' => (string) SiteSetting::get('mail.mailgun.secret', ''),
                'mailgun_endpoint' => (string) SiteSetting::get('mail.mailgun.endpoint', 'api.mailgun.net'),
                'smtp_host' => (string) SiteSetting::get('mail.smtp.host', ''),
                'smtp_port' => (string) SiteSetting::get('mail.smtp.port', '587'),
                'smtp_username' => (string) SiteSetting::get('mail.smtp.username', ''),
                'smtp_password' => (string) SiteSetting::get('mail.smtp.password', ''),
                'smtp_encryption' => (string) SiteSetting::get('mail.smtp.encryption', 'tls'),
            ];

            // S3 / MinIO
            $state['storage'] = [
                'endpoint' => (string) SiteSetting::get('storage.s3.endpoint', ''),
                'region' => (string) SiteSetting::get('storage.s3.region', 'us-east-1'),
                'bucket' => (string) SiteSetting::get('storage.s3.bucket', ''),
                'access_key' => (string) SiteSetting::get('storage.s3.access_key', ''),
                'secret_key' => (string) SiteSetting::get('storage.s3.secret_key', ''),
                'url' => (string) SiteSetting::get('storage.s3.url', ''),
                'use_path_style' => (bool) SiteSetting::get('storage.s3.use_path_style', true),
            ];

            // Shooting Sports partner payments. Replaces the old Paystack
            // direct-integration tab — PPRC no longer holds Paystack keys;
            // these four values identify the club to the partner site and
            // verify notifications coming back.
            $state['shootingsports'] = [
                'base_url' => (string) SiteSetting::get('payments.shootingsports.base_url', 'https://shootingsports.co.za'),
                'key_id' => (string) SiteSetting::get('payments.shootingsports.key_id', ''),
                'signing_secret' => (string) SiteSetting::get('payments.shootingsports.signing_secret', ''),
                'webhook_secret' => (string) SiteSetting::get('payments.shootingsports.webhook_secret', ''),
            ];

            // Turnstile (anti-bot)
            $state['turnstile'] = [
                'site_key' => (string) SiteSetting::get('security.turnstile.site_key', ''),
                'secret_key' => (string) SiteSetting::get('security.turnstile.secret_key', ''),
            ];
        }

        $this->form->fill($state);
    }

    /**
     * Whether the current user may view/edit the integration tabs and their
     * secrets. Kept as a single method so mount(), form() and save() agree.
     */
    protected function canManageIntegrations(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->can('settings.integrations.manage')
            || $user?->hasRole('developer'));
    }

    /**
     * Setting keys that belong to the integration tabs. Writing any of these
     * requires `settings.integrations.manage`.
     */
    protected function isIntegrationSettingKey(string $key): bool
    {
        return str_starts_with($key, 'mail.')
            || str_starts_with($key, 'storage.')
            || str_starts_with($key, 'payments.shootingsports.')
            || str_starts_with($key, 'security.turnstile.');
    }

    public function form(Schema $schema): Schema
    {
        $canManageIntegrations = $this->canManageIntegrations();

        return $schema
            ->components([
                Tabs::make('settings')
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('Contact & social')
                            ->icon(Heroicon::OutlinedEnvelope)
                            ->schema([
                                Section::make('Public contact details')
                                    ->description('Shown on the website footer, contact page and in email signatures. The public contact form on /contact delivers to this email address.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('contact.email')
                                            ->label('Contact email')
                                            ->email()
                                            ->nullable()
                                            ->helperText('Where public contact-form submissions are delivered. Optional until you enable the contact page.')
                                            ->maxLength(255),
                                        TextInput::make('contact.physical_address')
                                            ->label('Physical address')
                                            ->columnSpanFull()
                                            ->maxLength(255),
                                    ]),

                                Section::make('Invoice letterhead')
                                    ->description('Optional details printed on invoices a shooter generates. Leave blank if the club is not VAT-registered — the invoice will still print club name and address.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('invoice.legal_name')
                                            ->label('Legal name')
                                            ->placeholder('Pretoria Precision Rifle Club')
                                            ->maxLength(255),
                                        TextInput::make('invoice.vat_number')
                                            ->label('VAT number')
                                            ->maxLength(64),
                                        TextInput::make('invoice.company_reg')
                                            ->label('Company / NPC registration')
                                            ->maxLength(64),
                                    ]),

                                Section::make('Social links')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('contact.social.facebook')
                                            ->label('Facebook URL')
                                            ->url()
                                            ->nullable()
                                            ->prefix('https://')
                                            ->maxLength(255),
                                        TextInput::make('contact.social.instagram')
                                            ->label('Instagram URL')
                                            ->url()
                                            ->nullable()
                                            ->prefix('https://')
                                            ->maxLength(255),
                                        TextInput::make('contact.social.whatsapp')
                                            ->label('WhatsApp link (optional)')
                                            ->url()
                                            ->nullable()
                                            ->prefix('https://')
                                            ->maxLength(255),
                                    ]),
                            ]),

                        Tab::make('Bank (EFT)')
                            ->icon(Heroicon::OutlinedBanknotes)
                            ->schema([
                                Section::make('Accept EFT from members')
                                    ->description('Turn this OFF to hide EFT instructions, bank details and the proof-of-payment upload from every member-facing payment screen (dashboard, membership, match registrations, shop checkout). Members see only the Pay-by-card button. Admin paths in Filament are unaffected — you can still record a one-off EFT for a cheque or cash walk-in.')
                                    ->schema([
                                        Toggle::make('payment_methods.eft_enabled')
                                            ->label('Accept EFT (proof-of-payment uploads) from members')
                                            ->helperText('Recommended OFF unless someone is actively watching the inbox for POPs. If card is also disabled, members see a "contact the club" fallback.')
                                            ->default(false)
                                            ->onIcon(Heroicon::OutlinedCheck)
                                            ->offIcon(Heroicon::OutlinedXMark),
                                    ]),

                                Section::make('Club bank account')
                                    ->description('Shown to members on the EFT payment screen (only while EFT is accepted above). Also printed on invoices and used by the treasurer tools regardless of the toggle above.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('bank.account_name')
                                            ->label('Account name')
                                            ->maxLength(120),
                                        TextInput::make('bank.bank')
                                            ->label('Bank')
                                            ->maxLength(80),
                                        TextInput::make('bank.account_number')
                                            ->label('Account number')
                                            ->maxLength(40),
                                        TextInput::make('bank.branch_code')
                                            ->label('Branch code')
                                            ->maxLength(20),
                                        Select::make('bank.account_type')
                                            ->label('Account type')
                                            ->options([
                                                'cheque' => 'Cheque',
                                                'savings' => 'Savings',
                                                'current' => 'Current',
                                                'business' => 'Business',
                                            ])
                                            ->default('cheque'),
                                        TextInput::make('bank.reference_prefix')
                                            ->label('Payment reference prefix')
                                            ->helperText('Used as the leading part of every auto-generated EFT reference, e.g. "PPRC" → PPRC-20260501-0001. Letters/numbers/dashes only.')
                                            ->default('PPRC')
                                            ->maxLength(12),
                                        TextInput::make('bank.reference_format')
                                            ->label('Legacy reference format (display only)')
                                            ->helperText('Kept for backwards compatibility. The actual generator uses the prefix above.')
                                            ->default('PPRC-MEM-{id}')
                                            ->maxLength(80),
                                        Textarea::make('bank.notes')
                                            ->label('Extra notes (optional)')
                                            ->helperText('Shown under the bank details, e.g. SWIFT code or international payment instructions.')
                                            ->columnSpanFull()
                                            ->rows(3),
                                    ]),
                            ]),

                        Tab::make('Email delivery')
                            ->icon(Heroicon::OutlinedPaperAirplane)
                            ->visible($canManageIntegrations)
                            ->schema([
                                Section::make('Transport')
                                    ->description('Automatic prefers Mailgun when domain + secret are set; otherwise SMTP when a host is configured; otherwise your .env default mailer.')
                                    ->schema([
                                        Select::make('mail.transport')
                                            ->label('Mailer preference')
                                            ->options([
                                                '' => 'Automatic',
                                                'mailgun' => 'Mailgun',
                                                'smtp' => 'SMTP',
                                                'log' => 'Log only (local testing)',
                                            ])
                                            ->native(false),
                                    ]),

                                Section::make('From address')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('mail.from_address')
                                            ->label('From email')
                                            ->email()
                                            ->nullable()
                                            ->placeholder('no-reply@pretoriaprc.co.za')
                                            ->maxLength(255),
                                        TextInput::make('mail.from_name')
                                            ->label('From name')
                                            ->default('PPRC')
                                            ->maxLength(80),
                                    ]),

                                Section::make('Mailgun credentials')
                                    ->description('Obtained from Mailgun → Sending → Domain settings → API security.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('mail.mailgun_domain')
                                            ->label('Domain')
                                            ->placeholder('mg.pretoriaprc.co.za')
                                            ->maxLength(120),
                                        Select::make('mail.mailgun_endpoint')
                                            ->label('Endpoint')
                                            ->options([
                                                'api.mailgun.net' => 'US (api.mailgun.net)',
                                                'api.eu.mailgun.net' => 'EU (api.eu.mailgun.net)',
                                            ])
                                            ->default('api.mailgun.net'),
                                        TextInput::make('mail.mailgun_secret')
                                            ->label('API key / secret')
                                            ->password()
                                            ->revealable()
                                            ->dehydrated(fn ($state) => filled($state))
                                            ->helperText('Leave blank to keep the current value.')
                                            ->columnSpanFull(),
                                    ]),

                                Section::make('SMTP relay')
                                    ->description('Used when SMTP is chosen, or automatic mode with no Mailgun credentials.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('mail.smtp_host')
                                            ->label('Host')
                                            ->maxLength(120),
                                        TextInput::make('mail.smtp_port')
                                            ->label('Port')
                                            ->numeric()
                                            ->nullable()
                                            ->default(587),
                                        TextInput::make('mail.smtp_username')
                                            ->label('Username')
                                            ->maxLength(120),
                                        TextInput::make('mail.smtp_password')
                                            ->label('Password')
                                            ->password()
                                            ->revealable()
                                            ->dehydrated(fn ($state) => filled($state))
                                            ->helperText('Leave blank to keep the current value.'),
                                        Select::make('mail.smtp_encryption')
                                            ->label('Encryption')
                                            ->options([
                                                'tls' => 'TLS',
                                                'ssl' => 'SSL',
                                                '' => 'None',
                                            ])
                                            ->default('tls'),
                                    ]),
                            ]),

                        Tab::make('Storage (S3 / R2 / MinIO)')
                            ->icon(Heroicon::OutlinedCloud)
                            ->visible($canManageIntegrations)
                            ->schema([
                                Section::make('Cloudflare R2 quick reference')
                                    ->description('R2 dashboard → "API Tokens" → Create token (Object Read & Write, scoped to your bucket). Then bucket → Settings → Public access → enable "Public R2.dev Bucket URL" (or connect a custom domain) and paste it into Public URL below.')
                                    ->collapsible()
                                    ->collapsed()
                                    ->schema([])
                                    ->columnSpanFull(),

                                Section::make('S3-compatible storage')
                                    ->description('Works with any S3 API — Cloudflare R2, AWS S3, MinIO, Wasabi, DigitalOcean Spaces. After saving, hit "Test storage" below to verify uploads + public reads work.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('storage.endpoint')
                                            ->label('S3 API endpoint (server-to-server)')
                                            ->placeholder('https://<account_id>.r2.cloudflarestorage.com')
                                            ->helperText('R2: paste the "S3 API" line from the R2 dashboard sidebar. AWS: leave blank to use the regional default. MinIO: your internal MinIO URL.')
                                            ->maxLength(255),
                                        TextInput::make('storage.region')
                                            ->label('Region')
                                            ->default('auto')
                                            ->helperText('R2 ignores region but the SDK requires a value — use "auto". AWS: e.g. eu-west-1.')
                                            ->maxLength(80),
                                        TextInput::make('storage.bucket')
                                            ->label('Bucket name')
                                            ->placeholder('pprc')
                                            ->maxLength(120)
                                            ->helperText('The exact bucket name shown in the R2 / S3 console.'),
                                        TextInput::make('storage.url')
                                            ->label('Public URL (browser-facing)')
                                            ->placeholder('https://pub-<hash>.r2.dev or https://media.pretoriaprc.co.za')
                                            ->helperText('Where uploaded files are read by the public. R2: "Public R2.dev" URL or your custom domain. Without this, image tags will hit the private S3 endpoint and 401.')
                                            ->maxLength(255),
                                        TextInput::make('storage.access_key')
                                            ->label('Access key ID')
                                            ->password()
                                            ->revealable()
                                            ->dehydrated(fn ($state) => filled($state))
                                            ->helperText('R2: from your API token. Leave blank to keep the current value.'),
                                        TextInput::make('storage.secret_key')
                                            ->label('Secret access key')
                                            ->password()
                                            ->revealable()
                                            ->dehydrated(fn ($state) => filled($state))
                                            ->helperText('R2: shown ONCE when the token is created. Leave blank to keep the current value.'),
                                        Toggle::make('storage.use_path_style')
                                            ->label('Use path-style URLs')
                                            ->helperText('Required for R2 and MinIO. Off for AWS S3.')
                                            ->default(true),
                                    ]),
                            ]),

                        Tab::make('Payments (Shooting Sports)')
                            ->icon(Heroicon::OutlinedCreditCard)
                            ->visible($canManageIntegrations)
                            ->schema([
                                Section::make('Partner credentials')
                                    ->description('Card payments route through the Shooting Sports pay page. Register PPRC as a partner site in the Shooting Sports admin and paste the three issued values here. Until all four fields are set, card buttons stay hidden and only EFT is offered.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('shootingsports.base_url')
                                            ->label('Base URL')
                                            ->url()
                                            ->default('https://shootingsports.co.za')
                                            ->placeholder('https://shootingsports.co.za')
                                            ->helperText('Where PPRC sends partner-API requests and where members are redirected to pay.')
                                            ->columnSpanFull()
                                            ->maxLength(255),
                                        TextInput::make('shootingsports.key_id')
                                            ->label('Partner key ID')
                                            ->placeholder('ssp_key_...')
                                            ->helperText('Public identifier for this club on Shooting Sports.')
                                            ->columnSpanFull()
                                            ->maxLength(120),
                                        TextInput::make('shootingsports.signing_secret')
                                            ->label('Signing secret')
                                            ->password()
                                            ->revealable()
                                            ->dehydrated(fn ($state) => filled($state))
                                            ->helperText('Used to sign outbound requests to Shooting Sports. Shown once when the partner site is created — paste it here. Leave blank to keep the current value.')
                                            ->columnSpanFull(),
                                        TextInput::make('shootingsports.webhook_secret')
                                            ->label('Webhook secret')
                                            ->password()
                                            ->revealable()
                                            ->dehydrated(fn ($state) => filled($state))
                                            ->helperText('Used to verify signed notifications coming back from Shooting Sports to /webhooks/shootingsports. Leave blank to keep the current value.')
                                            ->columnSpanFull(),
                                    ]),
                            ]),

                        Tab::make('Security')
                            ->icon(Heroicon::OutlinedShieldCheck)
                            ->visible($canManageIntegrations)
                            ->schema([
                                Section::make('Cloudflare Turnstile')
                                    ->description('Anti-bot protection on the registration form. Get keys from Cloudflare dashboard → Turnstile → Add Widget. Choose "Managed" mode for invisible captcha.')
                                    ->columns(1)
                                    ->schema([
                                        TextInput::make('turnstile.site_key')
                                            ->label('Site key')
                                            ->placeholder('0x4AAAAAAA...')
                                            ->maxLength(120)
                                            ->helperText('The public site key shown in the Cloudflare Turnstile widget config.'),
                                        TextInput::make('turnstile.secret_key')
                                            ->label('Secret key')
                                            ->password()
                                            ->revealable()
                                            ->dehydrated(fn ($state) => filled($state))
                                            ->helperText('Server-side secret for verifying responses. Leave blank to keep the current value.'),
                                    ]),
                            ]),
                    ])
                    ->columnSpanFull(),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make($this->getFormActions())
                        ->alignment(Alignment::End)
                        ->key('form-actions'),
                ]),
        ]);
    }

    /** @return array<Action> */
    protected function getFormActions(): array
    {
        return [
            Action::make('sendTestEmail')
                ->label('Send test email')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('gray')
                ->modalHeading('Send a test email')
                ->modalDescription('Uses the mail configuration already saved to the database (plus .env where keys are empty). Save changes first if you just edited Mailgun or SMTP.')
                ->modalSubmitActionLabel('Send')
                ->fillForm(fn (): array => [
                    'to' => (string) (auth()->user()?->email ?? ''),
                ])
                ->schema([
                    TextInput::make('to')
                        ->label('Recipient')
                        ->email()
                        ->required()
                        ->maxLength(255),
                ])
                ->action(function (array $data): void {
                    try {
                        Mail::to($data['to'])->send(new SiteConfigTestMail(auth()->user()));

                        Notification::make()
                            ->success()
                            ->title('Test email sent')
                            ->body('Check the inbox (and spam) for the recipient you entered.')
                            ->send();
                    } catch (\Throwable $e) {
                        report($e);

                        Notification::make()
                            ->danger()
                            ->title('Could not send test email')
                            ->body($e->getMessage())
                            ->persistent()
                            ->send();
                    }
                }),
            Action::make('testStorage')
                ->label('Test storage')
                ->icon(Heroicon::OutlinedCloudArrowUp)
                ->color('gray')
                ->modalHeading('Test S3 / R2 storage')
                ->modalDescription('Uploads a tiny text probe to the configured bucket and tries to fetch it back via the Public URL. Save changes first if you just edited storage credentials.')
                ->modalSubmitActionLabel('Run test')
                ->action(function (): void {
                    MediaDisk::flush();

                    if (! MediaDisk::s3Available()) {
                        Notification::make()
                            ->danger()
                            ->title('S3 / R2 not configured')
                            ->body('Endpoint, bucket, access key and secret are all required. Save the Storage tab and try again.')
                            ->persistent()
                            ->send();

                        return;
                    }

                    $path = 'health/probe-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.txt';
                    $body = 'pprc storage probe written at '.now()->toIso8601String();

                    try {
                        Storage::disk('s3')->put($path, $body);
                    } catch (\Throwable $e) {
                        report($e);

                        Notification::make()
                            ->danger()
                            ->title('Upload failed')
                            ->body('Could not write to the bucket: '.$e->getMessage().'. Check endpoint, bucket name, and access key/secret.')
                            ->persistent()
                            ->send();

                        return;
                    }

                    $publicUrl = Storage::disk('s3')->url($path);

                    $reachable = false;
                    $reachStatus = null;
                    try {
                        $ch = curl_init($publicUrl);
                        curl_setopt_array($ch, [
                            CURLOPT_NOBODY => true,
                            CURLOPT_FOLLOWLOCATION => true,
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT => 5,
                        ]);
                        curl_exec($ch);
                        $reachStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        curl_close($ch);
                        $reachable = $reachStatus >= 200 && $reachStatus < 400;
                    } catch (\Throwable) {
                        // Curl issues fall through as "not reachable"; the upload still succeeded.
                    }

                    if ($reachable) {
                        Notification::make()
                            ->success()
                            ->title('Storage is wired up correctly')
                            ->body('Uploaded and fetched back via the public URL (HTTP '.$reachStatus.'). New media uploads will work. Probe file: '.$publicUrl)
                            ->persistent()
                            ->send();
                    } else {
                        Notification::make()
                            ->warning()
                            ->title('Uploaded — but the public URL is not reachable')
                            ->body('Wrote '.$path.' to the bucket OK. The public URL returned '.($reachStatus ?? 'no response').'. Check that the bucket has public access enabled (R2 → bucket → Settings → Public R2.dev Bucket URL) and that the Public URL field above matches the host R2 shows. Probe file: '.$publicUrl)
                            ->persistent()
                            ->send();
                    }
                }),
            Action::make('testCardPayment')
                ->label('Test card payment (R10)')
                ->icon(Heroicon::OutlinedCreditCard)
                ->color('gray')
                ->visible(fn (): bool => $this->canManageIntegrations())
                ->requiresConfirmation()
                ->modalHeading('Create a live R10 Shooting Sports checkout')
                ->modalDescription('This creates a REAL R10 card payment on Shooting Sports. After pressing "Create pay link" you\'ll get a URL — open it, pay with a real card, and the webhook + return page round-trip will be exercised against production. The R10 settles into the PPRC Paystack subaccount like any other payment; there\'s no refund flow.')
                ->modalSubmitActionLabel('Create pay link')
                ->action(function (ShootingSportsGateway $gateway): void {
                    if (! CardPayments::enabled()) {
                        Notification::make()
                            ->danger()
                            ->title('Shooting Sports is not configured')
                            ->body('Fill in all four fields on the Payments (Shooting Sports) tab, press Save, and try again.')
                            ->persistent()
                            ->send();

                        return;
                    }

                    $user = auth()->user();
                    $reference = 'PPRC-TEST-'.now()->format('Ymd-His').'-'.strtoupper(bin2hex(random_bytes(2)));

                    try {
                        // SS has no `test` purpose; the local row below keeps
                        // PURPOSE_TEST so the settler still no-ops.
                        $response = $gateway->createCheckout(new CardCheckoutRequest(
                            reference: $reference,
                            purpose: CardCheckout::PURPOSE_MEMBERSHIP,
                            amountCents: 1000,
                            email: (string) ($user?->email ?? 'admin@pretoriaprc.co.za'),
                            customerName: (string) ($user?->name ?? 'PPRC admin'),
                            description: 'PPRC admin smoke test · R10',
                            returnUrl: route('payments.card.return', ['reference' => $reference]),
                        ));
                    } catch (CardPaymentsUnavailable $e) {
                        Notification::make()
                            ->danger()
                            ->title('Shooting Sports refused the checkout')
                            ->body($e->getMessage().' — a 401 means the partner credentials or signature are wrong; a 422 means a request field was rejected (details in laravel.log under "ShootingSports createCheckout failed").')
                            ->persistent()
                            ->send();

                        return;
                    } catch (\Throwable $e) {
                        report($e);

                        Notification::make()
                            ->danger()
                            ->title('Could not start the test checkout')
                            ->body($e->getMessage())
                            ->persistent()
                            ->send();

                        return;
                    }

                    CardCheckout::query()->create([
                        'payable_type' => null,
                        'payable_id' => null,
                        'purpose' => CardCheckout::PURPOSE_TEST,
                        'reference' => $reference,
                        'amount_cents' => 1000,
                        'public_token' => $response->publicToken,
                        'pay_url' => $response->payUrl,
                        'expires_at' => $response->expiresAt,
                        'status' => CardCheckoutStatus::Pending->value,
                        'created_by_user_id' => $user?->id,
                    ]);

                    Notification::make()
                        ->success()
                        ->title('Pay link ready — open it in a new tab')
                        ->body('Reference: '.$reference.'. Pay URL: '.$response->payUrl.' — complete the R10 charge, then come back and refresh this page. The row in card_checkouts should flip to "paid" once the webhook arrives.')
                        ->persistent()
                        ->actions([
                            Action::make('open')
                                ->label('Open pay page')
                                ->url($response->payUrl, shouldOpenInNewTab: true)
                                ->button(),
                        ])
                        ->send();
                }),
            Action::make('save')
                ->label('Save changes')
                ->submit('save')
                ->keyBindings(['mod+s']),
        ];
    }

    public function save(): void
    {
        $data = $this->form->getState();

        /**
         * Each row is:
         *   [state path in form, setting key, group, label, is_secret, optional: keep-empty-means-unchanged]
         *
         * keep-empty-means-unchanged → true skips writing the key when the form
         * value is empty, so secret rotation works without wiping the stored secret.
         */
        $map = [
            // --- Contact -----------------------------------------------------
            ['contact.email',             'contact.email',             'contact', 'Contact email',    false, false],
            ['contact.physical_address',  'contact.physical_address',  'contact', 'Physical address', false, false],
            ['contact.social.facebook',   'contact.social.facebook',   'contact', 'Facebook URL',     false, false],
            ['contact.social.instagram',  'contact.social.instagram',  'contact', 'Instagram URL',    false, false],
            ['contact.social.whatsapp',   'contact.social.whatsapp',   'contact', 'WhatsApp link',    false, false],
            ['invoice.legal_name',        'invoice.legal_name',        'invoice', 'Invoice legal name', false, false],
            ['invoice.vat_number',        'invoice.vat_number',        'invoice', 'Invoice VAT number', false, false],
            ['invoice.company_reg',       'invoice.company_reg',       'invoice', 'Invoice company registration', false, false],

            // --- Bank --------------------------------------------------------
            ['bank.account_name',     'payments.bank.account_name',     'payments', 'Bank account name', false, false],
            ['bank.bank',             'payments.bank.bank',             'payments', 'Bank',              false, false],
            ['bank.account_number',   'payments.bank.account_number',   'payments', 'Account number',    false, false],
            ['bank.branch_code',      'payments.bank.branch_code',      'payments', 'Branch code',       false, false],
            ['bank.account_type',     'payments.bank.account_type',     'payments', 'Account type',      false, false],
            ['bank.reference_prefix', 'payments.bank.reference_prefix', 'payments', 'Reference prefix',  false, false],
            ['bank.reference_format', 'payments.bank.reference_format', 'payments', 'Reference format',  false, false],
            ['bank.notes',            'payments.bank.notes',            'payments', 'Bank notes',        false, false],

            // --- Member-facing EFT toggle ------------------------------------
            ['payment_methods.eft_enabled', 'payments.eft_enabled', 'payments', 'Accept EFT from members', false, false],

            // --- Email delivery ---------------------------------------------
            ['mail.transport',        'mail.transport',          'mail', 'Mail transport',   false, false],
            ['mail.from_address',     'mail.from.address',       'mail', 'From address',     false, false],
            ['mail.from_name',        'mail.from.name',          'mail', 'From name',        false, false],
            ['mail.mailgun_domain',   'mail.mailgun.domain',     'mail', 'Mailgun domain',   false, false],
            ['mail.mailgun_endpoint', 'mail.mailgun.endpoint',   'mail', 'Mailgun endpoint', false, false],
            ['mail.mailgun_secret',   'mail.mailgun.secret',     'mail', 'Mailgun secret',   true,  true],
            ['mail.smtp_host',        'mail.smtp.host',          'mail', 'SMTP host',        false, false],
            ['mail.smtp_port',        'mail.smtp.port',          'mail', 'SMTP port',        false, false],
            ['mail.smtp_username',    'mail.smtp.username',      'mail', 'SMTP username',    false, false],
            ['mail.smtp_password',    'mail.smtp.password',      'mail', 'SMTP password',    true,  true],
            ['mail.smtp_encryption',  'mail.smtp.encryption',    'mail', 'SMTP encryption',  false, false],

            // --- Storage -----------------------------------------------------
            ['storage.endpoint',       'storage.s3.endpoint',        'storage', 'S3 endpoint',       false, false],
            ['storage.region',         'storage.s3.region',          'storage', 'S3 region',         false, false],
            ['storage.bucket',         'storage.s3.bucket',          'storage', 'S3 bucket',         false, false],
            ['storage.url',            'storage.s3.url',             'storage', 'S3 public URL',     false, false],
            ['storage.use_path_style', 'storage.s3.use_path_style',  'storage', 'Use path style',    false, false],
            ['storage.access_key',     'storage.s3.access_key',      'storage', 'S3 access key',     true,  true],
            ['storage.secret_key',     'storage.s3.secret_key',      'storage', 'S3 secret key',     true,  true],

            // --- Shooting Sports (partner card payments) ---------------------
            ['shootingsports.base_url',        'payments.shootingsports.base_url',        'payments', 'Shooting Sports base URL',        false, false],
            ['shootingsports.key_id',          'payments.shootingsports.key_id',          'payments', 'Shooting Sports partner key ID',  false, false],
            ['shootingsports.signing_secret',  'payments.shootingsports.signing_secret',  'payments', 'Shooting Sports signing secret',  true,  true],
            ['shootingsports.webhook_secret',  'payments.shootingsports.webhook_secret',  'payments', 'Shooting Sports webhook secret',  true,  true],

            // --- Security (Turnstile) ----------------------------------------
            ['turnstile.site_key',   'security.turnstile.site_key',   'security', 'Turnstile site key',   false, false],
            ['turnstile.secret_key', 'security.turnstile.secret_key', 'security', 'Turnstile secret key', true,  true],
        ];

        $canManageIntegrations = $this->canManageIntegrations();

        foreach ($map as [$path, $key, $group, $label, $isSecret, $skipWhenEmpty]) {
            // Write-side guard: never let a site-only editor persist (or blank)
            // integration secrets/config, even if crafted form state arrives.
            if (! $canManageIntegrations && $this->isIntegrationSettingKey($key)) {
                continue;
            }

            $value = data_get($data, $path);

            if ($skipWhenEmpty && (is_string($value) && $value === '')) {
                continue;
            }

            SiteSetting::put($key, $value, [
                'group' => $group,
                'label' => $label,
                'is_secret' => $isSecret,
            ]);
        }

        // Re-run the runtime overrides immediately so the next click in the
        // admin (e.g. "Test storage") uses the values we just saved instead of
        // whatever was cached at boot.
        try {
            (new RuntimeConfigServiceProvider($this->app ?? app()))->boot();
        } catch (\Throwable) {
            // Boot failures here are non-fatal — the next request will pick up the new settings.
        }
        MediaDisk::flush();

        Notification::make()
            ->success()
            ->title('Settings saved')
            ->body('Integration changes are live now. If web workers cached old credentials, they will refresh on the next request.')
            ->send();
    }
}
