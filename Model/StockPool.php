<?php

namespace Sibooking\Model;

/**
 * Which booking rows share a pool of stock (review finding DATA-03, Q3 default).
 *
 * WooCommerce's own semantics, as `WC_Product_Variation::get_stock_managed_by_id()`
 * states them:
 * - a simple (or any non-variable) product is its own pool;
 * - a variation that manages its own stock is its own pool;
 * - a variation whose stock is managed by its parent ('parent') draws on the parent's
 *   pool, which every such variation of that parent shares;
 * - a variation with no stock management anywhere is its own, unlimited pool.
 *
 * Booking rows keep `product_id` = the product (a variation's parent, which is what
 * every writer has always stored) and carry the variation in `variation_id` (0 for a
 * simple product). Rows an older release or a REST client wrote with a variation id
 * in `product_id` are counted too.
 *
 * Before this, the order wrote rows under the parent, the variation calendar read
 * them under the variation (and found none: booked days showed as free), and a
 * variation managed by its parent had its stock read as unlimited.
 *
 * Capacity is "manages stock" per product, true or 'parent', and deliberately not
 * `managing_stock()`, which also asks WooCommerce's store-wide "Enable stock
 * management" option: a rental shop that switched that off still sets its stock per
 * product, and reading every product as unlimited would oversell all of them.
 *
 * No init(): InitLoader skips it.
 */
final class StockPool {

    /** Nothing a real row holds: pads an IN () list that must not be empty. */
    const NONE = -1;

    /**
     * The id whose stock a product or variation draws on.
     *
     * @param int $productId a product or variation id
     * @return int
     */
    public static function id( $productId ) {
        $productId = (int) $productId;
        $product   = $productId ? wc_get_product( $productId ) : false;
        if ( $product && $product->is_type( 'variation' ) ) {
            return (int) $product->get_stock_managed_by_id();
        }
        return $productId;
    }

    /**
     * The pool of an order line or a cart item.
     *
     * @param \WC_Order_Item_Product|array $item
     * @return int
     */
    public static function forItem( $item ) {
        if ( is_array( $item ) ) {
            $vid = (int) ( $item['variation_id'] ?? 0 );
            return self::id( $vid ? $vid : (int) ( $item['product_id'] ?? 0 ) );
        }
        if ( is_object( $item ) && is_callable( [ $item, 'get_variation_id' ] ) ) {
            $vid = (int) $item->get_variation_id();
            return self::id( $vid ? $vid : (int) $item->get_product_id() );
        }
        return 0;
    }

    /**
     * How many units a product's pool holds: its stock (the parent's stock for a variation
     * managed by its parent), or null when the stock is not managed (unlimited).
     *
     * @param \WC_Product $product
     * @return int|null
     */
    public static function capacity( $product ) {
        $managed = $product->get_manage_stock();
        if ( true === $managed || 'parent' === $managed || 'yes' === $managed ) {
            return $product->get_stock_quantity();
        }
        return null;
    }

    /**
     * What an availability read of $productId counts, as the SQL in
     * Bookings::getReservationsForProduct() takes it:
     *
     *   product_id IN ( ids )
     *   OR ( product_id = parent AND ( ( mode = 1 AND variation_id IN ( variations ) )
     *                               OR ( mode = 2 AND variation_id NOT IN ( exclude ) ) ) )
     *
     * mode 0 is a plain product: its own rows. mode 1 is a variation with its own pool.
     * mode 2 is a parent's pool: every row of the parent except those of variations with
     * their own pool. Every list holds at least NONE, so the SQL never sees an empty IN ().
     *
     * Without the `variation_id` column (the upgrade has not run yet), the parent's rows
     * all count for any of its variations: blocking too much for a minute, never selling
     * a unit twice.
     *
     * @param int  $productId  a product or variation id
     * @param bool $hasColumn  whether bookings.variation_id exists
     * @return array{ids: int[], parent: int, mode: int, variations: int[], exclude: int[]}
     */
    public static function scope( $productId, $hasColumn = true ) {
        $productId = (int) $productId;
        $plain     = [ 'ids' => [ $productId ], 'parent' => self::NONE, 'mode' => 0, 'variations' => [ self::NONE ], 'exclude' => [ self::NONE ] ]; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a key of this method's own return value, not a query argument
        $product   = $productId ? wc_get_product( $productId ) : false;
        if ( ! $product ) {
            return $plain;
        }
        if ( $product->is_type( 'variation' ) ) {
            $parentId = (int) $product->get_parent_id();
            $poolId   = (int) $product->get_stock_managed_by_id();
            if ( $poolId === $parentId ) {
                return self::parentScope( $parentId, $hasColumn );
            }
            if ( ! $hasColumn ) {
                return [ 'ids' => [ $productId, $parentId ], 'parent' => self::NONE, 'mode' => 0, 'variations' => [ self::NONE ], 'exclude' => [ self::NONE ] ]; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a key of this method's own return value, not a query argument
            }
            return [ 'ids' => [ $productId ], 'parent' => $parentId, 'mode' => 1, 'variations' => [ $productId ], 'exclude' => [ self::NONE ] ]; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a key of this method's own return value, not a query argument
        }
        if ( $product->is_type( 'variable' ) ) {
            return self::parentScope( $productId, $hasColumn );
        }
        return $plain;
    }

    /** @return array see scope() */
    private static function parentScope( $parentId, $hasColumn ) {
        $own    = [];
        $shared = [];
        foreach ( self::children( $parentId ) as $childId ) {
            if ( 'yes' === get_post_meta( $childId, '_manage_stock', true ) ) {
                $own[] = $childId;
            } else {
                $shared[] = $childId;
            }
        }
        if ( ! $hasColumn ) {
            return [ 'ids' => array_merge( [ $parentId ], $own, $shared ), 'parent' => self::NONE, 'mode' => 0, 'variations' => [ self::NONE ], 'exclude' => [ self::NONE ] ]; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a key of this method's own return value, not a query argument
        }
        return [
            'ids'        => array_merge( [ self::NONE ], $shared ), // rows written with a shared variation's id as product_id
            'parent'     => (int) $parentId,
            'mode'       => 2,
            'variations' => [ self::NONE ],
            'exclude'    => array_merge( [ self::NONE ], $own ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a key of this method's own return value, not a query argument
        ];
    }

    /** @return int[] every variation of a variable product, whatever its status */
    private static function children( $parentId ) {
        $ids = get_posts( [
            'post_type'      => 'product_variation',
            'post_parent'    => (int) $parentId,
            'post_status'    => 'any',
            'fields'         => 'ids',
            'posts_per_page' => -1,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'no_found_rows'  => true,
        ] );
        return array_map( 'intval', (array) $ids );
    }
}
