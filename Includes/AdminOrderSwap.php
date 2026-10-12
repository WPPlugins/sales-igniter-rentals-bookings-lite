<?php

namespace Sibooking\Includes;

use Sibooking\Model\Capabilities;
use Sibooking\Model\ItemSwap;

/**
 * "Swap item" on the order screen (MVP-08): the dialog that moves a rental line, or one item
 * of a composite or bundle, to another product for the same dates (Model\ItemSwap does it).
 *
 * The button sits next to "Edit dates" in each line's rental editor (AdminOrderDates::
 * editor_html()); `#sib-swap-<item id>` on the order's URL opens the dialog for that line (the
 * Bookings Calendar's order window and Rentals > Bookings link there). The dialog lists the
 * items free for the line's dates first, with the same red and amber marks as the date pickers
 * (MVP-10); a sold-out one stays selectable and asks for one "Overbook: swap anyway" confirm.
 *
 * AJAX, each with nonce `sibooking_order_swap` (field `nonce`), then the operate capability:
 *   sibooking_order_swap_list   order_id, item_id, search        -> the line and the grouped list
 *   sibooking_order_swap_check  + target                         -> what the swap means
 *   sibooking_order_swap_apply  + override, reprice, notify, return (0/1) -> the swap
 */
class AdminOrderSwap {

    const NONCE = 'sibooking_order_swap';

    public function init() {
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ], 21 );
        add_action( 'wp_ajax_sibooking_order_swap_list', [ $this, 'ajax_list' ] );
        add_action( 'wp_ajax_sibooking_order_swap_check', [ $this, 'ajax_check' ] );
        add_action( 'wp_ajax_sibooking_order_swap_apply', [ $this, 'ajax_apply' ] );
    }

    /** Whether the current user may swap items on orders. */
    public static function can() {
        return current_user_can( Capabilities::cap( Capabilities::OPERATE ) );
    }

    /** The order screen's URL that opens the dialog for one line. */
    public static function url( \WC_Order $order, $itemId ) {
        return $order->get_edit_order_url() . '#sib-swap-' . (int) $itemId;
    }

    public function enqueue() {
        if ( ! LoadAssets::is_order_edit_screen() || ! self::can() ) {
            return;
        }
        $ver = static function ( $path ) {
            $file = SIBOOKING_PLUGIN_ROOT . $path;
            return SIBOOKING_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' );
        };
        wp_enqueue_style( 'sibooking-order-swap', SIBOOKING_URL . 'Assets/admin/css/order-swap.css', [], $ver( 'Assets/admin/css/order-swap.css' ) );
        wp_enqueue_script( 'sibooking-order-swap', SIBOOKING_URL . 'Assets/admin/js/order-swap.js', [ 'jquery' ], $ver( 'Assets/admin/js/order-swap.js' ), true );
        wp_localize_script( 'sibooking-order-swap', 'sibookingOrderSwap', [
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( self::NONCE ),
            'i18n'     => [
                'title'       => __( 'Swap item', 'sales-igniter-rentals-bookings-lite' ),
                'close'       => __( 'Close', 'sales-igniter-rentals-bookings-lite' ),
                'search'      => __( 'Search by name or SKU', 'sales-igniter-rentals-bookings-lite' ),
                'loading'     => __( 'Loading…', 'sales-igniter-rentals-bookings-lite' ),
                'checking'    => __( 'Checking…', 'sales-igniter-rentals-bookings-lite' ),
                'swapping'    => __( 'Swapping…', 'sales-igniter-rentals-bookings-lite' ),
                'none'        => __( 'No rental product found. Try another name or SKU.', 'sales-igniter-rentals-bookings-lite' ),
                'pick'        => __( 'Pick the item to swap to.', 'sales-igniter-rentals-bookings-lite' ),
                'failed'      => __( 'Could not swap the item. Try again.', 'sales-igniter-rentals-bookings-lite' ),
                'swapped'     => __( 'Item swapped', 'sales-igniter-rentals-bookings-lite' ),
                'free'        => __( 'Free for these dates', 'sales-igniter-rentals-bookings-lite' ),
                // the banner and its one confirm, worded as the date editor's (MVP-03 / MVP-10)
                'overTitle'   => __( 'Not available: swapping will overbook.', 'sales-igniter-rentals-bookings-lite' ),
                'overExplain' => __( 'Swapping books more units than you have. The order is then listed with the double bookings, and an order note records who overbooked.', 'sales-igniter-rentals-bookings-lite' ),
                'overConfirm' => __( 'Overbook: swap anyway', 'sales-igniter-rentals-bookings-lite' ),
                'ruleTitle'   => __( 'The rental rules refuse this item for these dates:', 'sales-igniter-rentals-bookings-lite' ),
                'ruleConfirm' => __( 'Swap anyway', 'sales-igniter-rentals-bookings-lite' ),
                'noReturn'    => __( 'Record its return first, then swap.', 'sales-igniter-rentals-bookings-lite' ),
                'priceLabel'  => __( 'Price for these dates:', 'sales-igniter-rentals-bookings-lite' ),
                'currently'   => __( 'currently', 'sales-igniter-rentals-bookings-lite' ),
                'priceKept'   => __( 'The line keeps its price unless you tick Re-price.', 'sales-igniter-rentals-bookings-lite' ),
                'noOwnPrice'  => __( 'Priced with its package: the price does not change.', 'sales-igniter-rentals-bookings-lite' ),
                'reprice'     => __( 'Re-price the line', 'sales-igniter-rentals-bookings-lite' ),
                'notify'      => __( 'Email the customer', 'sales-igniter-rentals-bookings-lite' ),
                'swap'        => __( 'Swap', 'sales-igniter-rentals-bookings-lite' ),
                'swapOver'    => __( 'Swap and overbook', 'sales-igniter-rentals-bookings-lite' ),
                'cancel'      => __( 'Cancel', 'sales-igniter-rentals-bookings-lite' ),
                'qty'         => __( 'Quantity', 'sales-igniter-rentals-bookings-lite' ),
            ],
        ] );
    }

    /* ------------------------------------------------------------------- AJAX */

    /**
     * Nonce, then capability, then the request: every field, sanitised as it is read.
     *
     * @return array{0:\WC_Order,1:\WC_Order_Item_Product,2:array}
     */
    private function verifiedRequest() {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( ! self::can() ) {
            wp_send_json_error( [ 'message' => __( 'You are not allowed to edit orders', 'sales-igniter-rentals-bookings-lite' ) ], 403 );
        }
        $orderId = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
        $itemId  = isset( $_POST['item_id'] ) ? absint( wp_unslash( $_POST['item_id'] ) ) : 0;
        $posted  = [
            'search'   => isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
            'target'   => isset( $_POST['target'] ) ? absint( wp_unslash( $_POST['target'] ) ) : 0,
            'override' => ! empty( $_POST['override'] ),
            'reprice'  => ! empty( $_POST['reprice'] ),
            'notify'   => ! empty( $_POST['notify'] ),
            'return'   => ! empty( $_POST['return'] ),
        ];
        $order = $orderId ? wc_get_order( $orderId ) : null;
        $item  = $order ? $order->get_item( $itemId ) : null;
        if ( ! $order || ! $item instanceof \WC_Order_Item_Product ) {
            wp_send_json_error( [ 'message' => __( 'Order line not found', 'sales-igniter-rentals-bookings-lite' ) ], 404 );
        }
        $can = ItemSwap::swappable( $order, $item );
        if ( is_wp_error( $can ) ) {
            wp_send_json_error( [ 'message' => $can->get_error_message() ] );
        }
        return [ $order, $item, $posted ];
    }

    public function ajax_list() {
        list( $order, $item, $posted ) = $this->verifiedRequest();
        wp_send_json_success( ( new ItemSwap() )->candidates( $order, $item, $posted['search'] ) );
    }

    public function ajax_check() {
        list( $order, $item, $posted ) = $this->verifiedRequest();
        $result = ( new ItemSwap() )->check( $order, $item, $posted['target'] );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }
        unset( $result['price']['snapshot'] ); // the engine's inputs stay on the server
        wp_send_json_success( $result );
    }

    public function ajax_apply() {
        list( $order, $item, $posted ) = $this->verifiedRequest();
        $result = ( new ItemSwap() )->swap( $order, $item, $posted['target'], [
            'override' => $posted['override'],
            'reprice'  => $posted['reprice'],
            'notify'   => $posted['notify'],
            'return'   => $posted['return'],
            'user'     => get_current_user_id(),
        ] );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ] );
        }
        wp_send_json_success( $result );
    }
}
