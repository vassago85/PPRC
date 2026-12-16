<?php

namespace App\Filament\Admin\Widgets\Actions;

use App\Models\Member;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ExpiringMembersWidget extends PeopleQueueWidget
{
    protected function queueHeading(): string
    {
        return 'Expiring in 30 days';
    }

    protected function viewAllParameters(): array
    {
        return ['tab' => 'expiring'];
    }

    public function table(Table $table): Table
    {
        return $this->queueTable($table)
            ->query(Member::query()->stageExpiring()->with('user'))
            ->columns([
                TextColumn::make('first_name')
                    ->label('Person')
                    ->formatStateUsing(fn (Member $record) => $record->fullName()),
                TextColumn::make('expiry_date')->label('Expires')->date('d M Y'),
            ]);
    }
}
