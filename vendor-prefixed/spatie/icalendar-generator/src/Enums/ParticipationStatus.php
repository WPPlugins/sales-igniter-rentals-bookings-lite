<?php

namespace Sibooking\Vendor\Spatie\IcalendarGenerator\Enums;

use Sibooking\Vendor\Spatie\Enum\Enum;

/**
 * @method static self needs_action()
 * @method static self accepted()
 * @method static self declined()
 * @method static self tentative()
 * @method static self delegated()
 */
class ParticipationStatus extends Enum
{
    protected static function values(): array
    {
        return [
            'needs_action' => 'NEEDS-ACTION',
            'accepted' => 'ACCEPTED',
            'declined' => 'DECLINED',
            'tentative' => 'TENTATIVE',
            'delegated' => 'DELEGATED',
        ];
    }
}
