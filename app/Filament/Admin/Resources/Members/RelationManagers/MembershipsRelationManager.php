<?php

namespace App\Filament\Admin\Resources\Members\RelationManagers;

use App\Enums\MembershipStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\RenewalSource;
use App\Filament\Admin\Actions\QuickEditMembershipAction;
use App\Filament\Admin\Actions\RenewMembershipAction;
use App\Filament\Admin\Actions\ResendMembershipPaymentRequestAction;
use App\Filament\Admin\Support\LapsedActivationWarning;
use App\Models\Membership;
use App\Models\MembershipPayment;
use App\Models\MembershipType;
use App\Services\Membership\MemberService;
use App\Services\Membership\MembershipTypeService;
use App\Services\Membership\PaymentReferenceGenerator;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

class MembershipsRelationManager extends RelationManager
{
    protected static string $relationship = 'memberships';

    protected static ?string $title = 'Membership history';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('membership_type_id')
                    ->label('Type')
                    ->options(fn () => MembershipType::query()->where('is_active', true)
                        ->orderBy('sort_order')->pluck('name', 'id')->all())
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state, callable $set) {
                        if (! $state) {
                            return;
                        }
                        $type = MembershipType::find($state);
                        if (! $type) {
                            return;
                        }
                        $start = Carbon::now();
                        $end = app(MembershipTypeService::class)->calculateExpiryDate($type, $start);
                        $set('period_start', $start->toDateString());
                        $set('period_end', $end?->toDateString());
                        $set('price_cents_snapshot', $type->price_cents / 100);
                        $set('membership_type_slug_snapshot', $type->slug);
                        $set('membership_type_name_snapshot', $type->name);
                    }),

                DatePicker::make('period_start')->required()->native(false),
                DatePicker::make('period_end')->native(false)
                    ->helperText('Null for life / honorary memberships (duration_months = 0).'),

                Select::make('status')
                    ->options(collect(MembershipStatus::cases())
                        ->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all())
                    ->required()
                    ->default(MembershipStatus::PendingPayment->value),

                TextInput::make('price_cents_snapshot')
                    ->label('Price paid (ZAR)')
                    ->helperText('Leave empty if the actual paid amount is unknown (e.g. legacy import).')
                    ->numeric()
                    ->prefix('R')
                    ->suffix('.00')
                    ->dehydrateStateUsing(fn ($state) => $state === null || $state === ''
                        ? null
                        : (int) round(((float) $state) * 100))
                    ->formatStateUsing(fn ($state) => $state === null ? null : $state / 100),

                TextInput::make('membership_type_slug_snapshot')->required()->readOnly(),
                TextInput::make('membership_type_name_snapshot')->required()->readOnly(),

                Textarea::make('admin_notes')->columnSpanFull()->rows(2),
            ])->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('period_end', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with(['payments' => fn ($q) => $q->latest('created_at')]))
            ->columns([
                TextColumn::make('membership_type_name_snapshot')->label('Type')->badge(),
                TextColumn::make('period_start')->date('d M Y')->label('Start'),
                TextColumn::make('period_end')->date('d M Y')->label('End')
                    ->color(fn (Membership $record) => $record->isLapsed() ? 'danger' : null),
                TextColumn::make('status')
                    ->badge()
                    ->state(fn (Membership $record) => $record->effectiveStatus())
                    ->formatStateUsing(fn (?MembershipStatus $state) => $state?->label())
                    ->color(fn (?MembershipStatus $state) => $state?->color() ?? 'gray')
                    ->description(fn (Membership $record) => $record->isLapsed()
                        ? 'Still marked active — period has ended'
                        : null),

                TextColumn::make('renewal_source')
                    ->label('Source')
                    ->badge()
                    ->formatStateUsing(fn (?RenewalSource $state) => $state?->label())
                    ->color(fn (?RenewalSource $state) => $state?->color() ?? 'gray')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                // Visible by default: the treasurer opens a member's
                // memberships tab specifically to match a bank deposit to
                // whichever period the reference belongs to.
                TextColumn::make('payment_reference')
                    ->label('Payment ref')
                    ->state(fn (Membership $record) => $record->payments->first()?->reference)
                    ->copyable()
                    ->copyMessage('Reference copied')
                    ->fontFamily('mono')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('payment_status')
                    ->label('Payment')
                    ->state(fn (Membership $record) => $record->payments->first()?->status)
                    ->badge()
                    ->formatStateUsing(fn (?PaymentStatus $state) => $state?->label() ?? '—')
                    ->color(fn (?PaymentStatus $state) => $state?->color() ?? 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('price_cents_snapshot')
                    ->label('Price paid')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->formatStateUsing(function ($state, $record) {
                        $current = $record->membershipType?->price_cents;
                        if ($state === null) {
                            return $current !== null
                                ? '<span class="text-gray-400">—</span> <span class="text-xs text-gray-500">(type R '
                                    .number_format($current / 100, 2).')</span>'
                                : '<span class="text-gray-400">—</span>';
                        }
                        $paid = 'R '.number_format($state / 100, 2);
                        if ($current !== null && (int) $current !== (int) $state) {
                            $paid .= ' <span class="text-xs text-gray-500">(now R '
                                .number_format($current / 100, 2).')</span>';
                        }

                        return $paid;
                    })
                    ->html()
                    ->alignEnd(),
                TextColumn::make('approved_at')
                    ->label('Approved on')
                    ->dateTime('d M Y')
                    ->tooltip('Date this membership was approved'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(MembershipStatus::cases())
                        ->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all()),
            ])
            ->headerActions([
                CreateAction::make()
                    ->after(function (Membership $record): void {
                        // Mirror the standalone Memberships create page:
                        // generate the EFT reference up-front for any
                        // pending_payment membership so the treasurer
                        // (and member) have the reference immediately.
                        if ($record->status !== MembershipStatus::PendingPayment) {
                            return;
                        }

                        if ($record->payments()->exists()) {
                            return;
                        }

                        $reference = app(PaymentReferenceGenerator::class)->generate();

                        MembershipPayment::create([
                            'membership_id' => $record->id,
                            'provider' => PaymentProvider::ManualEft->value,
                            'status' => PaymentStatus::Pending->value,
                            'amount_cents' => $record->price_cents_snapshot
                                ?? $record->membershipType?->price_cents
                                ?? 0,
                            'currency' => 'ZAR',
                            'reference' => $reference,
                        ]);
                    }),
            ])
            ->recordActions([
                Action::make('approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (Membership $record) => in_array($record->status, [MembershipStatus::PendingApproval, MembershipStatus::PendingPayment]))
                    ->requiresConfirmation()
                    ->action(fn (Membership $record) => app(MemberService::class)->activate($record, auth()->user())),
                QuickEditMembershipAction::make(),
                ActionGroup::make([
                    RenewMembershipAction::make(),
                    ResendMembershipPaymentRequestAction::forMembership(),
                    EditAction::make()
                        ->label('Full edit')
                        ->after(function (Membership $record): void {
                            if ($record->status === MembershipStatus::Active || $record->price_cents_snapshot === 0) {
                                $record->payments()
                                    ->where('status', PaymentStatus::Pending->value)
                                    ->update([
                                        'status' => $record->status === MembershipStatus::Active
                                            ? PaymentStatus::Confirmed->value
                                            : PaymentStatus::Cancelled->value,
                                        'confirmed_at' => $record->status === MembershipStatus::Active ? now() : null,
                                        'confirmed_by_user_id' => auth()->id(),
                                    ]);
                            }

                            LapsedActivationWarning::notify($record);
                        }),
                    DeleteAction::make(),
                ])->tooltip('More actions'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
