<?php

namespace App\Filament\Admin\Widgets\Actions;

use App\Models\Member;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PendingEndorsementsWidget extends PeopleQueueWidget
{
    protected function queueHeading(): string
    {
        return 'Awaiting endorsement approval';
    }

    protected function viewAllParameters(): array
    {
        return [
            'filters' => ['pending_endorsement' => ['isActive' => true]],
        ];
    }

    public function table(Table $table): Table
    {
        return $this->queueTable($table)
            ->query(Member::query()->withPendingEndorsement()->with('user'))
            ->columns([
                TextColumn::make('first_name')
                    ->label('Person')
                    ->formatStateUsing(fn (Member $record) => $record->fullName()),
                TextColumn::make('user.email')->label('Email'),
            ]);
    }
}
