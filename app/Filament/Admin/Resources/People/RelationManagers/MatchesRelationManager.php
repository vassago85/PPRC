<?php

namespace App\Filament\Admin\Resources\People\RelationManagers;

use App\Enums\EventRegistrationStatus;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class MatchesRelationManager extends RelationManager
{
    protected static string $relationship = 'eventRegistrations';

    protected static ?string $title = 'Matches shot';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('registered_at', 'desc')
            ->columns([
                TextColumn::make('event.title')->label('Match'),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (?EventRegistrationStatus $state) => $state?->label())
                    ->color(fn (?EventRegistrationStatus $state) => $state?->color() ?? 'gray'),
                TextColumn::make('registered_at')->date('d M Y')->label('Entered'),
            ]);
    }
}
