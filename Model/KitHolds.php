<?php

namespace Sibooking\Model;

/**
 * What the rows booked on a kit's container itself hold of its parts.
 *
 * A checkout writes no row for a kit's container (a bundle, a composite): each rentable part has
 * its own line and its own row, and the parts' stock is what the kit's availability reads. Other
 * paths write a row on the container alone: Rentals > Bookings > Add, the REST bookings API, an
 * AI app's staff tools, an iCal import into the product, the importers, a subscription's queue, an
 * order written while no plugin said the product was a kit. Such a row used to hold nothing of the
 * parts, so the rooms or kayaks it stands for stayed free for anyone else.
 *
 * This class reads those rows as holds on the parts, whenever a part's availability is read
 * (Model\Bookings::getReservationsForProduct(), the one read the calendars, add-to-cart, the cart
 * and checkout checks, the order editor and the REST checks share): each live row of a container
 * counts, for every fixed part the kit needs (Model\KitAdapter::requirements()), as that many units
 * of the part, with the part's own turnover. Nothing is written, so a store that already has such
 * rows is protected the moment it updates, and a row that goes (deleted, released, moved) frees the
 * parts the same way.
 *
 * Counted once: a row on a container line whose parts have rows of their own (an order that was
 * booked line by line) is left out for the parts that have them, line by line, so a kit never holds
 * a part twice. A choice (a part with several options) is held on the kit's default pick when it
 * names one, and not at all when the kit cannot say which option was meant.
 *
 * No init(): InitLoader skips it.
 *
 * @since 1.0.35
 */
final class KitHolds {

    /**
     * Days either side of an availability window that a container's row is still read for: a part's
     * own turnover can reach this far beyond the container's stored dates.
     */
    const SLACK_DAYS = 90;

    /** @var int[]|null product ids of the kit containers, for this request */
    private static $containers = null;

    /** @var array<int, array[]> container id => its requirements, for this request */
    private static $requirements = [];

    /** @var int[]|null containers that have a live row, for this request */
    private static $active = null;

    /** @var array<int, array<int, array[]>>|null pool of stock => container id => the needs that fall on it */
    private static $byPool = null;

    /**
     * What a request reads from the bookings table (container rows by window, an order's rows, mirror sums) is kept in
     * this request-only cache group, under a key that starts with the epoch: clear() moves the epoch on, so what
     * was read before a booking write is never served after it.
     */
    const GROUP = 'sibooking_kit_holds';

    /** @var int */
    private static $epoch = 0;

    /** @var bool */
    private static $grouped = false;

    /** @var array<string, string[]> the cache keys written this epoch, per kind, oldest first */
    private static $written = [ 'rows' => [], 'small' => [] ];

    /** Windows kept per request (each holds every live container's rows), and the smaller entries kept. */
    const KEEP_WINDOWS = 4;
    const KEEP_SMALL   = 200;

    /** Remember a key just written to the cache group and drop the oldest of its kind past the limit. */
    private static function track( $kind, $key ) {
        self::$written[ $kind ][] = $key;
        $cap = 'rows' === $kind ? self::KEEP_WINDOWS : self::KEEP_SMALL;
        while ( count( self::$written[ $kind ] ) > $cap ) {
            wp_cache_delete( array_shift( self::$written[ $kind ] ), self::GROUP );
        }
    }

    private static function key( $name ) {
        return self::$epoch . '|' . $name;
    }

    /** @var int|null the inventory generation (Model\ResponseCache) the above were learnt at */
    private static $generation = null;

    /** Forget what this request learnt about the kits (a test, or a product that changed type). */
    public static function reset() {
        self::clear();
        delete_option( self::OPTION );
    }

    private static function clear() {
        self::$containers   = null;
        self::$requirements = [];
        self::$active       = null;
        self::$byPool       = null;
        self::$generation   = null;
        foreach ( self::$written as $keys ) {
            foreach ( $keys as $key ) {
                wp_cache_delete( $key, self::GROUP );
            }
        }
        self::$written = [ 'rows' => [], 'small' => [] ];
        ++self::$epoch;
    }

    /**
     * Forget what was learnt when a booking was written, a product saved or the stock changed since
     * (every one of them moves the inventory generation), so a row added in this request counts at once.
     */
    private static function fresh() {
        if ( ! self::$grouped ) {
            self::$grouped = true;
            wp_cache_add_non_persistent_groups( self::GROUP );
        }
        $generation = ResponseCache::generation( 'inventory' );
        if ( null !== self::$generation && self::$generation !== $generation ) {
            self::clear();
        }
        self::$generation = $generation;
    }

    /**
     * The kit containers that have a live row. Only their requirements are ever loaded: a store with
     * hundreds of bundles and bookings on a few of them pays for those few, not for every bundle on
     * every availability read.
     *
     * @return int[]
     */
    private static function activeContainers() {
        self::load();
        return self::$active;
    }

    /** Option holding the container ids and the ones with live rows, valid for one inventory generation. */
    const OPTION = 'sibooking_kit_containers';

    /**
     * Learn which products are kit containers and which of them have a live row. Both are kept in an
     * autoloaded option for as long as the inventory generation stands (every booking write, product
     * save and stock change moves it), so a read costs no query at all on a store with no bundles or with
     * none booked, and one rebuild after a change on a store that has them.
     */
    private static function load() {
        self::fresh();
        if ( null !== self::$containers && null !== self::$active ) {
            return;
        }
        $saved = get_option( self::OPTION );
        if ( is_array( $saved ) && isset( $saved['g'], $saved['c'], $saved['a'] ) && (int) $saved['g'] === (int) self::$generation ) {
            self::$containers = array_map( 'intval', (array) $saved['c'] );
            self::$active     = array_map( 'intval', (array) $saved['a'] );
            return;
        }
        global $wpdb;
        $types = [];
        foreach ( KitTypes::adapters() as $adapter ) {
            $types = array_merge( $types, (array) $adapter->types() );
        }
        $types = array_values( array_unique( array_filter( array_map( 'strval', $types ) ) ) );
        $ids   = [];
        if ( $types ) {
            // Plain SQL, not a product query: this runs inside availability reads, which the catalogue filter makes
            // from pre_get_posts, and a WP_Query started there fires pre_get_posts again.
            $ids = wp_cache_get( self::key( 'ids' ), self::GROUP );
            if ( ! is_array( $ids ) ) {
                $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
                    'SELECT DISTINCT p.ID FROM %i p
                      JOIN %i tr ON tr.object_id = p.ID
                      JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = \'product_type\'
                      JOIN %i t ON t.term_id = tt.term_id
                     WHERE p.post_type = \'product\' AND p.post_status IN ( \'publish\', \'private\', \'draft\', \'pending\', \'future\' )
                       AND t.slug IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')',
                    array_merge( [ $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms ], $types )
                ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- core tables, once per inventory generation
                wp_cache_set( self::key( 'ids' ), $ids, self::GROUP );
            }
        }
        $active = [];
        if ( $ids ) {
            $active = wp_cache_get( self::key( 'active' ), self::GROUP );
            if ( ! is_array( $active ) ) {
                $active = array_map( 'intval', (array) DbRead::checked( 'KitHolds::active', $wpdb->get_col( $wpdb->prepare(
                    'SELECT DISTINCT product_id FROM %i
                     WHERE product_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')
                       AND is_booked = 1 AND delete_status = 0 AND quantity > 0',
                    array_merge( [ $wpdb->prefix . 'sibooking_bookings' ], $ids )
                ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- our own table, once per inventory generation
                wp_cache_set( self::key( 'active' ), $active, self::GROUP );
            }
        }
        self::$containers = $ids;
        self::$active     = $active;
        update_option( self::OPTION, [ 'g' => (int) self::$generation, 'c' => $ids, 'a' => $active ], true );
    }

    /**
     * What the live containers' needs put on each pool of stock: pool => container id => needs.
     *
     * @return array<int, array<int, array[]>>
     */
    private static function needsByPool() {
        self::fresh();
        if ( null === self::$byPool ) {
            self::$byPool = [];
            foreach ( self::activeContainers() as $containerId ) {
                foreach ( self::requirements( $containerId ) as $need ) {
                    $options = count( $need['options'] ) > 1 ? ( $need['pick'] ? [ $need['pick'] ] : [] ) : $need['options'];
                    foreach ( $options as $option ) {
                        self::$byPool[ StockPool::id( $option ) ][ $containerId ][] = $need;
                    }
                }
            }
        }
        return self::$byPool;
    }

    /**
     * What one kit of a container product needs (Model\KitAdapter::requirements()), cleaned: each
     * entry has options (product ids), qty (units a kit takes when nobody chose more, at least 1), min
     * (the fewest units a kit can take of it, qty or less) and pick (an option or 0).
     *
     * @param \WC_Product|int|null $product
     * @return array[]
     */
    public static function requirements( $product ) {
        $product = is_numeric( $product ) ? wc_get_product( (int) $product ) : $product;
        if ( ! $product instanceof \WC_Product ) {
            return [];
        }
        $id = (int) $product->get_id();
        if ( isset( self::$requirements[ $id ] ) ) {
            return self::$requirements[ $id ];
        }
        $out = self::expand( self::ownRequirements( $product ), [ $id ], 1 );
        self::$requirements[ $id ] = $out;
        return $out;
    }

    /** How many kits inside kits are followed (the date search follows the same depth). */
    const NESTING = 3;

    /**
     * A need whose only option is itself a kit (a bundle that has a bundle as an item) is replaced by what
     * that kit needs, times the units of it: the inner kit's parts are what the rows hold. A kit already on
     * the way down (a bundle that contains itself through another) or one nested deeper than NESTING is left
     * as it is, a need on the kit's own pool, so a loop ends and nothing is counted twice.
     *
     * @param array[] $needs  cleaned needs (ownRequirements())
     * @param int[]   $stack  the kits on the way down
     * @param int     $depth
     * @return array[]
     */
    private static function expand( array $needs, array $stack, $depth ) {
        $out = [];
        foreach ( $needs as $need ) {
            $inner = 1 === count( $need['options'] ) ? (int) $need['options'][0] : 0;
            $kit   = $inner ? wc_get_product( $inner ) : null;
            if ( ! $kit || $depth >= self::NESTING || in_array( $inner, $stack, true ) || ! KitTypes::isContainer( $kit ) ) {
                $out[] = $need;
                continue;
            }
            $below = self::expand( self::ownRequirements( $kit ), array_merge( $stack, [ $inner ] ), $depth + 1 );
            if ( ! $below ) {
                $out[] = $need; // a kit that says nothing of its parts stays a need on itself
                continue;
            }
            foreach ( $below as $part ) {
                $part['qty'] *= (int) $need['qty'];
                $part['min']  = max( 1, (int) $part['min'] * (int) $need['min'] );
                $out[]        = $part;
            }
        }
        return $out;
    }

    /** One kit's own needs, cleaned (no kit inside it followed). @return array[] */
    private static function ownRequirements( \WC_Product $product ) {
        $adapter = KitTypes::forProduct( $product );
        $out     = [];
        if ( $adapter ) {
            foreach ( (array) $adapter->requirements( $product ) as $need ) {
                $options = is_array( $need ) && ! empty( $need['options'] ) ? array_values( array_unique( array_filter( array_map( 'intval', (array) $need['options'] ) ) ) ) : [];
                if ( ! $options ) {
                    continue;
                }
                $pick  = (int) ( $need['pick'] ?? 0 );
                $qty   = max( 1, (int) ( $need['qty'] ?? 1 ) );
                $out[] = [
                    'options' => $options,
                    'qty'     => $qty,
                    'min'     => isset( $need['min'] ) ? min( $qty, max( 1, (int) $need['min'] ) ) : $qty,
                    'pick'    => in_array( $pick, $options, true ) ? $pick : 0,
                ];
            }
        }
        return $out;
    }

    /**
     * The products that are kit containers (of any registered kind), whatever their status.
     *
     * @return int[]
     */
    public static function containerIds() {
        self::load();
        return self::$containers;
    }

    /**
     * The reservations rows on kit containers make of one part's stock: [ 's', 'e', 'q', 't', 'b' ]
     * rows like Bookings::getReservationsForProduct()'s own, `b` the container's booking id.
     *
     * @param int         $productId        the pool of stock the read is for
     * @param string|null $start            window start (Y-m-d H:i:s), with $end
     * @param string|null $end
     * @param int[]       $excludeOrderIds  orders whose rows the read leaves out
     * @param int         $excludeBookingId
     * @param bool        $withoutBuffers   the rows' own dates, not widened by the part's turnover
     * @return array[]
     */
    public static function reservationsFor( $productId, $start = null, $end = null, array $excludeOrderIds = [], $excludeBookingId = 0, $withoutBuffers = false ) {
        $byPool = self::needsByPool();
        if ( ! $byPool ) {
            return []; // no kit has a live row: nothing is held, nothing was loaded
        }
        // a variation drawing on its parent's stock reads the parent's holds
        $pool = isset( $byPool[ (int) $productId ] ) ? (int) $productId : StockPool::id( (int) $productId );
        $held = []; // container id => requirements that fall on this pool
        foreach ( (array) ( $byPool[ $pool ] ?? [] ) as $containerId => $needs ) {
            if ( (int) $containerId !== (int) $productId ) {
                $held[ (int) $containerId ] = $needs;
            }
        }
        if ( ! $held ) {
            return [];
        }
        $from = null === $start ? null : SqlDate::value( (string) $start );
        $to   = null === $end ? null : SqlDate::value( (string) $end );
        $win  = ( null !== $from && null !== $to ) ? 1 : 0;
        $rows = self::containerRows( array_keys( $held ), $win ? $from : null, $win ? $to : null );
        $out    = [];
        $buffer = new Buffer();
        $budget = []; // hand-made mirrors on the parts, used up as kit rows claim them
        foreach ( $rows as $row ) {
            if ( (int) $row->booking_id === (int) $excludeBookingId || in_array( (int) $row->order_id, $excludeOrderIds, true ) ) {
                continue;
            }
            foreach ( $held[ (int) $row->product_id ] as $need ) {
                // the window first: the order and mirror lookups below cost queries, and the SQL
                // reads SLACK_DAYS either side of the window
                list( $s, $e ) = self::window( $row, (int) $productId, $withoutBuffers, $buffer );
                if ( $win && ! ( $s < $to && $e > $from ) ) {
                    continue;
                }
                if ( empty( $row->held_late ) && self::coveredByLines( $row, $need, $budget ) ) {
                    continue;
                }
                $out[] = [ 's' => $s, 'e' => $e, 'q' => (int) $row->quantity * (int) $need['qty'], 't' => 'o', 'b' => (int) $row->booking_id ];
            }
        }
        return $out;
    }

    /**
     * The pools of stock to lock around a write of a row on this product: the product's own, and (for a kit)
     * every pool one of its needs can be filled from, so a hand-made row on a bundle and a checkout of one of
     * its parts cannot both take the last unit. The caller locks them in id order (Includes\\Order::lockProducts()),
     * the order a checkout takes its own, so two writers never wait on each other.
     *
     * @param int $productId
     * @return int[]
     */
    public static function lockPools( $productId ) {
        $ids = [ (int) $productId ];
        foreach ( self::requirements( (int) $productId ) as $need ) {
            foreach ( $need['options'] as $option ) {
                $ids[] = (int) StockPool::id( $option );
            }
        }
        return array_values( array_unique( array_filter( $ids ) ) );
    }

    /**
     * The pools of stock that rows on kit containers hold inside a window, for a search that lists what
     * is free before it reads each product's rows (a part with no row of its own is still out).
     *
     * @param string $start window start (Y-m-d H:i:s)
     * @param string $end   window end
     * @return int[] product ids (pools)
     */
    public static function heldProductIds( $start, $end ) {
        $held = []; // container id => pools it holds
        foreach ( self::needsByPool() as $pool => $containers ) {
            foreach ( array_keys( $containers ) as $containerId ) {
                $held[ (int) $containerId ][ (int) $pool ] = true;
            }
        }
        if ( ! $held ) {
            return [];
        }
        $out = [];
        foreach ( self::containerRows( array_keys( $held ), SqlDate::value( (string) $start ), SqlDate::value( (string) $end ) ) as $row ) {
            $out += (array) $held[ (int) $row->product_id ];
        }
        return array_keys( $out );
    }

    /**
     * The live rows of these container products that touch a window (widened by SLACK_DAYS), or all of
     * them without one.
     *
     * @param int[]       $ids
     * @param string|null $from
     * @param string|null $to
     * @return object[]
     */
    private static function containerRows( array $ids, $from, $to ) {
        global $wpdb;
        self::fresh();
        $win  = ( null !== $from && null !== $to ) ? 1 : 0;
        $memo = self::key( 'rows|' . (string) $from . '|' . (string) $to );
        $rows = wp_cache_get( $memo, self::GROUP );
        if ( ! is_array( $rows ) ) {
            // every live container's rows for the window at once: a page that reads many products asks once
            $active = self::activeContainers();
            $lo     = $win ? gmdate( 'Y-m-d H:i:s', strtotime( $from ) - self::SLACK_DAYS * DAY_IN_SECONDS ) : SqlDate::OFF;
            $hi     = $win ? gmdate( 'Y-m-d H:i:s', strtotime( $to ) + self::SLACK_DAYS * DAY_IN_SECONDS ) : SqlDate::OFF;
            $rows   = $active ? (array) DbRead::checked( 'KitHolds::rows', $wpdb->get_results( $wpdb->prepare(
                'SELECT booking_id, order_id, item_id, product_id, quantity, start_datetime, end_datetime, start_with_buffer_datetime, end_with_buffer_datetime FROM %i
                        WHERE product_id IN (' . implode( ',', array_fill( 0, count( $active ), '%d' ) ) . ')
                          AND is_booked = 1 AND delete_status = 0 AND quantity > 0
                          AND ( %d = 0 OR ( start_with_buffer_datetime < %s AND end_with_buffer_datetime > %s ) )
                        ORDER BY start_with_buffer_datetime ASC',
                array_merge( [ $wpdb->prefix . 'sibooking_bookings' ], $active, [ $win, $hi, $lo ] )
            ) ) ) : []; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- our own table, once per window and request
            /**
             * More rows held on kit containers than the table says, for an add-on whose rentals hold their units
             * past the booked end (a bundle sent as one unit and not back). Each row is an object with the columns
             * above; a row with `held_late` set holds its parts whatever lines of them the order has. Nothing in
             * this plugin listens.
             *
             * @since 1.0.35
             *
             * @param object[]    $rows the live rows of the containers
             * @param int[]       $ids  the container products read
             * @param string|null $from window start, or null for none
             * @param string|null $to   window end, or null for none
             */
            $more = apply_filters( 'sibooking_kit_container_rows', $rows, $active, $from, $to );
            if ( is_array( $more ) ) {
                $rows = $more;
            }
            wp_cache_set( $memo, $rows, self::GROUP );
            self::track( 'rows', $memo );
        }
        $want = array_flip( array_map( 'intval', $ids ) );
        return array_values( array_filter( $rows, static function ( $row ) use ( $want ) {
            return isset( $want[ (int) $row->product_id ] );
        } ) );
    }

    /**
     * How many kits of a container are free for a window: the fewest, over what one kit needs, of the
     * units the part has free divided by what a kit takes of it (a choice adds up what each of its
     * options has free). null when the product is no kit, or says nothing of its parts.
     *
     * @param int|\WC_Product $container
     * @param string          $start
     * @param string          $end
     * @param int[]           $excludeOrderIds  orders whose rows are left out
     * @param int             $excludeBookingId a booking left out (the one being edited)
     * @return int|null
     */
    public static function freeKits( $container, $start, $end, array $excludeOrderIds = [], $excludeBookingId = 0 ) {
        $needs = self::requirements( $container );
        if ( ! $needs ) {
            return null;
        }
        $inventory = new Inventory();
        $bookings  = new Bookings();
        $arrays    = new InventoryArray();
        $least     = null;
        foreach ( $needs as $need ) {
            $kits = 0;
            foreach ( $need['options'] as $option ) {
                $pool = StockPool::id( $option );
                $rows = $bookings->getReservationsForProduct( $pool, $start, $end, $excludeOrderIds, (int) $excludeBookingId );
                $free = (int) $inventory->getMaxQty( $pool ) - (int) $inventory->getBookedQty( $pool, $start, $end, [], $arrays->buildInventoryArrayFromReservations( $rows ) );
                $kits += max( 0, intdiv( $free, (int) $need['qty'] ) );
            }
            $least = null === $least ? $kits : min( $least, $kits );
        }
        return $least;
    }

    /**
     * Whether the lines of the row's own order already hold what the requirement needs, so the
     * container's row would hold it twice: the order's parts of THAT container line when the line is
     * a kit with parts, else (no line to look at) any live row of the order on one of the options.
     */
    private static function coveredByLines( $row, array $need, array &$budget = [] ) {
        $orderId = (int) $row->order_id;
        $pools = [];
        foreach ( $need['options'] as $option ) {
            $pools[ StockPool::id( $option ) ] = true;
        }
        if ( $orderId <= 0 ) {
            return self::coveredByMirrors( $row, $need, array_keys( $pools ), $budget );
        }
        $partIds = null;
        $order   = wc_get_order( $orderId );
        $line    = $order && (int) $row->item_id > 0 ? $order->get_item( (int) $row->item_id ) : null;
        if ( $order && $line instanceof \WC_Order_Item_Product ) {
            $kit = KitLines::of( $order, $line );
            if ( ! $kit ) {
                return false; // the container's line has no part lines: nothing else holds its parts
            }
            $partIds = array_map( static function ( $part ) {
                return (int) $part->get_id();
            }, $kit->parts );
        }
        // any row of the order, released ones too: a part that came back early (or whose line was removed)
        // has its own row, so the kit's row must not start holding it again
        foreach ( self::orderRows( $orderId ) as $other ) {
            if ( (int) $other->booking_id === (int) $row->booking_id ) {
                continue;
            }
            $pool = StockPool::id( (int) $other->variation_id ? (int) $other->variation_id : (int) $other->product_id );
            if ( ! isset( $pools[ $pool ] ) ) {
                continue;
            }
            if ( null === $partIds || in_array( (int) $other->item_id, $partIds, true ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every row of an order, live or released (one query per order and request).
     *
     * @param int $orderId
     * @return object[]
     */
    private static function orderRows( $orderId ) {
        global $wpdb;
        self::fresh();
        $memo = self::key( 'order|' . (int) $orderId );
        $rows = wp_cache_get( $memo, self::GROUP );
        if ( ! is_array( $rows ) ) {
            $rows = (array) DbRead::checked( 'KitHolds::orderRows', $wpdb->get_results( $wpdb->prepare( 'SELECT booking_id, item_id, product_id, variation_id FROM %i WHERE order_id = %d', $wpdb->prefix . 'sibooking_bookings', (int) $orderId ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- our own table, once per order and request
            wp_cache_set( $memo, $rows, self::GROUP );
            self::track( 'small', $memo );
        }
        return $rows;
    }

    /**
     * A row with no order (a hand-made calendar entry) is covered when the part's own hand-made rows
     * (no order) already block the very same window for at least what the kit needs: staff often
     * mirror a kit entry on its parts by hand, and that must not count twice. A mirror that is moved
     * or changed no longer matches, so the kit's hold applies again.
     *
     * @param object $row
     * @param array  $need
     * @param int[]  $pools
     */
    private static function coveredByMirrors( $row, array $need, array $pools, array &$budget ) {
        global $wpdb;
        $ids = array_map( 'intval', $pools );
        if ( ! $ids ) {
            return false;
        }
        // one mirror covers one kit row: two kit rows for the same time need two mirrors, and a
        // mirror claimed by one kit row is not left for the next (it would hide a real second booking)
        $key = implode( ',', $ids ) . '|' . $row->start_datetime . '|' . $row->end_datetime;
        if ( ! isset( $budget[ $key ] ) ) {
            $sum = wp_cache_get( self::key( 'sum|' . $key ), self::GROUP );
            if ( false === $sum ) {
                $sum = (int) $wpdb->get_var( $wpdb->prepare(
                    'SELECT COALESCE( SUM( quantity ), 0 ) FROM %i
                     WHERE product_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')
                       AND ( order_id IS NULL OR order_id = 0 )
                       AND is_booked = 1 AND delete_status = 0 AND quantity > 0
                       AND start_datetime = %s AND end_datetime = %s',
                    array_merge( [ $wpdb->prefix . 'sibooking_bookings' ], $ids, [ (string) $row->start_datetime, (string) $row->end_datetime ] )
                ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- our own table, once per window and request
                wp_cache_set( self::key( 'sum|' . $key ), $sum, self::GROUP );
                self::track( 'small', self::key( 'sum|' . $key ) );
            }
            $budget[ $key ] = $sum;
        }
        $needed = (int) $row->quantity * (int) $need['qty'];
        if ( $budget[ $key ] >= $needed ) {
            $budget[ $key ] -= $needed;
            return true;
        }
        return false;
    }

    /** The window the row holds of the part: its own dates widened by the part's turnover. */
    private static function window( $row, $productId, $withoutBuffers, Buffer $buffer ) {
        $start = (string) ( $row->start_datetime ? $row->start_datetime : $row->start_with_buffer_datetime );
        $end   = (string) ( $row->end_datetime ? $row->end_datetime : $row->end_with_buffer_datetime );
        if ( $withoutBuffers ) {
            return [ $start, $end ];
        }
        try {
            $s = (string) $buffer->calculateBufferBeforeStartDate( $productId, $start );
            $e = (string) $buffer->calculateBufferAfterEndDate( $productId, $end, [ 'start' => $start ] );
            if ( '' !== $s && '' !== $e ) {
                return [ $s, $e ];
            }
        } catch ( \Throwable $t ) {
            Log::warning( 'A kit row\'s turnover could not be worked out; the row\'s own window counts', [ 'product' => (int) $productId, 'error' => $t->getMessage() ] );
        }
        return [ (string) $row->start_with_buffer_datetime, (string) $row->end_with_buffer_datetime ];
    }
}
