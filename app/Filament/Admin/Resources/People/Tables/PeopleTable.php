<?php

namespace App\Filament\Admin\Resources\People\Tables;

use App\Enums\LifecycleStage;
use App\Filament\Admin\Actions\ResendMembershipPaymentRequestAction;
use App\Mail\MemberWelcomeInvite;
use App\Models\EmailLog;
use App\Models\Member;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Size;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

class PeopleTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('expiry_date', 'asc')
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->recordUrl(fn (Member $record) => route('filament.admin.resources.people.view', ['record' => $record]))
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['user', 'linkedAdult', 'memberships'])
                ->withExists('memberships'))
            ->searchable([
                'membership_number',
                'first_name',
                'last_name',
                'known_as',
                'user.email',
            ])
            ->searchPlaceholder('Search people')
            ->emptyStateIcon('heroicon-o-user-group')
            ->emptyStateHeading('No one in this list')
            ->emptyStateDescription('Once someone signs up, they will appear here.')
            ->columns([
                ViewColumn::make('name')
                    ->label('Name')
                    ->sortable(query: fn (Builder $query, string $direction) => $query
                        ->orderBy('last_name', $direction)
                        ->orderBy('first_name', $direction))
                    ->searchable(['first_name', 'last_name', 'known_as'])
                    ->view('filament.admin.resources.members.columns.name'),

                TextColumn::make('lifecycle_stage')
                    ->label('Stage')
                    ->badge()
                    ->state(fn (Member $record) => $record->lifecycleStage())
                    ->formatStateUsing(fn (LifecycleStage $state, Member $record) => $record->isSuspended()
                        ? $state->label().' · suspended'
                        : $state->label())
                    ->color(fn (LifecycleStage $state) => $state->color()),

                TextColumn::make('plan')
                    ->label('Plan')
                    ->state(fn (Member $record) => $record->planLabel())
                    ->placeholder('—')
                    ->color('gray'),

                IconColumn::make('saprf')
                    ->label('SAPRF')
                    ->boolean()
                    ->state(fn (Member $record) => filled($record->saprf_membership_number))
                    ->tooltip(fn (Member $record) => $record->isSaprfVerified()
                        ? 'On the federation list'
                        : (filled($record->saprf_membership_number) ? 'Number on file, not confirmed' : 'No SAPRF number')),

                TextColumn::make('join_date')
                    ->label('Joined')
                    ->date('d M Y')
                    ->sortable()
                    ->placeholder('—')
                    ->color('gray'),

                TextColumn::make('expiry_date')
                    ->label('Expires')
                    ->date('d M Y')
                    ->placeholder('—')
                    ->color(fn (Member $record) => $record->expiry_date && $record->expiry_date->isPast() ? 'danger' : null)
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        $dir = $direction === 'desc' ? 'desc' : 'asc';

                        return $query->orderByRaw("expiry_date {$dir} nulls last");
                    }),
            ])
            ->filters([
                Filter::make('stuck_onboarding')
                    ->label('Stuck in onboarding')
                    ->query(fn (Builder $query) => $query->stuckOnboarding()),
                Filter::make('win_back')
                    ->label('Expired in the last 90 days')
                    ->query(fn (Builder $query) => $query->winBack()),
                Filter::make('pending_endorsement')
                    ->label('Awaiting endorsement approval')
                    ->query(fn (Builder $query) => $query->withPendingEndorsement()),
                Filter::make('saprf_unregistered')
                    ->label('SAPRF number not on the federation list')
                    ->query(fn (Builder $query) => $query->saprfUnregistered()),
                Filter::make('submitted_payment')
                    ->label('Proof of payment awaiting confirmation')
                    ->query(fn (Builder $query) => $query->withSubmittedPayment()),
            ])
            ->recordActions([
                self::primaryAction(),
                ActionGroup::make([
                    ResendMembershipPaymentRequestAction::forMember(),
                    Action::make('send_welcome')
                        ->icon('heroicon-o-envelope')
                        ->requiresConfirmation()
                        ->modalHeading('Send welcome email')
                        ->modalDescription(fn (Member $record) => "Send the account-claim invite to {$record->user?->email}?")
                        ->visible(fn (Member $record) => $record->user !== null && ! $record->hasPlaceholderEmail())
                        ->action(function (Member $record) {
                            self::sendWelcomeTo($record);
                            Notification::make()->success()->title('Welcome email sent')->send();
                        }),
                    EditAction::make(),
                ])
                    ->label('More')
                    ->icon('heroicon-o-ellipsis-horizontal')
                    ->size(Size::Small)
                    ->color('gray'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('send_welcome_bulk')
                        ->label('Send welcome emails')
                        ->icon('heroicon-o-envelope')
                        ->color('info')
                        ->requiresConfirmation()
                        ->modalHeading('Send welcome emails')
                        ->modalDescription('Send the account-claim invite to all selected members who haven\'t received one yet?')
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records) {
                            $sent = 0;
                            $skipped = 0;
                            foreach ($records as $member) {
                                if (! $member->user || $member->hasPlaceholderEmail()) {
                                    $skipped++;

                                    continue;
                                }
                                if (self::hasAlreadyBeenWelcomed($member->user->email)) {
                                    $skipped++;

                                    continue;
                                }
                                self::sendWelcomeTo($member);
                                $sent++;
                            }
                            Notification::make()->success()
                                ->title("Sent {$sent} welcome email(s)".($skipped ? ", skipped {$skipped}" : ''))
                                ->send();
                        }),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    protected static function primaryAction(): Action
    {
        return Action::make('open_person')
            ->label('Open')
            ->icon('heroicon-o-arrow-right')
            ->size(Size::Small)
            ->color('gray')
            ->url(fn (Member $record) => route('filament.admin.resources.people.view', ['record' => $record]));
    }

    private static function sendWelcomeTo(Member $member): void
    {
        $user = $member->user;
        if (! $user) {
            return;
        }

        try {
            $token = Password::broker()->createToken($user);
            $setupUrl = url(route('password.reset', [
                'token' => $token,
                'email' => $user->email,
            ], absolute: false));

            Mail::to($user->email, $user->name)->send(new MemberWelcomeInvite(
                user: $user,
                setupUrl: $setupUrl,
                firstName: $member->first_name ?: null,
            ));
        } catch (\Throwable $e) {
            EmailLog::create([
                'user_id' => $user->id,
                'to_email' => $user->email,
                'to_name' => $user->name,
                'subject' => 'Welcome to Pretoria Precision Rifle Club — claim your account',
                'mailable_class' => MemberWelcomeInvite::class,
                'status' => EmailLog::STATUS_FAILED,
                'error' => $e->getMessage(),
                'context' => ['source' => 'filament-admin'],
            ]);

            Notification::make()->danger()
                ->title("Failed to send to {$user->email}")
                ->body($e->getMessage())
                ->send();
        }
    }

    private static function hasAlreadyBeenWelcomed(string $email): bool
    {
        return EmailLog::query()
            ->where('to_email', $email)
            ->where('mailable_class', MemberWelcomeInvite::class)
            ->where('status', EmailLog::STATUS_SENT)
            ->exists();
    }
}
