<?php

namespace Sibooking\Model;

/**
 * The kinds of kit the rental code knows (Model\KitAdapter): this plugin's two for the
 * composite and bundle product types, then whatever a plugin adds on `sibooking_kit_adapters`.
 * Every place that used to ask for those product types or their order meta asks here.
 *
 * No init(): InitLoader skips it.
 *
 * @since 1.0.17
 */
final class KitTypes {

    /** @var KitAdapter[]|null this plugin's own adapters */
    private static $own = null;

    /**
     * Every registered kit adapter, this plugin's own first, one per id (the first wins).
     *
     * @return KitAdapter[] id => adapter
     */
    public static function adapters() {
        if ( null === self::$own ) {
            self::$own = [ new CompositeKitAdapter(), new BundleKitAdapter() ];
        }
        /**
         * The kinds of kit (products sold as a container line plus the lines of their parts, rented
         * on one set of dates) the rental code knows: the calendar of the kit's chosen parts, one
         * date editor for the whole kit on the order screen, the parts' bookings, item swap.
         * Add an instance of a class extending `Sibooking\Model\KitAdapter` for a product type
         * of your own. An entry that is not a KitAdapter, or whose id() is already taken, is left
         * out.
         *
         * @since 1.0.17
         *
         * @param \Sibooking\Model\KitAdapter[] $adapters this plugin's adapters (composite, bundle)
         */
        $list = apply_filters( 'sibooking_kit_adapters', self::$own );
        $out  = [];
        foreach ( is_array( $list ) ? $list : self::$own as $adapter ) {
            if ( $adapter instanceof KitAdapter ) {
                $id = (string) $adapter->id();
                if ( '' !== $id && ! isset( $out[ $id ] ) ) {
                    $out[ $id ] = $adapter;
                }
            }
        }
        return $out;
    }

    /**
     * The adapter of a kit kind, or null.
     *
     * @param string $id
     * @return KitAdapter|null
     */
    public static function get( $id ) {
        $all = self::adapters();
        return $all[ (string) $id ] ?? null;
    }

    /**
     * The adapter whose kits a product is the container of, or null for any other product.
     *
     * @param \WC_Product|null|false $product
     * @return KitAdapter|null
     */
    public static function forProduct( $product ) {
        if ( ! $product instanceof \WC_Product ) {
            return null;
        }
        foreach ( self::adapters() as $adapter ) {
            if ( $adapter->isContainer( $product ) ) {
                return $adapter;
            }
        }
        return null;
    }

    /**
     * Whether a product is a kit's container (it books nothing itself: its parts do).
     *
     * @param \WC_Product|null|false $product
     * @return bool
     */
    public static function isContainer( $product ) {
        return null !== self::forProduct( $product );
    }

    /**
     * Whether a cart item is a part of a kit (its dates show once, on the kit's line).
     *
     * @param array $cartItem
     * @return bool
     */
    public static function isChildCartItem( $cartItem ) {
        if ( ! is_array( $cartItem ) ) {
            return false;
        }
        foreach ( self::adapters() as $adapter ) {
            if ( $adapter->isChildCartItem( $cartItem ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every kit kind's order line meta keys.
     *
     * @return array<string, array{child: string, key: string, priced: string, id: string}> id => keys
     */
    public static function keys() {
        $out = [];
        foreach ( self::adapters() as $id => $adapter ) {
            $keys = (array) $adapter->childKeys();
            if ( ! empty( $keys['child'] ) && ! empty( $keys['key'] ) ) {
                $out[ $id ] = $keys + [ 'priced' => '', 'id' => '' ];
            }
        }
        return $out;
    }

    /**
     * The adapter that answers for a part's pricing and options (KitAdapter::handles()), the
     * first that does, in order of registration. A line written in one kind's meta names whose
     * container is now another kind's product (a store that moved its kits to another plugin) is
     * answered by the adapter of that product.
     *
     * @param \WC_Order_Item_Product $part
     * @param \WC_Product|null       $container the product of the part's container line
     * @return KitAdapter|null
     */
    public static function forPart( \WC_Order_Item_Product $part, $container ) {
        foreach ( self::adapters() as $adapter ) {
            if ( $adapter->handles( $part, $container ) ) {
                return $adapter;
            }
        }
        return null;
    }
}
