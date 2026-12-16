<?php

namespace App\Filament\Admin\Resources\People;

use App\Filament\Admin\Resources\Members\Pages\CreateMember;
use App\Filament\Admin\Resources\Members\Pages\EditMember;
use App\Filament\Admin\Resources\Members\Pages\ViewMember;
use App\Filament\Admin\Resources\Members\RelationManagers\ClubBadgesRelationManager;
use App\Filament\Admin\Resources\Members\RelationManagers\MembershipsRelationManager;
use App\Filament\Admin\Resources\Members\RelationManagers\SubMembersRelationManager;
use App\Filament\Admin\Resources\Members\Schemas\MemberForm;
use App\Filament\Admin\Resources\People\Pages\ListPeople;
use App\Filament\Admin\Resources\People\RelationManagers\EndorsementsRelationManager;
use App\Filament\Admin\Resources\People\RelationManagers\MatchesRelationManager;
use App\Filament\Admin\Resources\People\RelationManagers\PaymentsRelationManager;
use App\Filament\Admin\Resources\People\Tables\PeopleTable;
use App\Models\Member;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class PeopleResource extends Resource
{
    protected static ?string $model = Member::class;

    protected static ?string $slug = 'people';

    protected static ?string $navigationLabel = 'People';

    protected static ?string $modelLabel = 'person';

    protected static ?string $pluralModelLabel = 'people';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'membership_number';

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('members.view');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Member::query()->stageOnboarding()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Applications in progress';
    }

    public static function getGloballySearchableAttributes(): array
    {
        return [
            'membership_number',
            'first_name',
            'last_name',
            'phone_number',
            'id_number',
            'saprf_membership_number',
        ];
    }

    public static function getGlobalSearchResultTitle($record): string
    {
        $name = trim($record->first_name.' '.$record->last_name);

        return $name !== '' ? $name : ('Member #'.$record->membership_number);
    }

    public static function getGlobalSearchResultDetails($record): array
    {
        return array_filter([
            'Member #' => $record->membership_number,
            'Phone' => $record->phone_number,
            'Stage' => $record->lifecycleStage()->label(),
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        return MemberForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PeopleTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            MembershipsRelationManager::class,
            EndorsementsRelationManager::class,
            ClubBadgesRelationManager::class,
            PaymentsRelationManager::class,
            MatchesRelationManager::class,
            SubMembersRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPeople::route('/'),
            'create' => CreateMember::route('/create'),
            'view' => ViewMember::route('/{record}'),
            'edit' => EditMember::route('/{record}/edit'),
        ];
    }
}
