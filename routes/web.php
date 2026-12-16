<?php

use App\Http\Controllers\Auth\EmailVerificationPinController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\Payments\CardReturnController;
use App\Http\Controllers\Portal\EndorsementLetterController;
use App\Http\Controllers\Portal\ParticipationLetterController;
use App\Http\Controllers\Portal\PrimaryEmailController;
use App\Http\Controllers\Site\AboutController;
use App\Http\Controllers\Site\AnnouncementController;
use App\Http\Controllers\Site\CertificateController;
use App\Http\Controllers\Site\ContactController;
use App\Http\Controllers\Site\FaqController;
use App\Http\Controllers\Site\GalleryController;
use App\Http\Controllers\Site\HomeController;
use App\Http\Controllers\Site\MatchAttendanceResponseController;
use App\Http\Controllers\Site\MatchController;
use App\Http\Controllers\Site\MembershipCancellationController;
use App\Http\Controllers\Site\MembershipController;
use App\Http\Controllers\Site\ResultController;
use App\Http\Controllers\Site\ShopController;
use App\Http\Controllers\Site\ShopWaitlistController;
use App\Http\Controllers\Webhooks\ShootingSportsWebhookController;
use App\Livewire\Portal\Dashboard;
use App\Livewire\Portal\Documents;
use App\Livewire\Portal\EndorsementApply;
use App\Livewire\Portal\Membership;
use App\Livewire\Portal\MyRegistrations;
use App\Livewire\Portal\MyResults;
use App\Livewire\Portal\ProfileEdit;
use App\Livewire\Portal\ShopCheckout;
use Illuminate\Support\Facades\Route;

// Legacy Filament admin URLs — the money desk was two pages and is now one
// page with two tabs. These redirects keep every bookmark, dashboard link,
// and pasted URL working. Declared before Filament's own routes so they win.
Route::redirect('/admin/find-payment', '/admin/reconciliation?tab=find');
Route::redirect('/admin/reconcile-statement', '/admin/reconciliation?tab=statement');

// The members desk is now People. These keep old bookmarks and mailed links.
Route::redirect('/admin/members', '/admin/people', 301);
Route::redirect('/admin/members/create', '/admin/people/create', 301);
Route::get('/admin/members/{record}/edit', fn (string $record) => redirect("/admin/people/{$record}/edit", 301));
Route::get('/admin/members/{record}', fn (string $record) => redirect("/admin/people/{$record}", 301));
Route::redirect('/admin/onboarding', '/admin/people?tab=onboarding', 301);

Route::get('/', HomeController::class)->name('home');

Route::get('/about', AboutController::class)->name('about');
// Legacy committee URLs — point at the committee section on /about so any
// bookmarks / printed material keep working.
Route::redirect('/exco', '/about#committee')->name('exco');
Route::redirect('/committee', '/about#committee');

Route::get('/membership', MembershipController::class)->name('membership');

Route::get('/news', [AnnouncementController::class, 'index'])->name('announcements.index');
Route::get('/news/{slug}', [AnnouncementController::class, 'show'])->name('announcements.show');

Route::get('/faqs', FaqController::class)->name('faqs');

Route::view('/prs-academy', 'site.prs-academy')->name('prs.academy');

Route::get('/matches', [MatchController::class, 'index'])->name('matches');
Route::get('/matches/{event:slug}', [MatchController::class, 'show'])->name('matches.show');
// Sign-in return route: a member clicks "Sign in" on a match page, we park the
// match URL in the session as the intended destination, then hand off to the
// Fortify login flow. The existing LoginResponse / verified-pin controllers
// already use `redirect()->intended()`, so the member lands back on the
// specific match (with `#enter` scrolling them to the registration component).
Route::get('/matches/{event:slug}/sign-in', [MatchController::class, 'signIn'])
    ->name('matches.sign-in');

// Signed URL target for the "are you still shooting?" email. Needs no login
// because guests without portal accounts also receive the mail; the signature
// in every URL binds the registration id to the chosen response so forwarding
// or tampering can't withdraw someone else or flip the answer.
Route::get('/matches/attendance/{registration}/{response}', [MatchAttendanceResponseController::class, 'record'])
    ->middleware('signed')
    ->whereNumber('registration')
    ->where('response', '[a-z_]+')
    ->name('matches.attendance.record');
Route::get('/membership/certificate/{token}', [CertificateController::class, 'show'])
    ->where('token', '[a-zA-Z0-9]+')
    ->name('membership.certificate.show');
Route::get('/membership/verify/{token}', [CertificateController::class, 'verify'])
    ->where('token', '[a-zA-Z0-9]+')
    ->name('membership.certificate.verify');

// Self-service cancellation reachable via the signed link in renewal reminders.
// No auth so lapsed members who've forgotten their password can still opt out.
Route::get('/membership/cancel/{member}', [MembershipCancellationController::class, 'confirm'])
    ->name('membership.cancel.confirm');
Route::post('/membership/cancel/{member}', [MembershipCancellationController::class, 'apply'])
    ->name('membership.cancel.apply');
Route::redirect('/events', '/matches');
Route::get('/results', [ResultController::class, 'index'])->name('results');
Route::get('/gallery', [GalleryController::class, 'index'])->name('gallery');
Route::get('/gallery/{event:slug}', [GalleryController::class, 'show'])->name('gallery.show');
Route::get('/shop', [ShopController::class, 'index'])->name('shop');
Route::get('/shop/waitlist/confirm/{token}', [ShopWaitlistController::class, 'confirm'])
    ->where('token', '[A-Za-z0-9]+')
    ->name('shop.waitlist.confirm');
Route::get('/shop/waitlist/unsubscribe/{token}', [ShopWaitlistController::class, 'unsubscribe'])
    ->where('token', '[A-Za-z0-9]+')
    ->name('shop.waitlist.unsubscribe');
Route::post('/shop/waitlist', [ShopWaitlistController::class, 'store'])
    ->middleware('throttle:10,10')
    ->name('shop.waitlist.store');
Route::get('/shop/{run}', [ShopController::class, 'show'])->name('shop.run');

// Contact form (GET to render, POST to send). Throttled to blunt spam bots.
Route::get('/contact', [ContactController::class, 'show'])->name('contact');
Route::post('/contact', [ContactController::class, 'submit'])
    ->middleware('throttle:5,10')
    ->name('contact.submit');

// Public QR-based verification of an issued endorsement letter.
Route::get('/endorsement/verify/{token}', [EndorsementLetterController::class, 'verify'])
    ->where('token', '[a-zA-Z0-9]+')
    ->name('portal.documents.endorsement.verify');

Route::get('/invoices/{type}/{id}', [InvoiceController::class, 'signed'])
    ->middleware('signed')
    ->where(['type' => 'membership|match|shop', 'id' => '[0-9]+'])
    ->name('invoices.show');

// Admin endorsement letter preview (committee only)
Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/admin/endorsements/{endorsement}/preview-letter', [EndorsementLetterController::class, 'preview'])
        ->name('admin.endorsements.preview-letter');
});

Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/email/verify', [EmailVerificationPinController::class, 'show'])
        ->name('verification.notice');
    Route::post('/email/verify-pin', [EmailVerificationPinController::class, 'verify'])
        ->middleware('throttle:12,1')
        ->name('verification.pin.verify');
    Route::post('/email/verification-notification', [EmailVerificationPinController::class, 'resend'])
        ->middleware('throttle:6,1')
        ->name('verification.send');
});

Route::middleware(['web', 'auth', 'verified'])->prefix('portal')->name('portal.')->group(function () {
    Route::get('/', Dashboard::class)->name('dashboard');
    Route::get('/membership', Membership::class)->name('membership');
    Route::get('/shop/{run}', ShopCheckout::class)->name('shop.run');
    Route::get('/results', MyResults::class)->name('results');
    Route::get('/registrations', MyRegistrations::class)->name('registrations');
    Route::get('/profile/edit', ProfileEdit::class)->name('profile.edit');
    Route::get('/documents', Documents::class)->name('documents');
    Route::get('/invoices/{type}/{id}', [InvoiceController::class, 'portal'])
        ->where(['type' => 'membership|match|shop', 'id' => '[0-9]+'])
        ->name('invoices.show');
    Route::get('/documents/participation', ParticipationLetterController::class)->name('documents.participation');
    Route::get('/documents/endorsement/apply', EndorsementApply::class)
        ->name('documents.endorsement.apply');
    Route::get('/documents/endorsement/{token}', EndorsementLetterController::class)
        ->where('token', '[a-zA-Z0-9]+')
        ->name('documents.endorsement');
    Route::view('/account/profile', 'portal.account.profile')->name('account.profile');
    Route::view('/account/password', 'portal.account.password')->name('account.password');
    Route::get('/account/primary-email', [PrimaryEmailController::class, 'show'])
        ->name('account.primary-email');
    Route::put('/account/primary-email', [PrimaryEmailController::class, 'update'])
        ->name('account.primary-email.update');
});

// Signed notifications from the Shooting Sports partner-checkout gateway.
// HMAC check happens in the controller; CSRF is excluded in bootstrap/app.php.
Route::post('/webhooks/shootingsports', ShootingSportsWebhookController::class)
    ->name('webhooks.shootingsports');

// Browser bounce-back from the Shooting Sports pay page. Auth-only; owner
// check in the controller — don't leak checkout existence to strangers.
Route::get('/payments/card/return', CardReturnController::class)
    ->middleware(['web', 'auth', 'verified'])
    ->name('payments.card.return');
