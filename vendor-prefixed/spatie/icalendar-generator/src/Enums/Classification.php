<?php

namespace Sibooking\Vendor\Spatie\IcalendarGenerator\Enums;

use Sibooking\Vendor\Spatie\Enum\Enum;

/**
 * @method static self public()
 * @method static self private()
 * @method static self confidential()
 */
class Classification extends Enum
{
    protected static function values(): array
    {
        return [
            'public' => 'PUBLIC',
            'private' => 'PRIVATE',
            'confidential' => 'CONFIDENTIAL',
        ];
    }
}
