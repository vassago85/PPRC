<?php

namespace App\Filament\Admin\Widgets\Actions;

use App\Models\Member;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class WinBackWidget extends PeopleQueueWidget
{
    protected function queueHeading(): string
    {
        return 'Expired in the last 90 days';
    }

    protected function viewAllParameters(): array
    {
        return [
            'tab' => 'lapsed',
            'filters' => ['win_back' => ['isActive' => true]],
        ];
    }

    public function table(Table $table): Table
    {
        return $this->queueTable($table)
            ->query(Member::query()->winBack()->with('user'))
            ->columns([
                TextColumn::make('first_name')
                    ->label('Person')
                    ->formatStateUsing(fn (Member $record) => $record->fullName()),
                TextColumn::make('expiry_date')->label('Expired')->date('d M Y'),
            ]);
    }
}
