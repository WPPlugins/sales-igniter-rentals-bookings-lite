<?php

namespace Sibooking\Model;

use Sibooking\Includes\AdminOrderDates;
use Sibooking\Includes\Order;
use Sibooking\Includes\OverbookAccess;

/**
 * Swap a booked item for another (MVP-08): one rental line of an order, or one included item
 * of a composite or bundle, moves to another product or variation for the same dates, in one
 * step. The order screen's "Swap item" dialog (Includes\AdminOrderSwap) drives it.
 *
 * What a swap does, under the products' write locks (Includes\Order::lockProducts()):
 *  - the line's product, variation and name change in place (its dates, quantity, party,
 *    location and price stay; the price changes only when staff tick "Re-price the line");
 *  - its booking rows are updated in place: the booking ids, and the send and return history
 *    (which carries its own product id), are kept; the turnover is worked out again for the
 *    new product; the old product's units are free at once;
 *  - units out with the customer are returned first, with one confirm ("Mark B1 returned now
 *    and swap"), by whichever add-on records sends and returns (`sibooking_swap_units_out`,
 *    `sibooking_swap_return_units`; Lite records neither, so nothing is ever out here);
 *  - the new item is checked as the order editor checks dates (MVP-03): free for the line's
 *    dates (turnover included, this line's own booking left out, at the line's location
 *    through the `sibooking_order_line_begin` seam), and the rental rules. A shortfall or a
 *    broken rule is a warning staff confirm once ("Overbook: swap anyway"), never a refusal;
 *    a shortfall only for those who may overbook (MVP-13, Includes\OverbookAccess): anyone
 *    else sees the warning without the confirm, and a posted override is refused;
 *  - one private order note; a confirmed overbooking also goes in the order's double-booking
 *    record (Model\Overbooking, source override); an optional customer note ("Email the
 *    customer"); an entry in the order's change log (`_sibooking_changes`) and the action
 *    `sibooking_order_item_swapped`, for contract amendments and add-ons.
 *
 * Never an automatic refund: a re-priced line is a new line total, and the order's totals are
 * worked out again (a booking deposit's balance follows them in the add-on that has one).
 *
 * No init(): InitLoader skips it.
 */
final class ItemSwap {

    /** Order meta: the order's change log, a list of entries ( type swap, time, user, item, old, new, ... ). */
    const CHANGES_META = '_sibooking_changes';

    /** How many entries the dialog lists. */
    const LIMIT = 40;

    /** @var AdminOrderDates the order editor: dates, wording, booking rows */
    private $editor;

    /** @var Buffer */
    private $buffer;

    /** @var Inventory */
    private $inventory;

    /** @var Bookings */
    private $bookings;

    public function __construct() {
        $this->editor    = new AdminOrderDates();
        $this->buffer    = new Buffer();
        $this->inventory = new Inventory();
        $this->bookings  = new Bookings();
    }

    /* --------------------------------------------------------------- the line */

    /**
     * Whether a line can be swapped: a rental line with dates, or an item of a composite or
     * bundle. The package line itself has no swap (each included item has).
     *
     * @return true|\WP_Error
     */
    public static function swappable( \WC_Order $order, \WC_Order_Item_Product $item ) {
        if ( '' === (string) $item->get_meta( 'sibooking-from' ) || '' === (string) $item->get_meta( 'sibooking-to' ) ) {
            return new \WP_Error( 'sibooking_swap_dates', __( 'Set the dates first: a line without dates has nothing to swap.', 'sales-igniter-rentals-bookings-lite' ) );
        }
        // a seat on a tour is not lent out (Includes\LineStates::goesOut())
        if ( ! \Sibooking\Includes\LineStates::goesOut( $item ) ) {
            return new \WP_Error( 'sibooking_swap_kind', __( 'This line is not a rental that goes out, so it has nothing to swap.', 'sales-igniter-rentals-bookings-lite' ) );
        }
        $kit = KitLines::of( $order, $item );
        if ( $kit && $kit->isParent( $item ) ) {
            return new \WP_Error( 'sibooking_swap_kit', __( 'A composite or bundle is swapped one included item at a time.', 'sales-igniter-rentals-bookings-lite' ) );
        }
        return true;
    }

    /**
     * What the dialog says about the line: its item, dates, quantity and the units out.
     *
     * @return array
     */
    public function line( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $from    = (string) $item->get_meta( 'sibooking-from' );
        $to      = (string) $item->get_meta( 'sibooking-to' );
        $useTime = $this->editor->uses_time( $item->get_product_id() );
        $out     = $this->unitsOut( $order, $item );
        $kit     = KitLines::of( $order, $item );
        return [
            'item'      => (int) $item->get_id(),
            'name'      => $item->get_name(),
            'product'   => (int) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ),
            'from'      => $from,
            'to'        => $to,
            'dates'     => $this->editor->short_date( $from, $useTime ) . ' ' . sibooking_onward_arrow() . ' ' . $this->editor->short_date( $to, $useTime ),
            'quantity'  => max( 1, (int) $item->get_quantity() ),
            'out'       => $out,
            'canReturn' => $out > 0 && self::canReturn(),
            // a part priced with its package has no price of its own to change
            'ownPrice'  => ! $kit || ! $kit->isPart( $item ) || $kit->pricedIndividually( $item ),
        ];
    }

    /** Whether an add-on records returns, so units out can be marked returned for a swap. */
    public static function canReturn() {
        return (bool) has_filter( 'sibooking_swap_return_units' );
    }

    /** The line's booking rows (a line usually has one), oldest first. @return object[] */
    public function rows( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $itemId = (int) $item->get_id();
        $rows   = array_values( array_filter( (array) $this->bookings->getBookingByOrderId( $order->get_id() ), static function ( $row ) use ( $itemId ) {
            return is_object( $row ) && (int) $row->item_id === $itemId;
        } ) );
        usort( $rows, static function ( $a, $b ) {
            return (int) $a->booking_id <=> (int) $b->booking_id;
        } );
        if ( ! $rows ) {
            $row  = $this->editor->booking_row( $order, $item );
            $rows = $row ? [ $row ] : [];
        }
        return $rows;
    }

    /** Units of the line out with the customer (sent and not back yet), as an add-on reports them. */
    public function unitsOut( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $out = 0;
        foreach ( $this->rows( $order, $item ) as $row ) {
            $out += $this->rowOut( $row, $order, $item );
        }
        return $out;
    }

    /** Units of one booking row out with the customer. */
    private function rowOut( $row, \WC_Order $order, \WC_Order_Item_Product $item ) {
        /**
         * How many units of a booking are out with the customer (handed over and not back yet),
         * for the swap dialog (Model\ItemSwap): a line with units out is swapped only after they
         * are marked returned (`sibooking_swap_return_units`). An add-on that records sends and
         * returns answers; nothing in this plugin listens, so without one nothing is out.
         *
         * @since 1.0.16
         *
         * @param int                    $units 0
         * @param object                 $row   the booking row
         * @param \WC_Order              $order
         * @param \WC_Order_Item_Product $item
         */
        return max( 0, (int) apply_filters( 'sibooking_swap_units_out', 0, $row, $order, $item ) );
    }

    /* ------------------------------------------------------------ the targets */

    /**
     * The dialog's list for a line: products and variations it could swap to, with the units
     * each has free for the line's dates. Three groups: free for these dates (suggestions
     * first), then suggestions that are fully booked, then everything else. A sold-out entry
     * stays selectable: picking it warns and asks for one confirm.
     *
     * Without a search the suggestions come first: the other options of the same composite
     * component, then products in the same category; then other rental products by name.
     *
     * @param string $search product name or SKU, '' for the suggestions
     * @return array{line:array,groups:array}
     */
    public function candidates( \WC_Order $order, \WC_Order_Item_Product $item, $search = '' ) {
        $search  = trim( (string) $search );
        $reasons = $this->suggestions( $order, $item );
        $ids     = array_keys( $reasons );
        if ( '' !== $search ) {
            // a search lists what it finds; a suggestion that matches keeps its reason
            $ids = self::named( wc_clean( $search ), self::LIMIT * 2 );
        } else {
            $others = wc_get_products( [ 'status' => [ 'publish', 'private' ], 'limit' => 100, 'return' => 'ids', 'orderby' => 'title', 'order' => 'ASC' ] );
            $ids    = array_merge( $ids, array_map( 'intval', (array) $others ) );
        }
        $current = (int) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
        $entries = [];
        foreach ( $this->expand( $ids ) as $id ) {
            if ( $id === $current || isset( $entries[ $id ] ) || count( $entries ) >= self::LIMIT ) {
                continue;
            }
            $entry = $this->entry( $order, $item, $id, $reasons[ $id ] ?? ( $reasons[ (int) wp_get_post_parent_id( $id ) ] ?? '' ) );
            if ( $entry ) {
                $entries[ $id ] = $entry;
            }
        }
        $free = $suggested = $other = [];
        foreach ( $entries as $entry ) {
            if ( ! $entry['short'] ) {
                $free[] = $entry;
            } elseif ( '' !== $entry['reason'] ) {
                $suggested[] = $entry;
            } else {
                $other[] = $entry;
            }
        }
        // suggestions first among the free ones, in the order they were suggested
        usort( $free, static function ( $a, $b ) {
            return ( '' === $a['reason'] ? 1 : 0 ) <=> ( '' === $b['reason'] ? 1 : 0 );
        } );
        $groups = [];
        foreach ( [
            'free'      => [ __( 'Free for these dates', 'sales-igniter-rentals-bookings-lite' ), $free ],
            'suggested' => [ __( 'Suggested, fully booked', 'sales-igniter-rentals-bookings-lite' ), $suggested ],
            'other'     => [ '' !== $search ? __( 'Fully booked', 'sales-igniter-rentals-bookings-lite' ) : __( 'Other rental products, fully booked', 'sales-igniter-rentals-bookings-lite' ), $other ],
        ] as $key => $group ) {
            if ( $group[1] ) {
                $groups[] = [ 'key' => $key, 'label' => $group[0], 'items' => $group[1] ];
            }
        }
        return [ 'line' => $this->line( $order, $item ), 'groups' => $groups ];
    }

    /**
     * Products and variations whose name or SKU holds the search, as the dialog's search box says
     * ("Search by name or SKU"). WooCommerce's product search also reads short descriptions and
     * descriptions, so "Trail" listed trailers, kayaks and snowshoes (filming triage W45).
     *
     * @param string $search
     * @param int    $limit
     * @return int[] product and variation ids, by name
     */
    public static function named( $search, $limit ) {
        global $wpdb;
        $search = trim( (string) $search );
        if ( '' === $search ) {
            return [];
        }
        $like = '%' . $wpdb->esc_like( $search ) . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a search box's live answer
        $ids = \Sibooking\Model\DbRead::checked( 'ItemSwap::named', $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT p.ID FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_sku' WHERE p.post_type IN ( 'product', 'product_variation' ) AND p.post_status IN ( 'publish', 'private' ) AND ( p.post_title LIKE %s OR m.meta_value LIKE %s ) ORDER BY p.post_title ASC, p.ID ASC LIMIT %d",
            $wpdb->posts,
            $wpdb->postmeta,
            $like,
            $like,
            max( 1, (int) $limit )
        ) ) );
        return array_map( 'intval', (array) $ids );
    }

    /**
     * Suggested products for a line, product id => reason: the other options of its
     * composite component, then products in the same category.
     *
     * @return array<int,string>
     */
    private function suggestions( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $out = [];
        $kit = KitLines::of( $order, $item );
        if ( $kit && $kit->isPart( $item ) ) {
            $label = $kit->optionsLabel( $item );
            foreach ( $kit->componentOptions( $item ) as $id ) {
                $out[ (int) $id ] = '' !== $label ? $label : __( 'Same component', 'sales-igniter-rentals-bookings-lite' );
            }
        }
        $slugs = wp_get_post_terms( $item->get_product_id(), 'product_cat', [ 'fields' => 'slugs' ] );
        if ( ! is_wp_error( $slugs ) && $slugs ) {
            $same = wc_get_products( [ 'status' => [ 'publish', 'private' ], 'limit' => self::LIMIT, 'return' => 'ids', 'category' => array_values( (array) $slugs ), 'orderby' => 'title', 'order' => 'ASC' ] );
            foreach ( (array) $same as $id ) {
                if ( ! isset( $out[ (int) $id ] ) ) {
                    $out[ (int) $id ] = __( 'Same category', 'sales-igniter-rentals-bookings-lite' );
                }
            }
        }
        return $out;
    }

    /**
     * Product ids to swap targets: a variable product becomes its variations (each is an
     * entry of its own); rentals only, never a composite, bundle or grouped product.
     *
     * @param int[] $ids
     * @return int[]
     */
    private function expand( array $ids ) {
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
        if ( ! $ids ) {
            return [];
        }
        update_meta_cache( 'post', $ids );
        $out = [];
        foreach ( $ids as $id ) {
            $product = wc_get_product( $id );
            if ( ! $product || ! sibooking_is_booking( $product ) || ! in_array( $product->get_status(), [ 'publish', 'private' ], true ) ) {
                continue;
            }
            if ( $product->is_type( 'variable' ) ) {
                foreach ( $product->get_children() as $child ) {
                    $out[] = (int) $child;
                }
                continue;
            }
            if ( $product->is_type( [ 'grouped', 'external' ] ) || KitTypes::isContainer( $product ) ) {
                continue;
            }
            $out[] = (int) $product->get_id();
        }
        return $out;
    }

    /**
     * One entry of the list: the product, its free units for the line's dates and why it is
     * suggested. Null for something that cannot be rented.
     *
     * @return array|null
     */
    public function entry( \WC_Order $order, \WC_Order_Item_Product $item, $targetId, $reason = '' ) {
        $target = wc_get_product( (int) $targetId );
        if ( ! $target || ! sibooking_is_booking( $target ) || $target->is_type( [ 'variable', 'grouped', 'external' ] ) || KitTypes::isContainer( $target ) ) {
            return null;
        }
        $avail = $this->availability( $order, $item, $target );
        $qty   = max( 1, (int) $item->get_quantity() );
        if ( null === $avail['stock'] ) {
            $label = __( 'Free (stock not counted)', 'sales-igniter-rentals-bookings-lite' );
        } elseif ( $avail['free'] < $qty ) {
            /* translators: 1: units free, 2: units in stock */
            $label = sprintf( __( 'Fully booked (%1$s of %2$s free)', 'sales-igniter-rentals-bookings-lite' ), number_format_i18n( max( 0, $avail['free'] ) ), number_format_i18n( $avail['stock'] ) );
        } else {
            /* translators: 1: units free, 2: units in stock */
            $label = sprintf( __( '%1$s of %2$s free', 'sales-igniter-rentals-bookings-lite' ), number_format_i18n( $avail['free'] ), number_format_i18n( $avail['stock'] ) );
        }
        return [
            'id'     => (int) $target->get_id(),
            'name'   => html_entity_decode( wp_strip_all_tags( $target->get_name() ), ENT_QUOTES, 'UTF-8' ),
            'sku'    => (string) $target->get_sku(),
            'free'   => $avail['free'],
            'stock'  => $avail['stock'],
            'needed' => $qty,
            'short'  => null !== $avail['stock'] && $avail['free'] < $qty,
            'part'   => null !== $avail['stock'] && $avail['free'] >= $qty && $avail['free'] < $avail['stock'],
            'label'  => $label,
            'reason' => (string) $reason,
        ];
    }

    /**
     * The new item's units for the line: its pool of stock, the window the line's rows would
     * hold with the new product's turnover, and the units free there with this line's own
     * bookings left out, read at the line's location (the `sibooking_order_line_begin` seam).
     *
     * @return array{pool:int,start:string,end:string,free:int,stock:int|null}
     */
    private function availability( \WC_Order $order, \WC_Order_Item_Product $item, \WC_Product $target ) {
        $pid   = $target->get_parent_id() ? (int) $target->get_parent_id() : (int) $target->get_id();
        $pool  = (int) StockPool::id( $target->get_id() );
        $from  = (string) $item->get_meta( 'sibooking-from' );
        $to    = (string) $item->get_meta( 'sibooking-to' );
        $own   = $this->ownBooking( $order, $item );
        /**
         * This action is documented in Includes/AdminOrderDates.php.
         *
         * @since 1.0.9
         */
        do_action( 'sibooking_order_line_begin', $item, $order );
        try {
            list( $sb, $eb ) = $this->window( $item, $pid, $from, $to );
            $stock = (int) $this->inventory->getMaxQty( $pool );
            // this line's own booking does not stand in its own way (another variation of the same pool)
            $rows      = $this->bookings->getReservationsForProduct( $pool, $sb, $eb, [], $own );
            $intervals = ( new InventoryArray() )->buildInventoryArrayFromReservations( $rows );
            $free      = (int) $this->inventory->getAvailableQuantity( $pool, $sb, $eb, [], $intervals );
        } finally {
            /**
             * This action is documented in Includes/AdminOrderDates.php.
             *
             * @since 1.0.9
             */
            do_action( 'sibooking_order_line_end', $item, $order );
        }
        return [
            'pool'  => $pool,
            'start' => $sb,
            'end'   => $eb,
            'free'  => $free,
            'stock' => $stock >= Inventory::UNLIMITED ? null : $stock,
        ];
    }

    /** The line's own booking id (its first row), 0 when it has none. */
    private function ownBooking( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $rows = $this->rows( $order, $item );
        return $rows ? (int) $rows[0]->booking_id : 0;
    }

    /** The buffered window a row of the line holds with product $pid's turnover. @return string[] */
    private function window( \WC_Order_Item_Product $item, $pid, $from, $to ) {
        /**
         * This filter is documented in Includes/Order.php.
         *
         * @since 1.0.9
         */
        $endForBuffer = apply_filters( 'sibooking_end_datetime_for_buffer', $to, $item );
        $stay = [ 'line' => $item, 'parent' => Order::kitParentId( $item ), 'nightly' => Order::lineNightly( $item ), 'returnDayFree' => Order::lineReturnDayFree( $item ) ];
        $sb   = $this->buffer->calculateBufferBeforeStartDate( $pid, $from, $stay );
        $eb   = $this->buffer->calculateBufferAfterEndDate( $pid, $endForBuffer, $stay + [ 'start' => $from ] );
        return [ (string) $sb, (string) $eb ];
    }

    /* ---------------------------------------------------------------- checking */

    /**
     * What swapping the line to $targetId means: the units free, a shortfall (with the
     * bookings in the way), the rental rules the new item breaks, the units out with the
     * customer, and the price for the same dates. Nothing is written.
     *
     * @return array|\WP_Error
     */
    public function check( \WC_Order $order, \WC_Order_Item_Product $item, $targetId ) {
        $can = self::swappable( $order, $item );
        if ( is_wp_error( $can ) ) {
            return $can;
        }
        $target = wc_get_product( (int) $targetId );
        if ( ! $target || ! sibooking_is_booking( $target ) || $target->is_type( [ 'variable', 'grouped', 'external' ] ) || KitTypes::isContainer( $target ) ) {
            return new \WP_Error( 'sibooking_swap_target', __( 'Pick a rental product or one of its variations to swap to.', 'sales-igniter-rentals-bookings-lite' ) );
        }
        $current = (int) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
        if ( (int) $target->get_id() === $current ) {
            return new \WP_Error( 'sibooking_swap_same', __( 'That is the item the line has now.', 'sales-igniter-rentals-bookings-lite' ) );
        }
        $line    = $this->line( $order, $item );
        $qty     = $line['quantity'];
        $pid     = $target->get_parent_id() ? (int) $target->get_parent_id() : (int) $target->get_id();
        $useTime = $this->editor->uses_time( $pid );
        $name    = html_entity_decode( wp_strip_all_tags( $target->get_name() ), ENT_QUOTES, 'UTF-8' );
        $avail   = $this->availability( $order, $item, $target );
        $short   = null;
        if ( null !== $avail['stock'] && $avail['free'] < $qty ) {
            $short = Overbooking::shortfall( $avail['pool'], $avail['start'], $avail['end'], $qty, max( 0, $avail['free'] ), [], $name, $useTime, $this->ownBooking( $order, $item ) );
        }
        // the rental rules of the new item (closed days, length), as the editor checks them
        $rules = [];
        foreach ( Availability::check( $pid, $line['from'], $line['to'], $qty, [
            'source'        => 'admin',
            'skip'          => [ Availability::TOO_EARLY, Availability::STOCK ],
            'nightly'       => Order::lineNightly( $item ),
            'returnDayFree' => Order::lineReturnDayFree( $item ),
            'line'          => $item,
        ] ) as $reason => $message ) {
            $rules[] = Availability::CLOSED === $reason ? __( 'The start or end date falls on a closed day', 'sales-igniter-rentals-bookings-lite' ) : $message;
        }
        $out = $line['out'];
        return [
            'ok'          => ! $short && ! $rules,
            'target'      => $this->entry( $order, $item, $target->get_id() ),
            'name'        => $name,
            'shortfall'   => $short,
            'rules'       => $rules,
            // staff may swap anyway (one confirm): a shortfall is an overbooking, only for those who
            // may overbook (MVP-13); a rule is noted
            'override'    => $short ? OverbookAccess::allowed() : (bool) $rules,
            'denied'      => $short && ! OverbookAccess::allowed() ? OverbookAccess::denied() : '',
            'out'         => $out,
            /* translators: 1: the item now on the line, 2: units out */
            'outText'     => $out ? sprintf( _n( '%1$s is out with the customer (%2$s unit).', '%1$s is out with the customer (%2$s units).', $out, 'sales-igniter-rentals-bookings-lite' ), $item->get_name(), number_format_i18n( $out ) ) : '',
            'canReturn'   => $out > 0 && self::canReturn(),
            /* translators: %s: the item now on the line */
            'returnLabel' => sprintf( __( 'Mark %s returned now and swap', 'sales-igniter-rentals-bookings-lite' ), $item->get_name() ),
            'price'       => $line['ownPrice'] ? $this->price( $order, $item, $target ) : null,
            'customer'    => $this->customerText( $item, $name, $line ),
        ];
    }

    /** The line's price for the new item and the same dates, or null when it cannot be worked out. */
    private function price( \WC_Order $order, \WC_Order_Item_Product $item, \WC_Product $target ) {
        $from  = (string) $item->get_meta( 'sibooking-from' );
        $to    = (string) $item->get_meta( 'sibooking-to' );
        $qty   = max( 1, (int) $item->get_quantity() );
        $id    = PricingSubject::of( $target->get_id() );
        // the dates the order screen prices a line for (a legacy pricing hook, see tools/hooks-baseline.txt)
        $dates = apply_filters( 'sibooking_adjustdates_beforeadminorder', [ 'start' => $from, 'end' => $to ], $item );
        $line  = PricingGuard::run( static function () use ( $id, $dates, $qty, $item ) {
            return ( new PriceCalculation() )->linePrice( $id, $dates['start'], $dates['end'], $qty, Guests::fromOrderItem( $item ), [ 'order_item' => $item ] );
        }, [ 'product_id' => (int) $id, 'start' => $from, 'end' => $to, 'path' => 'admin_item_swap' ] );
        if ( ! is_array( $line ) || ! isset( $line['total'] ) ) {
            return null;
        }
        $total = (float) $line['total'];
        $kit   = KitLines::of( $order, $item );
        if ( $kit && $kit->isPart( $item ) ) {
            // a part priced on its own: the package's discount comes off, as on the storefront
            $total *= 1 - $kit->discount( $item ) / 100;
        }
        // settled first: a discounted price can land a hair under a half cent (Model\Money)
        $total = round( Money::settle( $total ), wc_get_price_decimals() );
        $cur   = round( Money::settle( OrderLinePrice::asEntered( $item ) ), wc_get_price_decimals() );
        $args  = [ 'currency' => $order->get_currency() ];
        return [
            'total'           => $total,
            'total_html'      => wc_price( $total, $args ),
            'line_total'      => $cur,
            'line_total_html' => wc_price( $cur, $args ),
            'diff'            => round( Money::settle( $total - $cur ), wc_get_price_decimals() ),
            'diff_html'       => ( $total - $cur >= 0 ? '+' : '−' ) . wc_price( abs( $total - $cur ), $args ),
            'snapshot'        => \Sibooking\Model\Pricing\Unified::snapshotJson( $line ),
        ];
    }

    /** The customer note "Email the customer" sends. */
    private function customerText( \WC_Order_Item_Product $item, $newName, array $line ) {
        /* translators: 1: the item now on the line, 2: the dates, 3: the new item */
        return sprintf( __( 'Your rental of %1$s for %2$s is now %3$s.', 'sales-igniter-rentals-bookings-lite' ), $item->get_name(), $line['dates'], $newName );
    }

    /* ---------------------------------------------------------------- swapping */

    /**
     * Swap the line to $targetId. Nothing is written when the new item is short of stock or
     * breaks a rule and staff did not confirm it ($opts['override']), or when units are out
     * with the customer and staff did not ask to mark them returned ($opts['return']).
     *
     * @param array $opts {
     *     @type bool     $override swap although the stock cannot cover it, or a rule refuses it
     *     @type bool     $reprice  set the line total to the new item's price for the dates
     *     @type bool     $notify   add a customer note (WooCommerce emails it)
     *     @type bool     $return   mark the units out returned first
     *     @type int|null $user     who swaps (default the current user)
     * }
     * @return array|\WP_Error
     */
    public function swap( \WC_Order $order, \WC_Order_Item_Product $item, $targetId, array $opts = [] ) {
        $opts   = $opts + [ 'override' => false, 'reprice' => false, 'notify' => false, 'return' => false, 'user' => null ];
        $target = wc_get_product( (int) $targetId );
        $oldPool = (int) StockPool::forItem( $item );
        $locks   = Order::lockProducts( array_values( array_unique( array_filter( [ $oldPool, $target ? (int) StockPool::id( $target->get_id() ) : 0 ] ) ) ) );
        try {
            return $this->swapLocked( $order, $item, $target, $opts );
        } finally {
            Order::unlockProducts( $locks );
        }
    }

    /** swap(), with the products locked. */
    private function swapLocked( \WC_Order $order, \WC_Order_Item_Product $item, $target, array $opts ) {
        $check = $this->check( $order, $item, $target ? $target->get_id() : 0 );
        if ( is_wp_error( $check ) ) {
            return $check;
        }
        if ( ! $check['ok'] && ! empty( $opts['override'] ) && $check['shortfall'] && ! OverbookAccess::allowed( $opts['user'] ) ) {
            // an overbooking needs the capability (MVP-13): refused before anything is written,
            // units out included ("Mark <item> returned now and swap")
            return OverbookAccess::refuse( $check );
        }
        $overridden = ! $check['ok'] && ! empty( $opts['override'] );
        if ( ! $check['ok'] && ! $overridden ) {
            $message = $check['shortfall'] ? __( 'Not available: swapping will overbook.', 'sales-igniter-rentals-bookings-lite' ) : __( 'The rental rules refuse this item for these dates.', 'sales-igniter-rentals-bookings-lite' );
            return new \WP_Error( 'sibooking_swap_short', $message, $check );
        }
        $user    = $opts['user'] ? get_userdata( (int) $opts['user'] ) : wp_get_current_user();
        $uid     = $user && $user->exists() ? (int) $user->ID : 0;
        $who     = $uid ? $user->display_name : __( 'the system', 'sales-igniter-rentals-bookings-lite' );
        $oldName = $item->get_name();
        $newName = $check['name'];
        $line    = $this->line( $order, $item );

        // 1. units out with the customer come back first (the add-on that records returns)
        $returned = 0;
        if ( $check['out'] > 0 ) {
            if ( empty( $opts['return'] ) ) {
                return new \WP_Error( 'sibooking_swap_out', $check['outText'], $check );
            }
            /* translators: %s: the new item */
            $comment = sprintf( __( 'Returned for a swap to %s', 'sales-igniter-rentals-bookings-lite' ), $newName );
            foreach ( $this->rows( $order, $item ) as $row ) {
                $out = $this->rowOut( $row, $order, $item );
                if ( ! $out ) {
                    continue;
                }
                /**
                 * Mark the units of an order line that are out with the customer returned, before
                 * the line is swapped to another item (Model\ItemSwap, "Mark <item> returned now
                 * and swap"). Answer with the units recorded as returned; an add-on that records
                 * sends and returns does it with its own return flow (serials included). Nothing
                 * in this plugin listens: without one, a line with units out is not swapped.
                 *
                 * @since 1.0.16
                 *
                 * @param int                    $returned 0
                 * @param object                 $row      the booking row
                 * @param int                    $units    the units out on that row (`sibooking_swap_units_out`)
                 * @param string                 $comment  "Returned for a swap to <new item>"
                 * @param \WC_Order              $order
                 * @param \WC_Order_Item_Product $item
                 */
                $done = (int) apply_filters( 'sibooking_swap_return_units', 0, $row, $out, $comment, $order, $item );
                if ( $done < $out ) {
                    return new \WP_Error( 'sibooking_swap_return', __( 'The units out could not be marked returned: record the return first, then swap.', 'sales-igniter-rentals-bookings-lite' ), $check );
                }
                $returned += $done;
            }
        }

        // 2. the line: product, variation, name; its rules recorded first, so it keeps what was sold
        Order::lineNightly( $item );
        Order::lineReturnDayFree( $item );
        $oldProduct   = (int) $item->get_product_id();
        $oldVariation = (int) $item->get_variation_id();
        $this->clearVariationMeta( $item );
        $item->set_product( $target );
        if ( $target->is_type( 'variation' ) ) {
            $item->set_variation( $target->get_variation_attributes() );
        }

        // 3. price: kept, unless staff asked for the new item's price for the same dates
        $oldTotal = OrderLinePrice::asEntered( $item );
        $newTotal = $oldTotal;
        $repriced = ! empty( $opts['reprice'] ) && $check['price'] && abs( $check['price']['diff'] ) >= 0.005;
        if ( $repriced ) {
            $newTotal = (float) $check['price']['total'];
            OrderLinePrice::write( $item, $newTotal, true );
            if ( ! empty( $check['price']['snapshot'] ) ) {
                $item->update_meta_data( \Sibooking\Model\Pricing\Unified::SNAPSHOT_META, $check['price']['snapshot'] );
            } else {
                $item->delete_meta_data( \Sibooking\Model\Pricing\Unified::SNAPSHOT_META );
            }
        }
        $item->save();

        // 4. the booking rows, in place: booking ids and send / return history kept
        $bookingIds = $this->moveRows( $order, $item );

        // the order as stored now (it may hold an older copy of the line), its totals added up again
        $order = wc_get_order( $order->get_id() );
        if ( $repriced ) {
            $order->calculate_totals();
        }

        // 5. the record: a private note, the overbooking, the change log, the customer
        $useTime = $this->editor->uses_time( $item->get_product_id() );
        $note    = sprintf(
            /* translators: 1: old item, 2: new item, 3: dates, 4: quantity, 5: user */
            __( 'Rental item swapped from %1$s to %2$s for %3$s (× %4$s) by %5$s.', 'sales-igniter-rentals-bookings-lite' ),
            $oldName, $newName, $line['dates'], number_format_i18n( $line['quantity'] ), $who
        );
        if ( $returned ) {
            /* translators: 1: old item, 2: units */
            $note .= ' ' . sprintf( _n( '%1$s marked returned for the swap (%2$s unit).', '%1$s marked returned for the swap (%2$s units).', $returned, 'sales-igniter-rentals-bookings-lite' ), $oldName, number_format_i18n( $returned ) );
        }
        if ( $repriced ) {
            /* translators: 1: old total, 2: new total */
            $note .= ' ' . sprintf( __( 'Line total %1$s → %2$s.', 'sales-igniter-rentals-bookings-lite' ), wc_price( $oldTotal ), wc_price( $newTotal ) );
        } elseif ( $check['price'] && abs( $check['price']['diff'] ) >= 0.005 ) {
            /* translators: 1: current total, 2: the new item's price for the dates */
            $note .= ' ' . sprintf( __( 'Line total left at %1$s (the new item would be %2$s for these dates).', 'sales-igniter-rentals-bookings-lite' ), wc_price( $oldTotal ), wc_price( $check['price']['total'] ) );
        }
        $order->add_order_note( wp_strip_all_tags( html_entity_decode( $note, ENT_QUOTES, 'UTF-8' ) ), 0, (bool) $uid );
        if ( $overridden ) {
            Overbooking::recordRules( $order, $newName, $check['rules'], $uid );
            if ( $check['shortfall'] ) {
                Overbooking::record( $order, Overbooking::OVERRIDE, [ $check['shortfall'] ], $uid, (int) $item->get_id() );
            }
        }
        $entry = [
            'type'       => 'swap',
            'time'       => Clock::nowString( Clock::MYSQL, Clock::RECORD ),
            'user'       => $uid,
            'item'       => (int) $item->get_id(),
            'old'        => [ 'product' => $oldProduct, 'variation' => $oldVariation, 'name' => $oldName ],
            'new'        => [ 'product' => (int) $item->get_product_id(), 'variation' => (int) $item->get_variation_id(), 'name' => $newName ],
            'start'      => $line['from'],
            'end'        => $line['to'],
            'quantity'   => $line['quantity'],
            'repriced'   => $repriced,
            'old_total'  => round( $oldTotal, wc_get_price_decimals() ),
            'new_total'  => round( $newTotal, wc_get_price_decimals() ),
            'overbooked' => $overridden && ! empty( $check['shortfall'] ),
            'returned'   => $returned,
            'notified'   => ! empty( $opts['notify'] ),
        ];
        $order = wc_get_order( $order->get_id() );
        $log   = $order->get_meta( self::CHANGES_META );
        $log   = is_array( $log ) ? $log : [];
        $log[] = $entry;
        $order->update_meta_data( self::CHANGES_META, $log );
        $order->save();
        if ( ! empty( $opts['notify'] ) ) {
            $order->add_order_note( $check['customer'], 1, (bool) $uid );
        }

        /**
         * An order line was swapped to another item (Model\ItemSwap): the line's product and
         * variation changed in place, its booking rows moved with it, and the change was logged
         * in the order's `_sibooking_changes`. Contract amendments and add-ons listen.
         *
         * @since 1.0.16
         *
         * @param \WC_Order              $order
         * @param \WC_Order_Item_Product $item        the line, now on the new item
         * @param int                    $oldId       the old product (its variation when it was one)
         * @param int                    $newId       the new product (its variation when it is one)
         * @param array                  $context     the change log entry, plus `booking_ids`
         */
        do_action( 'sibooking_order_item_swapped', $order, $item, $oldVariation ? $oldVariation : $oldProduct, (int) $target->get_id(), $entry + [ 'booking_ids' => $bookingIds ] );

        return [
            'swapped'     => true,
            'overridden'  => $overridden,
            'overbooked'  => $entry['overbooked'],
            'returned'    => $returned,
            'repriced'    => $repriced,
            'line_total'  => $newTotal,
            'order_total' => (float) $order->get_total(),
            'booking_ids' => $bookingIds,
            'name'        => $newName,
            'summary'     => $this->editor->summary_html( $line['from'], $line['to'], $useTime, $item->get_product_id(), $item ),
        ];
    }

    /** The old variation's attributes off the line (its "Size: Large"), before the new item's go on. */
    private function clearVariationMeta( \WC_Order_Item_Product $item ) {
        $old = $item->get_variation_id() ? wc_get_product( $item->get_variation_id() ) : null;
        if ( ! $old instanceof \WC_Product_Variation ) {
            return;
        }
        foreach ( array_keys( $old->get_variation_attributes() ) as $key ) {
            $item->delete_meta_data( str_replace( 'attribute_', '', (string) $key ) );
        }
    }

    /**
     * The line's booking rows onto the new item, in place: product, variation and the turnover
     * worked out again for the new product. What was handed over stays the add-on's (it hears
     * `sibooking_order_item_swapped`). @return int[] the booking ids
     */
    private function moveRows( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $ids = [];
        foreach ( $this->rows( $order, $item ) as $row ) {
            list( $sb, $eb ) = $this->window( $item, (int) $item->get_product_id(), (string) $row->start_datetime, (string) $row->end_datetime );
            $changes = [
                'product_id'                 => (int) $item->get_product_id(),
                'variation_id'               => (int) $item->get_variation_id(),
                'item_id'                    => (int) $item->get_id(),
                'start_with_buffer_datetime' => $sb,
                'end_with_buffer_datetime'   => $eb,
            ];
            /**
             * This filter is documented in Includes/Order.php.
             *
             * @since 1.0.9
             */
            $changes = (array) apply_filters( 'sibooking_booking_row', $changes, $item, 'update' );
            $this->bookings->update( (int) $row->booking_id, $changes );
            /**
             * This action is documented in Includes/Order.php.
             *
             * @since 1.0.9
             */
            do_action( 'sibooking_booking_saved', (int) $row->booking_id, $item, 'update' );
            $ids[] = (int) $row->booking_id;
        }
        return $ids;
    }
}
