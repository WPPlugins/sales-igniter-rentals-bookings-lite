<?php

namespace Sibooking\Model;

/**
 * Kits of the `bundle` product type (a bundle and its bundled items): what this plugin did for
 * them before kit types could be registered, unchanged (Model\KitAdapter).
 *
 * No init(): InitLoader skips it.
 *
 * @since 1.0.17
 */
final class BundleKitAdapter extends KitAdapter {

    /** @return string */
    public function id() {
        return KitLines::BUNDLE;
    }

    /** @return string[] */
    public function types() {
        return [ 'bundle' ];
    }

    /** @return array{child: string, key: string, priced: string, id: string} */
    public function childKeys() {
        return KitLines::KEYS[ KitLines::BUNDLE ];
    }

    /**
     * @param array $cartItem
     * @return bool
     */
    public function isChildCartItem( array $cartItem ) {
        return function_exists( 'wc_pb_maybe_is_bundled_cart_item' ) && (bool) wc_pb_maybe_is_bundled_cart_item( $cartItem );
    }

    /**
     * A part with a bundled item id, sold by a product that has bundled items.
     *
     * @param \WC_Order_Item_Product $part
     * @param \WC_Product|null       $container
     * @return bool
     */
    public function handles( \WC_Order_Item_Product $part, $container ) {
        return '' !== (string) $part->get_meta( $this->childKeys()['id'], true ) && is_object( $container ) && is_callable( [ $container, 'get_bundled_item' ] );
    }

    /** @return bool|null */
    public function pricedIndividually( \WC_Order_Item_Product $part, $container ) {
        $item = $this->bundledItem( $part, $container );
        return $item && is_callable( [ $item, 'is_priced_individually' ] ) ? (bool) $item->is_priced_individually() : null;
    }

    /** @return float */
    public function discount( \WC_Order_Item_Product $part, $container ) {
        $item = $this->bundledItem( $part, $container );
        return $item && is_callable( [ $item, 'get_discount' ] ) ? (float) $item->get_discount() : 0.0;
    }

    /**
     * This plugin's script for a bundle page's choices (bundle.js), while the plugin that adds
     * the type runs: handle => [ path below this plugin's folder, dependencies ].
     *
     * @return array<string, array{0: string, 1: string[]}>
     */
    public function scripts() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            include_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( ! is_plugin_active( 'woocommerce-product-bundles/woocommerce-product-bundles.php' ) ) {
            return [];
        }
        return [ 'sibookingBundle' => [ 'Assets/public/js/bundle.js', [ 'sibooking-ajaxq', 'wc-add-to-cart-bundle', 'sibooking-selection' ] ] ];
    }

    /**
     * Every bundled item that is not optional, with its minimum quantity (a bundled item is one
     * fixed product).
     *
     * @since 1.0.35
     *
     * @param \WC_Product $container
     * @return array[]
     */
    public function requirements( $container ) {
        if ( ! is_object( $container ) || ! is_callable( [ $container, 'get_bundled_items' ] ) ) {
            return [];
        }
        $out = [];
        foreach ( (array) $container->get_bundled_items() as $item ) {
            if ( ! is_object( $item ) || ! is_callable( [ $item, 'get_product_id' ] ) || ! (int) $item->get_product_id() ) {
                continue;
            }
            if ( is_callable( [ $item, 'is_optional' ] ) && $item->is_optional() ) {
                continue;
            }
            $qty   = is_callable( [ $item, 'get_quantity' ] ) ? (int) $item->get_quantity( 'min' ) : 1;
            $out[] = [ 'options' => [ (int) $item->get_product_id() ], 'qty' => max( 1, $qty ), 'min' => max( 1, $qty ), 'pick' => 0 ];
        }
        return $out;
    }

    /** The bundled item a part was sold as, from the live bundle; null when it is gone. */
    private function bundledItem( \WC_Order_Item_Product $part, $container ) {
        if ( ! $this->handles( $part, $container ) ) {
            return null;
        }
        $item = $container->get_bundled_item( (int) $part->get_meta( $this->childKeys()['id'], true ) );
        return is_object( $item ) ? $item : null;
    }
}
