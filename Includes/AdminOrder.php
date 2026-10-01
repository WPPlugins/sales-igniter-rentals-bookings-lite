<?php

namespace Sibooking\Includes;

class AdminOrder {

    public $bookings;

    public $buffer;

    public $inventoryArray;

    public $order;

    public function __construct(){
        $this->buffer = new \Sibooking\Model\Buffer();
        $this->bookings = new \Sibooking\Model\Bookings();
        $this->inventoryArray = new \Sibooking\Model\InventoryArray();
        $this->order = new \Sibooking\Includes\Order();
    }

    public function init( ) {
        add_action( 'add_meta_boxes', [$this,'add_booking_calendar'] );
        // Keep the booking rows in step with the line items whenever WooCommerce saves
        // them: woocommerce_saved_order_items fires at the end of wc_save_order_items(),
        // which both the order's Update button (woocommerce_process_shop_order_meta ->
        // WC_Meta_Box_Order_Items::save, HPOS and legacy alike) and the items box's own
        // AJAX "Save" (WC_AJAX::save_order_items) go through. It used to hook
        // woocommerce_process_shop_order_meta at priority 10 -- registered on
        // plugins_loaded, that ran *before* WooCommerce's item save at the same
        // priority, so the row was rebuilt from the old meta, and the AJAX save never
        // reached it at all.
        add_action('woocommerce_saved_order_items', [$this, 'save_booking_after_order_update'], 10, 2);
    }

    public function save_booking_after_order_update($orderid,$items = null){
        $this->order->save_booking_after_order($orderid,'update');
    }

    public function add_booking_calendar() {
        add_meta_box(
            'sibooking_booking_calendar',
            __( 'Booking Calendar', 'sales-igniter-rentals-bookings-lite' ),
            [$this,'booking_calendar'],
            'woocommerce_page_wc-orders',
            'advanced',
            'high'
        );
    }

    /**
     * The order screen's "Booking Calendar" box: the store's dates for the items added
     * to the order. It is always this plugin's popup picker with the pricing layout,
     * whatever the storefront uses -- the box has no room for anything else, and the
     * order screen loads only this plugin's picker (Includes\LoadAssets).
     */
    public function booking_calendar() {
        $picker = static function () {
            return \Sibooking\Model\CalendarStyle::PICKER_POPUP;
        };
        $layout = static function () {
            return \Sibooking\Model\CalendarStyle::LAYOUT_PRICING;
        };
        add_filter( 'sibooking_date_picker_style', $picker, 999 );
        add_filter( 'sibooking_product_layout', $layout, 999 );
        try {
            $template = '/single-product/add-to-cart/calendar.php';
            wc_get_template($template, ['calendar_type' => 'global'], '', dirname(__FILE__, 2) . '/templates/');
        } finally {
            remove_filter( 'sibooking_date_picker_style', $picker, 999 );
            remove_filter( 'sibooking_product_layout', $layout, 999 );
        }
    }

}
