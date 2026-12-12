<?php

namespace App\Enums;

enum MovementType: string
{
    case Receipt = 'receipt';
    case Usage = 'usage';
    case Adjustment = 'adjustment';

    public function label(): string
    {
        return match ($this) {
            self::Receipt => 'Penerimaan',
            self::Usage => 'Pemakaian',
            self::Adjustment => 'Penyesuaian',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Receipt => 'success',
            self::Usage => 'info',
            self::Adjustment => 'warning',
        };
    }
}
