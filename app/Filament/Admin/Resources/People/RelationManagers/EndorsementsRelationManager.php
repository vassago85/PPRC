<?php

namespace App\Filament\Admin\Resources\People\RelationManagers;

use App\Enums\EndorsementStatus;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class EndorsementsRelationManager extends RelationManager
{
    protected static string $relationship = 'endorsementRequests';

    protected static ?string $title = 'Endorsements';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (?EndorsementStatus $state) => $state?->label())
                    ->color(fn (?EndorsementStatus $state) => $state?->color() ?? 'gray'),
                TextColumn::make('reason')->limit(40),
                TextColumn::make('created_at')->date('d M Y')->label('Requested'),
            ]);
    }
}
