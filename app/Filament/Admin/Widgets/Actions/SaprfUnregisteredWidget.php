<?php

namespace App\Filament\Admin\Widgets\Actions;

use App\Models\Member;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SaprfUnregisteredWidget extends PeopleQueueWidget
{
    protected function queueHeading(): string
    {
        return 'SAPRF numbers not on the federation list';
    }

    protected function viewAllParameters(): array
    {
        return [
            'filters' => ['saprf_unregistered' => ['isActive' => true]],
        ];
    }

    public function table(Table $table): Table
    {
        return $this->queueTable($table)
            ->query(Member::query()->saprfUnregistered()->with('user'))
            ->columns([
                TextColumn::make('first_name')
                    ->label('Person')
                    ->formatStateUsing(fn (Member $record) => $record->fullName()),
                TextColumn::make('saprf_membership_number')->label('SAPRF #'),
            ]);
    }
}
