<?php

namespace Sibooking\Model;

/**
 * Which product a rental's settings and rates are read from (review findings PRC-11,
 * AVAIL-01, PRC-26).
 *
 * A variation carries no rental fields: the product field groups are attached to
 * products only, so its rental type, rates, rules, closed days, buffers and lengths are
 * its parent's. The cart, the quote and the admin order screen always priced a variation
 * by its parent, while the extension price, the variation calendar's settings and its
 * day prices read the variation's own (empty) fields -- an extension of a variation line
 * was free and the calendar printed "$0" on every day.
 *
 * This is the one place that decision lives. Stock is a separate question: a variation
 * may manage its own stock, so availability keeps asking Model\StockPool.
 *
 * No init(): InitLoader skips it.
 */
final class PricingSubject {

    /**
     * The id whose rental settings and rates apply: a variation's parent, else the id.
     *
     * @param int|string $productId a product or a variation
     * @return int 0 for an empty id
     */
    public static function of( $productId ) {
        $productId = (int) $productId;
        if ( $productId <= 0 ) {
            return 0;
        }
        $parent = (int) wp_get_post_parent_id( $productId );
        return $parent > 0 && 'product_variation' === get_post_type( $productId ) ? $parent : $productId;
    }

    /**
     * The subject of an order line: its product, never its variation.
     *
     * @param \WC_Order_Item_Product $item
     * @return int
     */
    public static function ofItem( $item ) {
        if ( ! $item instanceof \WC_Order_Item_Product ) {
            return 0;
        }
        $productId = (int) $item->get_product_id();
        return $productId > 0 ? self::of( $productId ) : self::of( $item->get_variation_id() );
    }
}
