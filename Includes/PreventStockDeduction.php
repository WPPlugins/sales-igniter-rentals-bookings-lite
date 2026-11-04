<?php

namespace Sibooking\Includes;

class PreventStockDeduction {

    /** @var int[] order item ids the reservation loop must not see a product for */
    private $reserve_skip_item_ids = [];

    /** @var int[] order item ids the reservation loop has still to ask about */
    private $reserve_pending_item_ids = [];

    public function init(){
        add_filter( 'woocommerce_prevent_adjust_line_item_product_stock', [$this,'prevent_booking_line_item_stock_handling'], 10, 2 );
        add_filter( 'woocommerce_order_hold_stock_minutes', [$this,'prevent_booking_stock_hold'], 10, 2 );
        // after Order::can_reduce_stock() at 10
        add_filter( 'woocommerce_can_reduce_order_stock', [$this,'reduce_stock_without_rentals'], 20, 2 );
    }

    /**
     * Stock reduction for everything EXCEPT the rental lines.
     *
     * A rental's stock is its units: the units come back, and availability is
     * worked out from the bookings table, so taking them off WooCommerce's stock
     * at checkout would shrink the stock by every rental ever made. Ordinary
     * products in the same order must still go down as usual.
     *
     * wc_reduce_stock_levels() skips a line whose get_product() is empty, which
     * is the same door the stock hold above uses: the rental lines report no
     * product for the length of the reduction loop, and nothing else changes.
     * An order of rentals only does not run the loop at all, so it gets no
     * "Stock levels reduced" note.
     */
    public function reduce_stock_without_rentals( $can, $order ) {
        $this->stop_hiding_rental_items();
        if( ! $can || ! $order instanceof \WC_Order ){
            return $can;
        }
        $rental_item_ids  = [];
        $pending_item_ids = [];
        $others           = false;
        foreach( $order->get_items() as $item ){
            if( ! $item->is_type('line_item') ){
                continue;
            }
            $pending_item_ids[] = $item->get_id();
            if($this->is_booking_rental_item($item)){
                $rental_item_ids[] = $item->get_id();
                continue;
            }
            $others = true;
        }
        if( empty( $rental_item_ids ) ){
            return $can;
        }
        if( ! $others ){
            return false;
        }
        $this->reserve_skip_item_ids    = $rental_item_ids;
        $this->reserve_pending_item_ids = $pending_item_ids;
        add_filter( 'woocommerce_order_item_product', [$this,'hide_rental_item_from_reservation'], 10, 2 );
        // the loop has finished by the time this fires; shutdown is the backstop
        add_action( 'woocommerce_reduce_order_stock', [$this,'stop_hiding_rental_items'], 0 );
        add_action( 'shutdown', [$this,'stop_hiding_rental_items'], 0 );
        return $can;
    }

    public function prevent_booking_line_item_stock_handling( $prevent_stock_handling, $item ) {
        if($this->is_booking_rental_item($item)){
            $prevent_stock_handling = true;
        }
        return $prevent_stock_handling;
    }

    /**
     * Rental bookings are tracked per date in sibooking's own inventory -- the product's
     * WooCommerce stock quantity is the size of the rental stock, not a sellable count --
     * so a pending order must never put a hold on a rental line. Ordinary products in the
     * same order still get their hold.
     *
     * Runs at the top of ReserveStock::reserve_stock_for_order(), before it walks the
     * order's items, which gives us the two ways out below.
     *
     * @param  int        $minutes
     * @param  \WC_Order  $order
     * @return int
     */
    public function prevent_booking_stock_hold( $minutes, $order ) {
        // never leave a previous run's filter registered
        $this->stop_hiding_rental_items();

        if( ! $order instanceof \WC_Order ){
            return $minutes;
        }

        $rental_item_ids  = [];
        $pending_item_ids = [];
        $others_reserve   = false;

        foreach( $order->get_items() as $item ){
            // mirror the two checks ReserveStock makes before it asks for the product
            if( ! $item->is_type('line_item') || $item->get_quantity() <= 0 ){
                continue;
            }
            $pending_item_ids[] = $item->get_id();

            if($this->is_booking_rental_item($item)){
                $rental_item_ids[] = $item->get_id();
                continue;
            }

            $product = $item->get_product();
            if( $product instanceof \WC_Product && $product->managing_stock() && ! $product->backorders_allowed() ){
                $others_reserve = true;
            }
        }

        if( empty( $rental_item_ids ) ){
            return $minutes;
        }

        // Nothing else in the order would be reserved, so skip the run outright: no rows
        // in wc_reserved_stock and no "Stock hold of X minutes applied to:" order note.
        if( ! $others_reserve ){
            return 0;
        }

        // Mixed order. Hide just the rental lines from the loop by reporting no product
        // for them, which is how ReserveStock skips an item, and leave the rest alone.
        $this->reserve_skip_item_ids    = $rental_item_ids;
        $this->reserve_pending_item_ids = $pending_item_ids;
        add_filter( 'woocommerce_order_item_product', [$this,'hide_rental_item_from_reservation'], 10, 2 );
        add_action( 'shutdown', [$this,'stop_hiding_rental_items'], 0 );

        return $minutes;
    }

    /**
     * Only registered for the duration of one reserve_stock_for_order() call.
     *
     * @param  \WC_Product|false  $product
     * @param  \WC_Order_Item     $item
     * @return \WC_Product|false
     */
    public function hide_rental_item_from_reservation( $product, $item ) {
        $item_id = $item->get_id();
        $hide    = in_array( $item_id, $this->reserve_skip_item_ids, true );

        $pending = array_search( $item_id, $this->reserve_pending_item_ids, true );
        if( $pending !== false ){
            unset( $this->reserve_pending_item_ids[ $pending ] );
        }

        // the loop asks each item for its product exactly once, so once every item has
        // been seen this filter has done its job and must come back off again
        if( empty( $this->reserve_pending_item_ids ) ){
            $this->stop_hiding_rental_items();
        }

        return $hide ? false : $product;
    }

    /**
     * Also hooked to shutdown, so the filter still comes off if the reservation loop
     * throws part way through (an out of stock line item) and never sees every item.
     */
    public function stop_hiding_rental_items() {
        // Review DATA-06: this relies on WooCommerce asking each line for its product
        // exactly once per loop. Lines still unasked when the filter comes off mean the
        // loop was left early (it threw, or WooCommerce changed how it walks the items):
        // say so, because it is the only sign that the approach needs looking at.
        if ( ! empty( $this->reserve_pending_item_ids ) && has_filter( 'woocommerce_order_item_product', [$this,'hide_rental_item_from_reservation'] ) ) {
            \Sibooking\Model\Log::warning( 'The stock loop ended before it asked for every order line; rental lines were hidden from it until now', [
                'during'        => (string) current_filter(),
                'lines_unasked' => implode( ',', array_map( 'intval', $this->reserve_pending_item_ids ) ),
            ] );
        }
        $this->reserve_skip_item_ids    = [];
        $this->reserve_pending_item_ids = [];
        remove_filter( 'woocommerce_order_item_product', [$this,'hide_rental_item_from_reservation'], 10 );
        remove_action( 'shutdown', [$this,'stop_hiding_rental_items'], 0 );
        remove_action( 'woocommerce_reduce_order_stock', [$this,'stop_hiding_rental_items'], 0 );
    }

    /**
     * A line item is a rental when its product has bookings enabled and the item was not
     * added as an outright purchase of the booking product.
     *
     * @param  \WC_Order_Item  $item
     * @return bool
     */
    private function is_booking_rental_item( $item ) {
        $product = $item->get_product();
        if( ! $product instanceof \WC_Product ){
            return false;
        }
        $isbooking = sibooking_is_booking($product);
        $isbookingpurchase = $item->get_meta('_sibooking-isbookingpurchase');
        return ($isbooking == true && $isbookingpurchase !== '1');
    }

}
