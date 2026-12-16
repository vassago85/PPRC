<?php

namespace App\Enums;

/**
 * The stage shown on the People list. Derived, never stored.
 *
 * Priority when more than one fact is true (see Member::lifecycleStage()):
 *   resigned, then abandoned (pending only), then life, then expiring,
 *   then active, then lapsed, then onboarding, then prospect.
 *
 * Resigned is not one of the seven roster stages. Those people stay on
 * the All tab with this badge, and a suspension never changes the stage.
 */
enum LifecycleStage: string
{
    case Prospect = 'prospect';
    case Onboarding = 'onboarding';
    case Active = 'active';
    case Expiring = 'expiring';
    case Lapsed = 'lapsed';
    case Life = 'life';
    case Abandoned = 'abandoned';
    case Resigned = 'resigned';

    public function label(): string
    {
        return match ($this) {
            self::Prospect => 'Prospect',
            self::Onboarding => 'Onboarding',
            self::Active => 'Active',
            self::Expiring => 'Expiring',
            self::Lapsed => 'Lapsed',
            self::Life => 'Life',
            self::Abandoned => 'Abandoned',
            self::Resigned => 'Resigned',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Prospect => 'gray',
            self::Onboarding => 'warning',
            self::Active => 'success',
            self::Expiring => 'warning',
            self::Lapsed => 'danger',
            self::Life => 'info',
            self::Abandoned => 'gray',
            self::Resigned => 'gray',
        };
    }
}
