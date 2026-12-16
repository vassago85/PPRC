<?php

namespace App\Filament\Admin\Widgets\Actions;

use App\Filament\Admin\Resources\People\PeopleResource;
use Filament\Actions\Action;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

abstract class PeopleQueueWidget extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    abstract protected function queueHeading(): string;

    /** @return array<string, mixed> */
    abstract protected function viewAllParameters(): array;

    public static function canView(): bool
    {
        return (bool) auth()->user()?->can('members.view');
    }

    protected function queueTable(Table $table): Table
    {
        return $table
            ->heading($this->queueHeading())
            ->headerActions([
                Action::make('view_all')
                    ->label('View all')
                    ->url(PeopleResource::getUrl('index', $this->viewAllParameters())),
            ])
            ->paginated([5])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('Nothing in this queue');
    }
}
