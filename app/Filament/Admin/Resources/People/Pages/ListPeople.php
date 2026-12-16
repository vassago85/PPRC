<?php

namespace App\Filament\Admin\Resources\People\Pages;

use App\Filament\Admin\Resources\People\PeopleResource;
use App\Models\Member;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListPeople extends ListRecords
{
    protected static string $resource = PeopleResource::class;

    /** Tight rows and a sticky header are scoped off this class in the admin theme. */
    protected array $extraBodyAttributes = [
        'class' => 'pprc-people-list',
    ];

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All')
                ->badge(number_format(Member::query()->count())),

            'prospect' => Tab::make('Prospect')
                ->modifyQueryUsing(fn (Builder $query) => $query->stageProspect())
                ->badge(Member::query()->stageProspect()->count()),

            'onboarding' => Tab::make('Onboarding')
                ->modifyQueryUsing(fn (Builder $query) => $query->stageOnboarding())
                ->badge(Member::query()->stageOnboarding()->count())
                ->badgeColor('warning'),

            'active' => Tab::make('Active')
                ->modifyQueryUsing(fn (Builder $query) => $query->stageActive())
                ->badge(Member::query()->stageActive()->count())
                ->badgeColor('success'),

            'expiring' => Tab::make('Expiring')
                ->modifyQueryUsing(fn (Builder $query) => $query->stageExpiring())
                ->badge(Member::query()->stageExpiring()->count())
                ->badgeColor('warning'),

            'lapsed' => Tab::make('Lapsed')
                ->modifyQueryUsing(fn (Builder $query) => $query->stageLapsed())
                ->badge(Member::query()->stageLapsed()->count())
                ->badgeColor('danger'),

            'life' => Tab::make('Life')
                ->modifyQueryUsing(fn (Builder $query) => $query->stageLife())
                ->badge(Member::query()->stageLife()->count())
                ->badgeColor('info'),

            'abandoned' => Tab::make('Abandoned')
                ->modifyQueryUsing(fn (Builder $query) => $query->stageAbandoned())
                ->badge(Member::query()->stageAbandoned()->count()),
        ];
    }
}
