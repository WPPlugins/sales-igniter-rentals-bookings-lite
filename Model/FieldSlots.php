<?php

namespace Sibooking\Model;

/**
 * Named places in this plugin's field groups (the product box and Rentals > Settings)
 * where another plugin may insert fields of its own (review finding ARCH-05).
 *
 * A plugin that adds fields names the field each of its own follows. Naming it by raw key
 * breaks silently the day that field changes; a slot is a name this plugin keeps pointing
 * at the right field: change the field, change the slot here, and FieldSlotsTest fails if
 * a slot names a field the JSON no longer has.
 *
 * A plugin writes `@<slot>` where it would have written a key (Sibooking\Api::fieldSlot()).
 *
 * No init(): InitLoader skips it.
 */
final class FieldSlots {

    /** slot => the key of the Lite field the add-on's fields follow */
    const SLOTS = [
        // product box, General tab: after the Rental Type
        'product.rental_type'     => 'field_61d28a385f491',
        // product box: the Pricing tab itself (fields placed here come first in the tab)
        'product.pricing'         => 'field_61d2888df0c1e',
        // product box, Pricing tab: after the Daily Price
        'product.rates'           => 'field_61d288bdf0c1f',
        // product box, Pricing tab: after "Your own price text"
        'product.price_display'   => 'field_620cef88bb57a',
        // product box: after the last availability field (Calendar Rules tab)
        'product.availability'    => 'field_61d2c2ffb0ff3',
        // product box, Guests tab: after its last field (Most pets)
        'product.guests'          => 'field_68d3d2b0c0004',
        // Rentals > Settings, Calendar section: after its last field
        'settings.calendar'       => 'field_61d2c347fbf09',
        // Rentals > Settings, Emails section: after the Return reminder timings
        'settings.reminders'      => 'field_64ab54d9e8a87',
        // Rentals > Settings, Emails section: after the return reminder email's last field
        'settings.emails'         => 'field_sibmail_return_type',
        // Rentals > Settings, Calendar section: after the store's opening hours
        'settings.store_hours'    => 'field_61d2bffe998a2',
        // Rentals > Settings, Pricing section (the first): after "Also charge the return day"
        // (1.0.15; an add-on's store pricing settings follow it, before "Generate my price")
        'settings.pricing'        => 'field_68f6a00000032',
    ];

    /**
     * @param string $slot a name from SLOTS, with or without the leading '@'
     * @return string the field key, '' for an unknown slot
     */
    public static function anchor( $slot ) {
        $slot = ltrim( (string) $slot, '@' );
        return isset( self::SLOTS[ $slot ] ) ? self::SLOTS[ $slot ] : '';
    }
}
