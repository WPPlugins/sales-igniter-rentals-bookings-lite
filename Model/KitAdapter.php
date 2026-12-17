<?php

namespace Sibooking\Model;

/**
 * One kind of kit: a product type whose product page sells several products at once (a
 * container line and the lines of its parts on the order), rented on one set of dates.
 *
 * The rental code never asks for a product type or another plugin's meta names itself: it
 * asks the adapters (Model\KitTypes, filter `sibooking_kit_adapters`). This plugin registers
 * two, for the composite and bundle product types other plugins add; any plugin may register
 * its own kit type by extending this class and adding an instance on that filter.
 *
 * Order lines: a container line carries its own key (`childKeys()['key']`), each part names
 * its container's key (`['child']`), may record whether it was priced on its own (`['priced']`,
 * the strings yes / no) and names what it was sold as (`['id']`). Parts may nest (a kit inside
 * a kit's part) up to Model\KitLines::MAX_DEPTH levels.
 *
 * No init(): InitLoader skips it.
 *
 * @since 1.0.17
 */
abstract class KitAdapter {

    /**
     * The kit's kind, a short slug: Model\KitLines::$type for its lines, and the options box's
     * `data-sib-for` (Includes\Calendar::gateFor()) that a selection script fills.
     *
     * @return string
     */
    abstract public function id();

    /**
     * The product types whose products are this kind of kit's containers.
     *
     * @return string[]
     */
    abstract public function types();

    /**
     * The order line meta keys of this kind of kit.
     *
     * @return array{child: string, key: string, priced: string, id: string}
     */
    abstract public function childKeys();

    /**
     * Whether a cart item is a part of a kit of this kind (its dates are the container's and
     * are shown once, on the container's line).
     *
     * @param array $cartItem
     * @return bool
     */
    abstract public function isChildCartItem( array $cartItem );

    /**
     * Whether a product is a container of this kind of kit.
     *
     * @param \WC_Product|null|false $product
     * @return bool
     */
    public function isContainer( $product ) {
        return $product instanceof \WC_Product && $product->is_type( $this->types() );
    }

    /**
     * Whether this adapter answers for a part's pricing and options: the part was sold by a
     * container product of this kind (an order line written in another kind's meta names can
     * still belong to this kind's product, after a store moved from one kit plugin to another).
     *
     * @param \WC_Order_Item_Product $part
     * @param \WC_Product|null       $container the part's container line's product
     * @return bool
     */
    public function handles( \WC_Order_Item_Product $part, $container ) {
        return '' !== (string) $part->get_meta( $this->childKeys()['id'], true ) && $this->isContainer( $container );
    }

    /**
     * Whether the part is priced on its own, from the live kit, for an order that did not
     * record it; null when the kit does not say.
     *
     * @param \WC_Order_Item_Product $part
     * @param \WC_Product|null       $container
     * @return bool|null
     */
    public function pricedIndividually( \WC_Order_Item_Product $part, $container ) {
        return null;
    }

    /**
     * The percentage the kit takes off a part priced on its own (0 to 100), 0 for none.
     *
     * @param \WC_Order_Item_Product $part
     * @param \WC_Product|null       $container
     * @return float
     */
    public function discount( \WC_Order_Item_Product $part, $container ) {
        return 0.0;
    }

    /**
     * The products the kit offered in the part's place (the part's own among them): the
     * "Swap item" dialog suggests them first. [] for a part that is one fixed product.
     *
     * @param \WC_Order_Item_Product $part
     * @param \WC_Product|null       $container
     * @return int[]
     */
    public function options( \WC_Order_Item_Product $part, $container ) {
        return [];
    }

    /**
     * What one kit of this kind needs to be rented, from its live container: the stock it takes
     * from its parts. Each entry is one thing the kit needs, so the kit is rentable only while every
     * entry is: `options` is the products that can fill it (one for a fixed part, several for a
     * choice: any one of them will do), `qty` the units of it one kit takes as it is usually sold,
     * `min` the fewest it can take (optional, `qty` when left out), and `pick` the
     * option the kit would hold when nothing says which (a choice's default pick; 0 for none).
     * A part the customer may leave out is not listed. Rows booked on the container itself with no
     * lines of its parts (staff, iCal, REST, AI app) count against what this lists
     * (Model\KitHolds), and the iCal availability feed reads it too.
     *
     * The default says nothing: such a kit holds no stock of its parts.
     *
     * @since 1.0.35
     *
     * @param \WC_Product $container
     * @return array[] each: options (int[]), qty (int), min (int, optional), pick (int)
     */
    public function requirements( $container ) {
        return [];
    }

    /**
     * Why options() products are suggested, in the swap dialog; '' for this plugin's own words.
     *
     * @return string
     */
    public function optionsLabel() {
        return '';
    }
}
