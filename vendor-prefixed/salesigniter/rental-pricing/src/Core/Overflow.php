<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core;

/**
 * An amount left the 64-bit integer range (absurd rates × quantity × party sizes).
 * Engine::price() answers it as `amount_too_large`; it never escapes the engine.
 */
final class Overflow extends \OverflowException
{
}
