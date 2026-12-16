<?php

namespace App\Filament\Admin\Widgets\Actions;

use App\Models\Member;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class StuckOnboardingWidget extends PeopleQueueWidget
{
    protected function queueHeading(): string
    {
        return 'Stuck in onboarding';
    }

    protected function viewAllParameters(): array
    {
        return [
            'tab' => 'onboarding',
            'filters' => ['stuck_onboarding' => ['isActive' => true]],
        ];
    }

    public function table(Table $table): Table
    {
        return $this->queueTable($table)
            ->query(Member::query()->stuckOnboarding()->with('user'))
            ->columns([
                TextColumn::make('first_name')
                    ->label('Person')
                    ->formatStateUsing(fn (Member $record) => $record->fullName()),
                TextColumn::make('user.email')->label('Email'),
                TextColumn::make('stage_entered_at')->label('Since')->date('d M Y'),
            ]);
    }
}
