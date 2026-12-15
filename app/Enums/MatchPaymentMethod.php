<?php

namespace App\Enums;

enum MatchPaymentMethod: string
{
    case Eft = 'eft';
    case Cash = 'cash';
    // Card payments route through the Shooting Sports pay page (Paystack
    // subaccount). The money lands in the club account the same way as an
    // EFT would; the method name is just how match directors see it on
    // the day-of report, split from EFT and Cash so reconciliation is clear.
    case Card = 'card';

    public function label(): string
    {
        return match ($this) {
            self::Eft => 'EFT',
            self::Cash => 'Cash',
            self::Card => 'Card',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $c) => [$c->value => $c->label()])
            ->all();
    }
}
