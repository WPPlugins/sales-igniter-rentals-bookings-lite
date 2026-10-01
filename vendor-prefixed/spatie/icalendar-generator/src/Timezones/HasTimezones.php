<?php

namespace Sibooking\Vendor\Spatie\IcalendarGenerator\Timezones;

interface HasTimezones
{
    public function getTimezoneRangeCollection(): TimezoneRangeCollection;
}
