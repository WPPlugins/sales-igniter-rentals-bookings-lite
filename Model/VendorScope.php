<?php

namespace Sibooking\Model;

/**
 * Whose rentals a report request may show (review finding SEC-02).
 *
 * The inventory report, the bookings calendar and the usage report are open to Dokan
 * vendors (`dokan_view_order`) as well as to shop staff. The vendor they were scoped to
 * came from the request: a vendor who left `vendorid` out saw every vendor's bookings,
 * customer names included; and the comparison with the order's `_dokan_vendor_id` meta
 * (a string) was `!==` against an int, so a correct `vendorid` matched nothing.
 *
 * Now staff may pick a vendor (or none: everybody); anyone else is always scoped to
 * themselves, whatever they post, and ids are compared as integers.
 */
final class VendorScope {

    /** A vendor id no product and no order has (a query author of -1 would mean "not author 1"). */
    const NOBODY = PHP_INT_MAX;

    /** @return bool shop staff, who may see every vendor */
    public static function isStaff() {
        return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
    }

    /**
     * The vendor a request is scoped to: null = every vendor (staff only).
     *
     * @param mixed $requested the posted vendorid
     * @return int|null
     */
    public static function forRequest( $requested ) {
        // staff pick; so does code running with no user (cron, WP-CLI, tests), which the
        // AJAX and admin-post handlers never are: they check the capability first
        if ( self::isStaff() || ! is_user_logged_in() ) {
            $id = absint( $requested );
            return $id ? $id : null;
        }
        $id = function_exists( 'dokan_get_current_user_id' ) ? (int) dokan_get_current_user_id() : (int) get_current_user_id();
        return $id > 0 ? $id : self::NOBODY;
    }

    /** @param \WC_Order|false|null $order */
    public static function owns( $order, $vendorId ) {
        if ( null === $vendorId ) {
            return true;
        }
        return $order instanceof \WC_Order && (int) $order->get_meta( '_dokan_vendor_id' ) === (int) $vendorId;
    }

    /**
     * A product-id filter narrowed to the vendor's own products (Dokan: the product's
     * author), for the grouped queries that cannot look at each order.
     *
     * @param int[]|null $productIds the request's own filter, null for none
     * @param int|null   $vendorId
     * @return int[]|null
     */
    public static function narrowProducts( $productIds, $vendorId ) {
        if ( null === $vendorId ) {
            return $productIds;
        }
        $own = ( $vendorId > 0 && self::NOBODY !== (int) $vendorId ) ? array_map( 'intval', get_posts( [
            'post_type'        => 'product',
            'post_status'      => 'any',
            'author'           => (int) $vendorId,
            'fields'           => 'ids',
            'posts_per_page'   => -1, // get_posts() already leaves other plugins' query filters out
        ] ) ) : [];
        $ids = $productIds ? array_values( array_intersect( array_map( 'intval', $productIds ), $own ) ) : $own;
        return $ids ? $ids : [ -1 ];
    }
}
