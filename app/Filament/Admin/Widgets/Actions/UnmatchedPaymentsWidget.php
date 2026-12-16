<?php

namespace App\Filament\Admin\Widgets\Actions;

use App\Enums\PaymentStatus;
use App\Filament\Admin\Resources\People\PeopleResource;
use App\Models\MembershipPayment;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class UnmatchedPaymentsWidget extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->can('payments.view');
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Proofs awaiting confirmation')
            ->query(
                MembershipPayment::query()
                    ->where('status', PaymentStatus::Submitted->value)
                    ->with('membership.member')
            )
            ->headerActions([
                Action::make('view_all')
                    ->label('View all')
                    ->url(PeopleResource::getUrl('index', [
                        'filters' => ['submitted_payment' => ['isActive' => true]],
                    ])),
            ])
            ->paginated([5])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('No proofs waiting')
            ->columns([
                TextColumn::make('reference')->fontFamily('mono'),
                TextColumn::make('membership.member.first_name')
                    ->label('Person')
                    ->formatStateUsing(fn (MembershipPayment $record) => $record->membership?->member?->fullName()),
                TextColumn::make('amount_cents')
                    ->label('Amount')
                    ->formatStateUsing(fn ($state) => 'R '.number_format(((int) $state) / 100, 2)),
            ]);
    }
}
