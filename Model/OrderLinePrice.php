<?php

namespace Sibooking\Model;

/**
 * Order lines written by this plugin and its add-ons, stored the way WooCommerce stores
 * them: excluding tax (review finding PRC-09).
 *
 * A rental is priced "as entered" -- with tax included when the shop enters its prices
 * with tax (WooCommerce > Settings > Tax > "Prices entered with tax"). WooCommerce keeps an
 * order line's subtotal and total EXCLUDING tax: `WC_Abstract_Order::add_product()`
 * converts with wc_get_price_excluding_tax() and `calculate_taxes()` adds the tax on top
 * of get_total(). The admin "Add item" price, the order-date editor's re-price, the Regular
 * add-on's extension lines and the Subscriptions add-on's trial renewals wrote the price
 * as entered, so on a tax-inclusive store those orders charged the tax a second time.
 *
 * exTax() is that conversion, and write() puts a rental price on a line. On a store that
 * enters prices without tax, or does not charge tax, nothing changes.
 *
 * No init(): InitLoader skips it.
 */
final class OrderLinePrice {

    /**
     * An as-entered amount for a whole line, excluding tax as WooCommerce stores it.
     *
     * @param \WC_Order_Item_Product|\WC_Product $line  the line, or the product it sells
     *                                                 (its tax class decides the rate)
     * @param float                              $amount the line's price as entered (all units)
     * @param \WC_Order|null                     $order
     * @return float
     */
    public static function exTax( $line, $amount, $order = null ) {
        $amount  = (float) $amount;
        $product = $line instanceof \WC_Order_Item_Product ? $line->get_product() : $line;
        if ( ! $product instanceof \WC_Product || ! self::pricesIncludeTax() ) {
            return $amount;
        }
        if ( ! $order && $line instanceof \WC_Order_Item_Product ) {
            $order = $line->get_order();
        }
        $args = [ 'qty' => 1, 'price' => $amount ];
        if ( $order instanceof \WC_Order ) {
            $args['order'] = $order;
        }
        return (float) wc_get_price_excluding_tax( $product, $args );
    }

    /**
     * What a line costs as entered, before coupons: the subtotal, plus its tax when the store
     * enters prices with tax. The order-date editor compares a new price with this; it
     * compared with get_total() (excluding tax and after coupons), so a tax-inclusive store
     * saw a "+tax" difference with the dates unchanged.
     *
     * @param \WC_Order_Item_Product $item
     * @return float
     */
    public static function asEntered( \WC_Order_Item_Product $item ) {
        $subtotal = (float) $item->get_subtotal();
        if ( self::pricesIncludeTax() ) {
            $subtotal += (float) $item->get_subtotal_tax();
        }
        return $subtotal;
    }

    /**
     * Put a rental price on a line: subtotal and total excluding tax.
     *
     * @param \WC_Order_Item_Product $item
     * @param float                  $amount       the line's price as entered (all units)
     * @param bool                   $keepDiscount keep the line's coupon discount: the new total
     *                               is the new subtotal less the same share the old total was
     *                               less than the old subtotal (the order-date editor's re-price
     *                               wrote total = subtotal and dropped the coupon)
     * @return float the subtotal written
     */
    public static function write( \WC_Order_Item_Product $item, $amount, $keepDiscount = false ) {
        $subtotal = self::exTax( $item, $amount );
        $total    = $subtotal;
        if ( $keepDiscount ) {
            $oldSubtotal = (float) $item->get_subtotal();
            $oldTotal    = (float) $item->get_total();
            if ( $oldSubtotal > 0 && $oldTotal >= 0 && $oldTotal < $oldSubtotal ) {
                $total = $subtotal * ( $oldTotal / $oldSubtotal );
            }
        }
        // unrounded, as WC_Abstract_Order::add_product() stores a line
        $item->set_subtotal( $subtotal );
        $item->set_total( $total );
        return $subtotal;
    }

    /** @return bool true when prices are entered with tax and the store charges tax */
    public static function pricesIncludeTax() {
        return function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() && wc_prices_include_tax();
    }
}
