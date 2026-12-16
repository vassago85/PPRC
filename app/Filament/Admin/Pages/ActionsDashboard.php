<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Widgets\Actions\ExpiringMembersWidget;
use App\Filament\Admin\Widgets\Actions\PendingEndorsementsWidget;
use App\Filament\Admin\Widgets\Actions\SaprfUnregisteredWidget;
use App\Filament\Admin\Widgets\Actions\StuckOnboardingWidget;
use App\Filament\Admin\Widgets\Actions\UnmatchedPaymentsWidget;
use App\Filament\Admin\Widgets\Actions\WinBackWidget;
use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Icons\Heroicon;

class ActionsDashboard extends BaseDashboard
{
    protected static string $routePath = '/';

    protected static ?string $navigationLabel = 'Actions';

    protected static ?string $title = 'Actions';

    protected static ?int $navigationSort = -2;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    public function getWidgets(): array
    {
        return [
            StuckOnboardingWidget::class,
            ExpiringMembersWidget::class,
            WinBackWidget::class,
            PendingEndorsementsWidget::class,
            SaprfUnregisteredWidget::class,
            UnmatchedPaymentsWidget::class,
        ];
    }

    public function getColumns(): int|array
    {
        return 1;
    }
}
