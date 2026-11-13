<?php

namespace Sibooking\Includes;

use Sibooking\Model\Availability;
use Sibooking\Model\CalendarConfig;
use Sibooking\Model\DisabledDates;
use Sibooking\Model\RentalTypes;

/**
 * A grouped product whose children are rentals: one date picker on the grouped page for
 * every rental child the customer picks (until 1.0.13 the page listed the children with no
 * picker, and adding them answered "Please enter the booking dates").
 *
 *  - The picker is the store's own (the calendar template with calendar_type 'grouped',
 *    built by Ajax\Calendar::groupedCalendarData() from settings()): it asks for the time of
 *    day when any rental child does, and greys only what every child refuses (the closed
 *    days they share, before the earliest start any of them allows). It shows no stock:
 *    each child has its own.
 *  - Once the dates are chosen, sibooking-grouped.js asks quote() about every rental child:
 *    is it free for them (Model\Availability::check(), the answer add to cart gives) and
 *    what it costs (Ajax\Price::quote(), the cart's arithmetic). A child that is not free
 *    is flagged in its row and its quantity box is switched off; the chosen children's
 *    total shows with the dates. A child whose price a plugin keeps off the storefront
 *    (Price::visible(), context booking_bar) shows no price, and while such a child is
 *    chosen no total shows either.
 *  - WooCommerce's grouped add to cart posts the dates with the children's quantities, so
 *    each rental child goes in the cart with them (DatesCart); a date-only child leaves out
 *    the times a timed sibling asked for (dropsTimes()). A refused child's notice names it
 *    (name_notices()). Children that are not rentals add as they always did.
 *  - A rental child the shared picker cannot book (a rental type another plugin adds) gets
 *    a Reserve link to its own page instead of a quantity box.
 */
class GroupedRentals {

    /** The calendar template's `calendar_type` and the calendar data's `displayType`. */
    const DISPLAY = 'grouped';

    /** The most children one request asks about (the quote endpoint is public). */
    const MAX_CHILDREN = 50;

    /** @var array<int,int> error notices before a child's add-to-cart validation ran, by product id */
    private $noticesBefore = [];

    public function init() {
        add_filter( 'woocommerce_grouped_product_list_column_quantity', [ $this, 'quantity_column' ], 20, 2 );
        add_filter( 'woocommerce_grouped_product_list_column_price', [ $this, 'price_column' ], 20, 2 );
        add_action( 'wp_ajax_sibooking_grouped_quote', [ $this, 'quote' ] );
        add_action( 'wp_ajax_nopriv_sibooking_grouped_quote', [ $this, 'quote' ] );
        add_filter( 'woocommerce_add_to_cart_validation', [ $this, 'count_notices' ], 9, 2 );
        add_filter( 'woocommerce_add_to_cart_validation', [ $this, 'name_notices' ], 11, 2 );
    }

    /* ------------------------------------------------------------ the group */

    /**
     * The rental children of a grouped product, in its order (published ones; a shop
     * manager previewing also sees drafts, as WooCommerce's own list does).
     *
     * @param \WC_Product|int|null $product
     * @return \WC_Product[]
     */
    public static function rentalChildren( $product ) {
        $product = is_numeric( $product ) ? wc_get_product( (int) $product ) : $product;
        if ( ! $product instanceof \WC_Product || ! $product->is_type( 'grouped' ) ) {
            return [];
        }
        $out = [];
        foreach ( array_slice( array_map( 'intval', (array) $product->get_children() ), 0, self::MAX_CHILDREN ) as $id ) {
            $child = $id ? wc_get_product( $id ) : null;
            if ( ! $child || ! sibooking_is_booking( $child ) ) {
                continue;
            }
            if ( 'publish' !== $child->get_status() && ! current_user_can( 'edit_post', $id ) ) {
                continue;
            }
            $out[] = $child;
        }
        return $out;
    }

    /**
     * Whether the grouped page's picker books this rental child: a date or a date-and-time
     * rental. A rental type another plugin registers (a fixed length, a departure) has its
     * own picker, so the child is booked on its own page.
     *
     * @param \WC_Product $child
     * @return bool
     */
    public static function bookable( $child ) {
        if ( ! $child instanceof \WC_Product || ! sibooking_is_booking( $child ) ) {
            return false;
        }
        $type     = RentalTypes::of( $child->get_id() );
        $bookable = in_array( $type, [ RentalTypes::DATE, RentalTypes::DATETIME ], true );
        /**
         * Whether a rental child of a grouped product is booked with the grouped page's
         * shared date picker. False gives it a Reserve link to its own page instead of a
         * quantity box (a plugin whose rentals need their own picker says so here).
         *
         * @since 1.0.13
         *
         * @param bool        $bookable true for a date or a date-and-time rental
         * @param \WC_Product $child
         * @param string      $type     its rental type (Model\RentalTypes::of())
         */
        return (bool) apply_filters( 'sibooking_grouped_child_bookable', $bookable, $child, $type );
    }

    /**
     * The rental children the shared picker books.
     *
     * @param \WC_Product|int|null $product
     * @return \WC_Product[]
     */
    public static function bookableChildren( $product ) {
        return array_values( array_filter( self::rentalChildren( $product ), [ self::class, 'bookable' ] ) );
    }

    /** A grouped product with at least one rental child the shared picker books. */
    public static function isRentalGroup( $product ) {
        return (bool) self::bookableChildren( $product );
    }

    /**
     * Is $productId added as part of the grouped product $groupId?
     *
     * @param int $productId
     * @param int $groupId
     * @return bool
     */
    public static function inGroup( $productId, $groupId ) {
        $group = $groupId ? wc_get_product( (int) $groupId ) : null;
        return $group && $group->is_type( 'grouped' ) && in_array( (int) $productId, array_map( 'intval', (array) $group->get_children() ), true );
    }

    /**
     * Whether a child added from a grouped page leaves out the posted times: the shared
     * picker asks for times when any rental child is timed, and a date-only child keeps to
     * whole days (its start day 00:00, its end as DatesCart reads a date-only end).
     *
     * @param int $productId the child being added
     * @param int $groupId   the grouped product the request came from (DatesCart::groupedRequestId())
     * @return bool
     */
    public static function dropsTimes( $productId, $groupId ) {
        return $groupId > 0 && self::inGroup( $productId, $groupId ) && ! RentalTypes::usesTime( RentalTypes::of( (int) $productId ) );
    }

    /**
     * The window a child is booked for: the picked dates, with the times only when it is
     * timed (exactly what DatesCart puts in the cart for it).
     *
     * @return string[] [ start, end ]
     */
    public static function window( $productId, $from, $to, $fromtime = '', $totime = '' ) {
        if ( ! RentalTypes::usesTime( RentalTypes::of( (int) $productId ) ) ) {
            $fromtime = '';
            $totime   = '';
        }
        return DatesCart::rentalWindow( $from, $to, $fromtime, $totime );
    }

    /**
     * What the shared picker allows, worked out from the children it books:
     *
     *  - calendarType: date and time when any child is timed, else date;
     *  - minDate: the earliest start any child allows; maxFutureDaysDate: the latest
     *    (none when any child has no limit);
     *  - minLength / maxLength / lengthUnit: the children's own when they all agree,
     *    else none (each child's own is checked once the dates are picked);
     *  - closed (both / start / end): the closed days every child has.
     *
     * @param int|\WC_Product $group
     * @return array
     */
    public static function settings( $group ) {
        $children = self::bookableChildren( $group );
        $config   = new CalendarConfig();
        $timed    = false;
        $min      = null;
        $max      = null;
        $noMax    = false;
        $minLen   = [];
        $maxLen   = [];
        $units    = [];
        $closed   = [ 'both' => null, 'start' => null, 'end' => null ];
        $disabled = new DisabledDates();
        foreach ( $children as $child ) {
            $id    = $child->get_id();
            $timed = $timed || RentalTypes::usesTime( RentalTypes::of( $id ) );
            $start = (string) $config->getEarliestStart( $id );
            $min   = null === $min || strcmp( $start, $min ) < 0 ? $start : $min;
            $until = (string) $config->getMaxFutureDaysDate( $id );
            if ( '' === $until ) {
                $noMax = true;
            } elseif ( null === $max || strcmp( $until, $max ) > 0 ) {
                $max = $until;
            }
            $minLen[ wp_json_encode( $config->getMinBookingLength( $id ) ) ] = $config->getMinBookingLength( $id );
            $maxLen[ wp_json_encode( $config->getMaxBookingLength( $id ) ) ] = $config->getMaxBookingLength( $id );
            $units[ Price::lengthUnit( $id ) ] = true;
            foreach ( array_keys( $closed ) as $type ) {
                $closed[ $type ] = self::shared( $closed[ $type ], (array) $disabled->get_disabled_dates_by_product( $id, true, $type ) );
            }
        }
        return [
            'calendarType'      => $timed ? RentalTypes::DATETIME : RentalTypes::DATE,
            'minDate'           => null === $min ? \Sibooking\Model\Clock::now()->format( 'Y-m-d H:i:s' ) : $min,
            'maxFutureDaysDate' => $noMax || null === $max ? '' : $max,
            'minLength'         => 1 === count( $minLen ) ? reset( $minLen ) : [],
            'maxLength'         => 1 === count( $maxLen ) ? reset( $maxLen ) : [],
            'lengthUnit'        => 1 === count( $units ) ? (string) key( $units ) : Price::defaultPeriod(),
            'closed'            => array_map( static function ( $list ) { return (array) $list; }, $closed ),
            'children'          => array_map( static function ( $child ) {
                return [ 'id' => $child->get_id(), 'timed' => RentalTypes::usesTime( RentalTypes::of( $child->get_id() ) ) ];
            }, $children ),
        ];
    }

    /**
     * The closed-day ranges of $list that $sofar also has (null: the first child's list).
     *
     * @param array|null $sofar
     * @param array      $list
     * @return array
     */
    private static function shared( $sofar, array $list ) {
        if ( null === $sofar ) {
            return array_values( $list );
        }
        $keys = [];
        foreach ( $list as $range ) {
            if ( is_array( $range ) && isset( $range['from'], $range['to'] ) ) {
                $keys[ $range['from'] . '|' . $range['to'] ] = true;
            }
        }
        return array_values( array_filter( $sofar, static function ( $range ) use ( $keys ) {
            return is_array( $range ) && isset( $range['from'], $range['to'], $keys[ $range['from'] . '|' . $range['to'] ] );
        } ) );
    }

    /* ------------------------------------------------------- the list rows */

    /**
     * `woocommerce_grouped_product_list_column_quantity`: a rental child the shared picker
     * cannot book is reserved on its own page.
     *
     * @param string      $html
     * @param \WC_Product $child
     * @return string
     */
    public function quantity_column( $html, $child ) {
        if ( ! $child instanceof \WC_Product || ! sibooking_is_booking( $child ) || self::bookable( $child ) ) {
            return $html;
        }
        return sprintf( '<a href="%1$s" class="button sib-grouped-own">%2$s</a>', esc_url( (string) get_permalink( $child->get_id() ) ), esc_html__( 'Reserve', 'sales-igniter-rentals-bookings-lite' ) );
    }

    /**
     * `woocommerce_grouped_product_list_column_price`: under a rental child's price, the
     * line sibooking-grouped.js fills in once the dates are picked (free or not, and the
     * price for them).
     *
     * @param string      $html
     * @param \WC_Product $child
     * @return string
     */
    public function price_column( $html, $child ) {
        if ( ! self::bookable( $child ) ) {
            return $html;
        }
        return $html . '<div class="sib-grouped-status" data-sib-child="' . esc_attr( (string) $child->get_id() ) . '" aria-live="polite" hidden></div>';
    }

    /* ------------------------------------------------------ the dates check */

    /**
     * POST admin-ajax.php?action=sibooking_grouped_quote: for the dates picked on a grouped
     * page, each rental child's answer (check()). Public and read-only like the product page
     * it serves; it carries the calendar's nonce and is rate limited like the price quote.
     */
    public function quote() {
        if ( false === check_ajax_referer( DatesCart::NONCE_ACTION, 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => 'expired', 'code' => 'bad_nonce' ], 403 );
        }
        if ( ! \Sibooking\Model\RateLimit::hit( 'quote' ) ) {
            \Sibooking\Model\RateLimit::refuse();
        }
        $groupId  = isset( $_POST['group'] ) ? absint( wp_unslash( $_POST['group'] ) ) : 0;
        $from     = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
        $to       = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
        $fromtime = isset( $_POST['fromtime'] ) ? sanitize_text_field( wp_unslash( $_POST['fromtime'] ) ) : '';
        $totime   = isset( $_POST['totime'] ) ? sanitize_text_field( wp_unslash( $_POST['totime'] ) ) : '';
        $items    = [];
        if ( isset( $_POST['items'] ) && is_array( $_POST['items'] ) ) {
            foreach ( map_deep( wp_unslash( $_POST['items'] ), 'absint' ) as $id => $qty ) {
                $items[ absint( $id ) ] = absint( $qty );
            }
        }
        if ( ! \Sibooking\Ajax\Calendar::isPublicProduct( $groupId ) || ! self::isRentalGroup( $groupId ) ) {
            wp_send_json_error( [ 'message' => 'unknown product' ], 404 );
        }
        if ( \Sibooking\Ajax\Price::spanDays( $from, $to ) > \Sibooking\Ajax\Price::maxDays() ) {
            wp_send_json_error( [ 'message' => 'too long', 'code' => 'span' ], 400 );
        }
        $result = self::check( $groupId, $from, $to, $fromtime, $totime, $items );
        if ( null === $result ) {
            wp_send_json_error( [ 'message' => 'bad dates' ], 400 );
        }
        wp_send_json_success( $result );
    }

    /**
     * Each rental child of the group for the picked dates:
     *
     *   status    'ok' (free for the quantity), 'short' (fewer free than asked for) or 'none'
     *             (not bookable on these dates: booked out, closed, too early, too short...);
     *   headline  what the row says ("Booked out on your dates"), message the reason when it
 *             is another one ("Not available on your dates" + why; both plain text);
     *   price_html the price for the dates and the quantity (ok and short), with the length;
     *             '' when a plugin keeps the child's price off the storefront (Price::visible(),
     *             context booking_bar), with `price_hidden` true;
     *   quantity  the units priced and checked (the row's, at least 1); available units free.
     *
     * plus `total` / `total_html` and `lines` (label, amount, amount_html, kind) for the
     * children with a quantity that are free, which the booking bar shows, and `notes`
     * (Ajax\Price::notes(), the `sibooking_price_quote_notes` filter) about their price. While a
     * chosen free child's price is hidden there is no total: `total` null, `total_html` '', no
     * `lines`, no `notes`, `prices_hidden` true (a total without that child would mislead, one with
     * it would give its price away).
     *
     * @param int    $groupId
     * @param string $from     Y-m-d
     * @param string $to       Y-m-d
     * @param string $fromtime HH:mm or ''
     * @param string $totime   HH:mm or ''
     * @param array  $items    child id => quantity in its row (0 = not chosen)
     * @return array|null null for dates that are not dates
     */
    public static function check( $groupId, $from, $to, $fromtime = '', $totime = '', array $items = [] ) {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $to ) || $to < $from ) {
            return null;
        }
        foreach ( [ $fromtime, $totime ] as $time ) {
            if ( '' !== (string) $time && ! preg_match( '/^\d{1,2}:\d{2}$/', (string) $time ) ) {
                return null;
            }
        }
        $exclude  = Validation::ownPendingOrderIds();
        $children = [];
        $total    = 0.0;
        $lines    = [];
        $priced   = []; // the chosen, free children as the notes filter sees them (Ajax\Price::notes())
        $hidden   = false; // a chosen, free child whose price is kept off the storefront
        foreach ( self::bookableChildren( $groupId ) as $child ) {
            $id = $child->get_id();
            /**
             * Fires before one rental child's reads in a grouped page's dates check (its
             * availability, its units free and its price); sibooking_grouped_child_end follows,
             * however they end. A plugin answers each child for its own place there: Multi
             * Location Inventory reads it at the location the child's own page would open on.
             *
             * @since 1.0.13
             *
             * @param int $id      the child
             * @param int $groupId the grouped product
             */
            do_action( 'sibooking_grouped_child_begin', $id, (int) $groupId );
            try {
                $row = self::childRow( $child, $from, $to, $fromtime, $totime, (int) ( $items[ $id ] ?? 0 ), $exclude );
            } finally {
                /**
                 * Fires after one rental child's reads in a grouped page's dates check (the pair
                 * of sibooking_grouped_child_begin).
                 *
                 * @since 1.0.13
                 *
                 * @param int $id      the child
                 * @param int $groupId the grouped product
                 */
                do_action( 'sibooking_grouped_child_end', $id, (int) $groupId );
            }
            if ( null !== $row['line'] ) {
                $total += $row['line']['total']; // rounded once, on the sum
                unset( $row['line']['total'] );
                $lines[]  = $row['line'];
                $priced[] = $row['note'];
            }
            $hidden = $hidden || ! empty( $row['hides_total'] );
            unset( $row['line'], $row['note'], $row['hides_total'] );
            $children[ $id ] = $row;
        }
        if ( $hidden ) {
            return [
                'children'      => $children,
                'total'         => null,
                'total_html'    => '',
                'lines'         => [],
                'notes'         => [],
                'prices_hidden' => true,
            ];
        }
        return [
            'children'   => $children,
            'total'      => round( $total, 2 ),
            'total_html' => wc_price( $total ),
            'lines'      => $lines,
            // what a plugin says about the chosen children's price (sibooking_price_quote_notes)
            'notes'      => $priced ? \Sibooking\Ajax\Price::notes( $priced, [ 'source' => 'grouped', 'product_id' => (int) $groupId ] ) : [],
        ];
    }

    /**
     * One rental child's row of check(), plus `line`: its booking-bar line when it is chosen and
     * free (null otherwise), with its unrounded `total`, and `note`: the same child as the price
     * notes see it (Ajax\Price::noteLine(), null when there is no line).
     *
     * @param \WC_Product $child
     * @param int         $chosen  the quantity in its row (0 = not chosen)
     * @param int[]       $exclude the visitor's own pending orders
     * @return array
     */
    private static function childRow( $child, $from, $to, $fromtime, $totime, $chosen, array $exclude ) {
        $id     = $child->get_id();
        $qty    = max( 1, $chosen );
        $line   = null;
        $note   = null;
        [ $start, $end ] = self::window( $id, $from, $to, $fromtime, $totime );
        $timed   = RentalTypes::usesTime( RentalTypes::of( $id ) );
        $reasons = Availability::check( $id, $start, $end, $qty, [ 'source' => 'cart', 'exclude_orders' => $exclude ] );
        $free    = Availability::available( $id, $start, $end, [ 'exclude_orders' => $exclude ] );
        $status  = 'ok';
        $message = '';
        if ( $reasons ) {
            $onlyStock = 1 === count( $reasons ) && isset( $reasons[ Availability::STOCK ] );
            if ( $onlyStock && $free > 0 ) {
                $status = 'short';
                /* translators: %d: how many units are free on the chosen dates */
                $message = sprintf( _n( 'Only %d left on your dates', 'Only %d left on your dates', $free, 'sales-igniter-rentals-bookings-lite' ), $free );
            } else {
                // booked out says it all; any other refusal (closed, too short...) gives its reason
                $status  = 'none';
                $message = $onlyStock ? '' : (string) reset( $reasons );
            }
        }
        $headline = __( 'Available on your dates', 'sales-igniter-rentals-bookings-lite' );
        if ( 'short' === $status ) {
            $headline = $message;
        } elseif ( 'none' === $status ) {
            $headline = '' === $message ? __( 'Booked out on your dates', 'sales-igniter-rentals-bookings-lite' ) : __( 'Not available on your dates', 'sales-igniter-rentals-bookings-lite' );
        }
        $row = [
            'status'     => $status,
            'headline'   => $headline,
            'message'    => 'none' === $status ? $message : '',
            'quantity'   => $qty,
            'chosen'     => $chosen,
            'available'  => max( 0, (int) $free ),
            'price_html' => '',
        ];
        if ( 'none' !== $status && ! Price::visible( $id, Price::SHOWN_BOOKING_BAR ) ) {
            // a plugin keeps this child's price off the storefront: no price in its row, and while
            // it is chosen and free, no total for the page (check())
            $row['price_hidden'] = true;
            $row['hides_total']  = 'ok' === $status && $chosen > 0;
        } elseif ( 'none' !== $status ) {
            $quote = \Sibooking\Ajax\Price::quote( $id, $from, $to, $timed ? $fromtime : '', $timed ? $totime : '', 'short' === $status ? max( 1, min( $qty, (int) $free ) ) : $qty );
            if ( $quote ) {
                $row['price_html'] = sprintf(
                    /* translators: 1: a price, 2: the rental length ("2 days", "3 hours") */
                    esc_html__( '%1$s for %2$s', 'sales-igniter-rentals-bookings-lite' ),
                    wp_kses_post( $quote['total_html'] ),
                    esc_html( self::lengthText( $quote, $timed ) )
                );
                if ( 'ok' === $status && $chosen > 0 ) {
                    $label = $chosen > 1 ? sprintf( '%1$s × %2$d', $child->get_name(), $chosen ) : $child->get_name();
                    $line  = [ 'label' => wp_strip_all_tags( $label ), 'amount' => round( (float) $quote['total'], 2 ), 'amount_html' => wc_price( (float) $quote['total'] ), 'kind' => 'rate', 'total' => (float) $quote['total'] ];
                    $note  = \Sibooking\Ajax\Price::noteLine( $id, $quote, $from, $to, $timed ? $fromtime : '', $timed ? $totime : '' );
                }
            }
        }
        $row['line'] = $line;
        $row['note'] = $note;
        return $row;
    }

    /** "2 days", "3 nights", "4 hours": the length a quote (Ajax\Price::quote()) priced. */
    private static function lengthText( array $quote, $timed ) {
        $hours = (float) ( $quote['hours'] ?? 0 );
        if ( $timed && $hours > 0 && $hours < 24 ) {
            $h = (int) ceil( $hours );
            /* translators: %d: hours */
            return sprintf( _n( '%d hour', '%d hours', $h, 'sales-igniter-rentals-bookings-lite' ), $h );
        }
        $unit = (string) ( $quote['length_unit'] ?? 'day' );
        $n    = null !== ( $quote['nights'] ?? null ) ? (int) $quote['nights'] : max( 1, (int) ( $quote['days'] ?? 1 ) );
        return Price::lengthText( $n, $unit );
    }

    /* ------------------------------------------- add to cart: name the child */

    /** `woocommerce_add_to_cart_validation` (9): how many error notices there were before. */
    public function count_notices( $passed, $productId = 0 ) {
        $this->noticesBefore[ (int) $productId ] = function_exists( 'wc_notice_count' ) ? wc_notice_count( 'error' ) : 0;
        return $passed;
    }

    /**
     * `woocommerce_add_to_cart_validation` (11): a child of a grouped page that was refused
     * says which one ("Tent: Not enough inventory for the dates selected"); the other
     * children may still have gone in the cart.
     */
    public function name_notices( $passed, $productId = 0 ) {
        $productId = (int) $productId;
        $before    = $this->noticesBefore[ $productId ] ?? null;
        unset( $this->noticesBefore[ $productId ] );
        if ( null === $before || ! function_exists( 'wc_get_notices' ) || wc_notice_count( 'error' ) <= $before ) {
            return $passed;
        }
        $group = ( new DatesCart() )->groupedRequestId();
        if ( ! $group || ! self::inGroup( $productId, $group ) ) {
            return $passed;
        }
        $product = wc_get_product( $productId );
        if ( ! $product ) {
            return $passed;
        }
        $all    = wc_get_notices();
        $errors = isset( $all['error'] ) && is_array( $all['error'] ) ? array_values( $all['error'] ) : [];
        $count  = count( $errors );
        for ( $i = $before; $i < $count; $i++ ) {
            if ( isset( $errors[ $i ]['notice'] ) ) {
                $errors[ $i ]['notice'] = sprintf(
                    /* translators: 1: a product name, 2: why it could not be added to the cart */
                    __( '%1$s: %2$s', 'sales-igniter-rentals-bookings-lite' ),
                    esc_html( $product->get_name() ),
                    $errors[ $i ]['notice']
                );
            }
        }
        $all['error'] = $errors;
        wc_set_notices( $all );
        return $passed;
    }
}
