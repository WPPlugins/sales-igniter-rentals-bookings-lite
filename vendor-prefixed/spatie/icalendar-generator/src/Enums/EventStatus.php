<?php

namespace Sibooking\Vendor\Spatie\IcalendarGenerator\Enums;

use Sibooking\Vendor\Spatie\Enum\Enum;

/**
 * @method static self tentative()
 * @method static self confirmed()
 * @method static self cancelled()
 */
class EventStatus extends Enum
{
    protected static function values(): array
    {
        return [
            'tentative' => 'TENTATIVE',
            'confirmed' => 'CONFIRMED',
            'cancelled' => 'CANCELLED',
        ];
    }
}
