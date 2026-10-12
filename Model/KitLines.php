<?php

namespace Sibooking\Model;

/**
 * The lines of one composite or bundle on an order: the container line (the composite or the
 * bundle itself) and the lines of its parts, which the storefront always books on the
 * container's dates.
 *
 * WooCommerce stores such an order as separate lines. A container carries its own cart key
 * (`_composite_cart_key` / `_bundle_cart_key`); each part carries its container's key
 * (`_composite_parent` / `_bundled_by`), and whether it was priced on its own
 * (`_component_priced_individually` / `_bundled_item_priced_individually`, yes / no). A
 * bundle may itself be a part of a composite, so the parts of a container are all the lines
 * below it, at any depth.
 *
 * The admin order-date editor (Includes\AdminOrderDates) edits a kit as one rental through
 * this: the editor sits on the container, the parts follow it.
 *
 * No init(): InitLoader skips it.
 */
final class KitLines {

    /** Composite: the meta keys of a part, a container and the per-part pricing flag. */
    const COMPOSITE = 'composite';
    /** Bundle: the same for a bundle. */
    const BUNDLE = 'bundle';

    /** type => [ the part's link to its container, the container's own key, the priced-individually flag ] */
    const KEYS = [
        self::COMPOSITE => [ 'child' => '_composite_parent', 'key' => '_composite_cart_key', 'priced' => '_component_priced_individually', 'id' => '_composite_item' ],
        self::BUNDLE    => [ 'child' => '_bundled_by', 'key' => '_bundle_cart_key', 'priced' => '_bundled_item_priced_individually', 'id' => '_bundled_item_id' ],
    ];

    /** How deep a kit may nest (a bundle in a composite is two levels); guards against a loop. */
    const MAX_DEPTH = 5;

    /** @var string self::COMPOSITE | self::BUNDLE: what the container is */
    public $type;

    /** @var \WC_Order_Item_Product the composite or bundle line */
    public $parent;

    /** @var \WC_Order_Item_Product[] every line below it, in order of the order's lines */
    public $parts = [];

    /** @var \WC_Order */
    public $order;

    private function __construct( \WC_Order $order, $type, \WC_Order_Item_Product $parent, array $parts ) {
        $this->order  = $order;
        $this->type   = $type;
        $this->parent = $parent;
        $this->parts  = $parts;
    }

    /**
     * The kit a line belongs to, as its container or as one of its parts; null for a line of its
     * own (a single rental, a variation, a grouped product's child).
     *
     * @param \WC_Order              $order
     * @param \WC_Order_Item_Product $item
     * @return self|null
     */
    public static function of( \WC_Order $order, \WC_Order_Item_Product $item ) {
        // a line of its own carries none of the kit keys: the order's lines are not read, so the
        // order object is left as the single-line editor found it (reading them caches the
        // order's own copies, which its calculate_totals() would then add up instead of the
        // line the editor writes)
        if ( ! self::hasKitMeta( $item ) ) {
            return null;
        }
        $lines = self::productLines( $order );
        // the order's own instance of the line: the editor writes the kit's lines and then has
        // the order add them up, so they must be the objects the order holds (a line loaded on
        // its own, as $order->get_item() does, would leave the order's copy stale)
        $top = $item;
        foreach ( $lines as $line ) {
            if ( (int) $line->get_id() === (int) $item->get_id() ) {
                $top = $line;
                break;
            }
        }
        for ( $depth = 0; $depth < self::MAX_DEPTH; $depth++ ) {
            $up = self::containerIn( $lines, $top );
            if ( ! $up ) {
                break;
            }
            $top = $up;
        }
        $type = self::containerType( $lines, $top );
        if ( ! $type ) {
            return null;
        }
        $parts = self::descendants( $lines, $top );
        if ( ! $parts ) {
            return null;
        }
        return new self( $order, $type, $top, $parts );
    }

    /**
     * The line's own container on the order, or null.
     *
     * @param \WC_Order              $order
     * @param \WC_Order_Item_Product $item
     * @return \WC_Order_Item_Product|null
     */
    public static function containerOf( \WC_Order $order, \WC_Order_Item_Product $item ) {
        return self::containerIn( self::productLines( $order ), $item );
    }

    /** @return bool whether $item is this kit's container */
    public function isParent( \WC_Order_Item_Product $item ) {
        return (int) $item->get_id() === (int) $this->parent->get_id();
    }

    /** @return bool whether $item is one of this kit's parts */
    public function isPart( \WC_Order_Item_Product $item ) {
        foreach ( $this->parts as $part ) {
            if ( (int) $part->get_id() === (int) $item->get_id() ) {
                return true;
            }
        }
        return false;
    }

    /** @return \WC_Order_Item_Product[] the container first, then its parts */
    public function lines() {
        return array_merge( [ $this->parent ], $this->parts );
    }

    /**
     * The parts that are rented with the kit: a part that is a rental product, or that carries
     * dates. A part that is not a rental (an accessory sold with the kit) has no dates and no
     * booking, and nothing about it depends on the dates.
     *
     * @return \WC_Order_Item_Product[]
     */
    public function rentedParts() {
        return array_values( array_filter( $this->parts, static function ( $part ) {
            return self::rented( $part );
        } ) );
    }

    /** @return bool whether a line is rented for dates (a rental product, or a line with dates) */
    public static function rented( \WC_Order_Item_Product $item ) {
        if ( '' !== (string) $item->get_meta( 'sibooking-from' ) ) {
            return true;
        }
        if ( '' !== (string) $item->get_meta( '_sibooking-isbookingpurchase' ) ) {
            return false;
        }
        $product = $item->get_product();
        return $product && function_exists( 'sibooking_is_booking' ) && sibooking_is_booking( $product );
    }

    /**
     * The kit's dates: the container's, else (a container that is not a rental itself) the
     * first dated part's.
     *
     * @return string[] [ from, to ], '' when none is set
     */
    public function dates() {
        $from = (string) $this->parent->get_meta( 'sibooking-from' );
        $to   = (string) $this->parent->get_meta( 'sibooking-to' );
        if ( '' !== $from ) {
            return [ $from, $to ];
        }
        foreach ( $this->rentedParts() as $part ) {
            $from = (string) $part->get_meta( 'sibooking-from' );
            if ( '' !== $from ) {
                return [ $from, (string) $part->get_meta( 'sibooking-to' ) ];
            }
        }
        return [ '', '' ];
    }

    /**
     * The rented parts whose dates are not the kit's: an older order whose parts were edited one
     * by one, before the editor moved a kit as one.
     *
     * @return \WC_Order_Item_Product[]
     */
    public function driftedParts() {
        list( $from, $to ) = $this->dates();
        return array_values( array_filter( $this->rentedParts(), static function ( $part ) use ( $from, $to ) {
            return ! self::sameTime( $part->get_meta( 'sibooking-from' ), $from ) || ! self::sameTime( $part->get_meta( 'sibooking-to' ), $to );
        } ) );
    }

    /**
     * Whether two stored dates are the same moment: the cart stores "2026-11-16", the editor
     * "2026-11-16 00:00:00", and that is no change.
     *
     * @param string $a
     * @param string $b
     * @return bool
     */
    public static function sameTime( $a, $b ) {
        $a = trim( (string) $a );
        $b = trim( (string) $b );
        if ( $a === $b ) {
            return true;
        }
        $ta = '' === $a ? false : strtotime( $a );
        $tb = '' === $b ? false : strtotime( $b );
        return false !== $ta && $ta === $tb;
    }

    /**
     * Whether a part was priced on its own ("Priced individually" on the component or the bundled
     * item): as the order recorded it, else as the composite or bundle says now.
     *
     * @param \WC_Order_Item_Product $part
     * @return bool
     */
    public function pricedIndividually( \WC_Order_Item_Product $part ) {
        foreach ( self::KEYS as $keys ) {
            $flag = (string) $part->get_meta( $keys['priced'], true );
            if ( '' !== $flag ) {
                return 'yes' === $flag;
            }
        }
        $config = $this->partConfig( $part );
        return $config && is_callable( [ $config, 'is_priced_individually' ] ) ? (bool) $config->is_priced_individually() : false;
    }

    /**
     * The percentage the composite or bundle takes off a part priced on its own (the component's
     * or bundled item's "Discount"), 0 for none: the storefront takes it off the part's price.
     *
     * @param \WC_Order_Item_Product $part
     * @return float
     */
    public function discount( \WC_Order_Item_Product $part ) {
        $config = $this->partConfig( $part );
        if ( ! $config || ! is_callable( [ $config, 'get_discount' ] ) ) {
            return 0.0;
        }
        $discount = (float) $config->get_discount();
        return $discount > 0 && $discount <= 100 ? $discount : 0.0;
    }

    /**
     * The products a composite's component offers for a part (the component's options, the
     * part's own among them), from the live composite; [] for a bundle's part (a bundled item is
     * one product) or when the composite or its component is gone. The swap dialog suggests
     * them first (Model\ItemSwap, MVP-08).
     *
     * @param \WC_Order_Item_Product $part
     * @return int[] product ids
     */
    public function componentOptions( \WC_Order_Item_Product $part ) {
        if ( '' === (string) $part->get_meta( self::KEYS[ self::COMPOSITE ]['id'], true ) ) {
            return [];
        }
        $config = $this->partConfig( $part );
        if ( ! $config || ! is_callable( [ $config, 'get_options' ] ) ) {
            return [];
        }
        return array_values( array_unique( array_filter( array_map( 'intval', (array) $config->get_options() ) ) ) );
    }

    /**
     * The line names of the rented parts with their quantities: "Kayak × 2, Paddle set × 2".
     *
     * @param \WC_Order_Item_Product[]|null $parts default the rented parts
     * @return string
     */
    public function partNames( $parts = null ) {
        $parts = null === $parts ? $this->rentedParts() : $parts;
        return implode( ', ', array_map( static function ( $part ) {
            return $part->get_name() . ' × ' . (int) $part->get_quantity();
        }, $parts ) );
    }

    /* --------------------------------------------------------------------- inside */

    /**
     * The component or bundled item a part was sold as, from the live composite or bundle
     * (its discount, and its pricing when an older order did not record it); null when the
     * container's product or that part of it is gone.
     *
     * @return object|null
     */
    private function partConfig( \WC_Order_Item_Product $part ) {
        $container = self::containerIn( self::productLines( $this->order ), $part );
        $product   = $container ? $container->get_product() : null;
        if ( ! $product ) {
            return null;
        }
        $id = (string) $part->get_meta( self::KEYS[ self::COMPOSITE ]['id'], true );
        if ( '' !== $id && is_callable( [ $product, 'get_component' ] ) ) {
            $component = $product->get_component( $id );
            return is_object( $component ) ? $component : null;
        }
        $id = (string) $part->get_meta( self::KEYS[ self::BUNDLE ]['id'], true );
        if ( '' !== $id && is_callable( [ $product, 'get_bundled_item' ] ) ) {
            $item = $product->get_bundled_item( (int) $id );
            return is_object( $item ) ? $item : null;
        }
        return null;
    }

    /** Whether a line names a container or is one (any of the kit keys, either plugin). */
    private static function hasKitMeta( \WC_Order_Item_Product $item ) {
        foreach ( self::KEYS as $keys ) {
            if ( '' !== (string) $item->get_meta( $keys['child'], true ) || '' !== (string) $item->get_meta( $keys['key'], true ) ) {
                return true;
            }
        }
        return false;
    }

    /** @return \WC_Order_Item_Product[] the order's product lines */
    private static function productLines( \WC_Order $order ) {
        return array_values( array_filter( $order->get_items( 'line_item' ), static function ( $line ) {
            return $line instanceof \WC_Order_Item_Product;
        } ) );
    }

    /** The line $item names as its container, among $lines. */
    private static function containerIn( array $lines, \WC_Order_Item_Product $item ) {
        foreach ( self::KEYS as $keys ) {
            $ref = (string) $item->get_meta( $keys['child'], true );
            if ( '' === $ref ) {
                continue;
            }
            foreach ( $lines as $line ) {
                if ( (int) $line->get_id() !== (int) $item->get_id() && (string) $line->get_meta( $keys['key'], true ) === $ref ) {
                    return $line;
                }
            }
        }
        return null;
    }

    /** What $line contains: composite, bundle, or null when no line names it as its container. */
    private static function containerType( array $lines, \WC_Order_Item_Product $line ) {
        foreach ( self::KEYS as $type => $keys ) {
            $key = (string) $line->get_meta( $keys['key'], true );
            if ( '' === $key ) {
                continue;
            }
            foreach ( $lines as $other ) {
                if ( (int) $other->get_id() !== (int) $line->get_id() && (string) $other->get_meta( $keys['child'], true ) === $key ) {
                    return $type;
                }
            }
        }
        return null;
    }

    /** Every line below $top, at any depth, in the order's line order. */
    private static function descendants( array $lines, \WC_Order_Item_Product $top ) {
        $ids      = [ (int) $top->get_id() => true ];
        $children = [];
        for ( $depth = 0; $depth < self::MAX_DEPTH; $depth++ ) {
            $added = false;
            foreach ( $lines as $line ) {
                $id = (int) $line->get_id();
                if ( isset( $ids[ $id ] ) ) {
                    continue;
                }
                $up = self::containerIn( $lines, $line );
                if ( $up && isset( $ids[ (int) $up->get_id() ] ) ) {
                    $ids[ $id ]      = true;
                    $children[ $id ] = $line;
                    $added           = true;
                }
            }
            if ( ! $added ) {
                break;
            }
        }
        $out = [];
        foreach ( $lines as $line ) {
            if ( isset( $children[ (int) $line->get_id() ] ) ) {
                $out[] = $line;
            }
        }
        return $out;
    }
}
