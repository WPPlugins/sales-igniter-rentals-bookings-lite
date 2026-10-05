<?php

namespace Sibooking\Model;

/**
 * The ways a product can be booked (Rental Type, on the product's General tab):
 * by date, or by date and time of day.
 *
 * The list is open: another plugin may register a rental type of its own
 * through `sibooking_rental_types`, which also puts it in the Rental Type
 * select. A product whose stored type is not registered on this site is booked
 * as the plain calendar of its kind (see of()), so a value saved while such a
 * plugin was active never leaves a product unbookable.
 */
class RentalTypes {

    const DATE     = 'date';
    const DATETIME = 'datetime';

    /** ACF key of the Rental Type select on the product. */
    const FIELD_KEY = 'field_61d28a385f491';

    public function init() {
        add_filter( 'acf/load_field/key=' . self::FIELD_KEY, [ $this, 'choices' ] );
    }

    /**
     * Every registered rental type: type => [ 'label' => string, 'time' => bool,
     * 'help' => string ], where `time` means the customer picks a time of day as well
     * as a date and `help` is the line the Rental Type field explains it with.
     *
     * @return array<string, array{label: string, time: bool, help: string}>
     */
    public static function all() {
        $types = [
            self::DATE     => [ 'label' => __( 'Date', 'sales-igniter-rentals-bookings-lite' ), 'time' => false, 'help' => '' ],
            self::DATETIME => [ 'label' => __( 'Date and Time', 'sales-igniter-rentals-bookings-lite' ), 'time' => true, 'help' => '' ],
        ];
        /**
         * The rental types a product can be booked by. Add one as
         * `$types['mytype'] = [ 'label' => 'My type', 'time' => false, 'help' => 'My type - ...' ]`;
         * the plugin that adds it renders and prices it.
         *
         * @since 1.0.9
         *
         * @param array $types type => [ 'label' => string, 'time' => bool, 'help' => string ]
         */
        $filtered = apply_filters( 'sibooking_rental_types', $types );
        if ( ! is_array( $filtered ) ) {
            return $types;
        }
        $out = [];
        foreach ( $filtered as $type => $def ) {
            if ( ! is_string( $type ) || '' === $type || ! is_array( $def ) ) {
                continue;
            }
            $out[ $type ] = [
                'label' => isset( $def['label'] ) ? (string) $def['label'] : $type,
                'time'  => ! empty( $def['time'] ),
                'help'  => isset( $def['help'] ) ? (string) $def['help'] : '',
            ];
        }
        // the two this plugin books by are always there
        return $out + $types;
    }

    /**
     * The rental type a product is booked by on this site.
     *
     * The stored value when it is registered; nothing stored is a date rental; a
     * value that is not registered here is booked as a plain date calendar, or a
     * date and time calendar when its name says it uses the time of day.
     *
     * @param int|string|null $productId
     * @return string
     */
    public static function of( $productId ) {
        $type = (string) Config::field( 'sibooking_rental_type', $productId );
        if ( '' === $type ) {
            return self::DATE;
        }
        if ( isset( self::all()[ $type ] ) ) {
            return $type;
        }
        return false !== strpos( $type, 'time' ) ? self::DATETIME : self::DATE;
    }

    /**
     * Does a rental type ask for a time of day?
     *
     * @param string $type
     * @return bool
     */
    public static function usesTime( $type ) {
        $all = self::all();
        return isset( $all[ $type ] ) ? $all[ $type ]['time'] : false;
    }

    /**
     * acf/load_field for the Rental Type select: a registered type that is not among
     * the field's choices yet is added to them, and its help line to the instructions.
     *
     * @param array $field
     * @return array
     */
    public function choices( $field ) {
        if ( ! is_array( $field ) ) {
            return $field;
        }
        $choices = isset( $field['choices'] ) && is_array( $field['choices'] ) ? $field['choices'] : [];
        $help    = [];
        foreach ( self::all() as $type => $def ) {
            if ( ! isset( $choices[ $type ] ) ) {
                $choices[ $type ] = $def['label'];
                if ( '' !== $def['help'] ) {
                    $help[] = $def['help'];
                }
            }
        }
        $field['choices'] = $choices;
        if ( $help ) {
            $field['instructions'] = implode( "\r\n", array_merge( array_filter( [ (string) ( $field['instructions'] ?? '' ) ] ), $help ) );
        }
        return $field;
    }
}
