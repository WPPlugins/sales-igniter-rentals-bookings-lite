<?php

namespace Sibooking\Model;

/**
 * Kits of the `composite` product type (a composite product and its components): what this
 * plugin did for them before kit types could be registered, unchanged (Model\KitAdapter).
 *
 * No init(): InitLoader skips it.
 *
 * @since 1.0.17
 */
final class CompositeKitAdapter extends KitAdapter {

    /** @return string */
    public function id() {
        return KitLines::COMPOSITE;
    }

    /** @return string[] */
    public function types() {
        return [ 'composite' ];
    }

    /** @return array{child: string, key: string, priced: string, id: string} */
    public function childKeys() {
        return KitLines::KEYS[ KitLines::COMPOSITE ];
    }

    /**
     * @param array $cartItem
     * @return bool
     */
    public function isChildCartItem( array $cartItem ) {
        return function_exists( 'wc_cp_maybe_is_composited_cart_item' ) && (bool) wc_cp_maybe_is_composited_cart_item( $cartItem );
    }

    /**
     * A part with a component id, sold by a product that has components.
     *
     * @param \WC_Order_Item_Product $part
     * @param \WC_Product|null       $container
     * @return bool
     */
    public function handles( \WC_Order_Item_Product $part, $container ) {
        return '' !== (string) $part->get_meta( $this->childKeys()['id'], true ) && is_object( $container ) && is_callable( [ $container, 'get_component' ] );
    }

    /** @return bool|null */
    public function pricedIndividually( \WC_Order_Item_Product $part, $container ) {
        $component = $this->component( $part, $container );
        return $component && is_callable( [ $component, 'is_priced_individually' ] ) ? (bool) $component->is_priced_individually() : null;
    }

    /** @return float */
    public function discount( \WC_Order_Item_Product $part, $container ) {
        $component = $this->component( $part, $container );
        return $component && is_callable( [ $component, 'get_discount' ] ) ? (float) $component->get_discount() : 0.0;
    }

    /** @return int[] */
    public function options( \WC_Order_Item_Product $part, $container ) {
        $component = $this->component( $part, $container );
        if ( ! $component || ! is_callable( [ $component, 'get_options' ] ) ) {
            return [];
        }
        return array_values( array_unique( array_filter( array_map( 'intval', (array) $component->get_options() ) ) ) );
    }

    /**
     * Every component that is not optional, with its options and its minimum quantity.
     *
     * @since 1.0.35
     *
     * @param \WC_Product $container
     * @return array[]
     */
    public function requirements( $container ) {
        if ( ! is_object( $container ) || ! is_callable( [ $container, 'get_components' ] ) ) {
            return [];
        }
        $out = [];
        foreach ( (array) $container->get_components() as $component ) {
            if ( ! is_object( $component ) || ! is_callable( [ $component, 'get_options' ] ) ) {
                continue;
            }
            if ( is_callable( [ $component, 'is_optional' ] ) && $component->is_optional() ) {
                continue;
            }
            $options = array_values( array_unique( array_filter( array_map( 'intval', (array) $component->get_options() ) ) ) );
            if ( ! $options ) {
                continue;
            }
            $qty = is_callable( [ $component, 'get_quantity_min' ] ) ? (int) $component->get_quantity_min() : 1;
            $out[] = [ 'options' => $options, 'qty' => max( 1, $qty ), 'min' => max( 1, $qty ), 'pick' => 0 ];
        }
        return $out;
    }

    /** The component a part was sold as, from the live composite; null when it is gone. */
    private function component( \WC_Order_Item_Product $part, $container ) {
        if ( ! $this->handles( $part, $container ) ) {
            return null;
        }
        $component = $container->get_component( (string) $part->get_meta( $this->childKeys()['id'], true ) );
        return is_object( $component ) ? $component : null;
    }
}
