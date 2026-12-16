<?php

namespace App\Filament\Admin\Resources\People\RelationManagers;

use App\Enums\PaymentStatus;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'Payments';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('reference')->fontFamily('mono'),
                TextColumn::make('amount_cents')
                    ->label('Amount')
                    ->formatStateUsing(fn ($state) => 'R '.number_format(((int) $state) / 100, 2)),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (?PaymentStatus $state) => $state?->label())
                    ->color(fn (?PaymentStatus $state) => $state?->color() ?? 'gray'),
                TextColumn::make('submitted_at')->date('d M Y')->placeholder('—'),
            ]);
    }
}
