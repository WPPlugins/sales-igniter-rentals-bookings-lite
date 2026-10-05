<?php

namespace Sibooking\Admin\Bookings;

use Sibooking\Includes\Order;
use Sibooking\Model\Bookings as BookingsModel;
use Sibooking\Model\InventoryArray;

class BookingsEdit {

    /** Nonce action of the add / edit booking form. */
    const NONCE_ACTION = 'sibooking_booking_edit';

    public $bookings;
    public $order;
    public $inventoryArray;

    function __construct()
    {
        $this->inventoryArray = new InventoryArray();
        $this->bookings = new BookingsModel();
        $this->order = new Order();
    }

    /**
     * The add / edit booking screen: a posted form is saved (saveNewBooking() / saveEditedBooking())
     * and the list shown again; otherwise the form is printed, blank or with the booking's values.
     */
    function process_actions(){
        $action = $this->current_action();
        if ( 'edit' !== $action && 'new' !== $action ) {
            return;
        }
        $id   = 0;
        $item = self::blankItem();
        if ( 'edit' === $action ) {
            // which booking the form shows: the list's Edit link (?id=) or the posted form
            $id = isset( $_REQUEST['id'] ) ? absint( wp_unslash( $_REQUEST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects the booking to display; a save is verified below before anything is written
            $item = array_merge( $item, (array) $this->bookings->getBookingById( $id ) );
        }

        // A save: the form's nonce, then the capability, then each field sanitised as it is read
        // (in this function, where the reviewers look for them).
        $posted = null;
        if ( isset( $_POST['product_id'] ) ) {
            check_admin_referer( self::NONCE_ACTION, 'nonce' );
            if ( ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::OPERATE ) ) ) {
                wp_die( esc_html__( 'You are not allowed to edit bookings.', 'sales-igniter-rentals-bookings-lite' ), '', [ 'response' => 403 ] );
            }
            $posted = [
                'id'                         => isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0,
                'product_id'                 => absint( wp_unslash( $_POST['product_id'] ) ),
                'quantity'                   => isset( $_POST['quantity'] ) ? absint( wp_unslash( $_POST['quantity'] ) ) : 0,
                'start_datetime'             => isset( $_POST['start_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['start_datetime'] ) ) : '',
                'start_with_buffer_datetime' => isset( $_POST['start_with_buffer_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['start_with_buffer_datetime'] ) ) : '',
                'end_datetime'               => isset( $_POST['end_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['end_datetime'] ) ) : '',
                'end_with_buffer_datetime'   => isset( $_POST['end_with_buffer_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['end_with_buffer_datetime'] ) ) : '',
                'orderid'                    => isset( $_POST['orderid'] ) ? absint( wp_unslash( $_POST['orderid'] ) ) : 0,
                'notes'                      => isset( $_POST['notes'] ) ? sanitize_text_field( wp_unslash( $_POST['notes'] ) ) : '',
            ];
        }
        if ( $posted && $posted['product_id'] ) {
            if ( $posted['id'] ) {
                $this->saveEditedBooking( $posted );
                $message = __( 'Booking has been updated', 'sales-igniter-rentals-bookings-lite' );
            } else {
                $this->saveNewBooking( $posted );
                $message = __( 'New booking has been saved', 'sales-igniter-rentals-bookings-lite' );
            }
            echo '<div class="updated"><p>' . esc_html( $message ) . '</p></div>';
            $_REQUEST['action'] = null;
            $_REQUEST['filter_action'] = null;
            (new \Sibooking\Admin\Bookings\Bookings())->show_table();
            return;
        }
        $this->render_form( $id, $item );
    }

    /**
     * The form's fields with nothing in them. Adding a booking reaches the form with nothing
     * posted, so neither the edit read nor a save assigns the item -- every $item['...'] in the
     * form then warned "array offset on value of type null", and the ones inside a textarea
     * printed the warning into the field.
     */
    private static function blankItem() {
        return [
            'product_id'                 => '',
            'quantity'                   => '',
            'start_datetime'             => '',
            'start_with_buffer_datetime' => '',
            'end_datetime'               => '',
            'end_with_buffer_datetime'   => '',
            'notes'                      => '',
            'order_id'                   => '',
        ];
    }

    /** A booking added by hand: a row with no order. */
    private function saveNewBooking( array $posted ) {
        $this->bookings->insert( [
            'quantity'                   => $posted['quantity'],
            'start_datetime'             => $posted['start_datetime'],
            'start_with_buffer_datetime' => $posted['start_with_buffer_datetime'],
            'end_datetime'               => $posted['end_datetime'],
            'end_with_buffer_datetime'   => $posted['end_with_buffer_datetime'],
            'product_id'                 => $posted['product_id'],
            'notes'                      => $posted['notes'],
        ] );
    }

    /**
     * An edited booking: updating the row is the whole edit (availability is built from the
     * bookings table); the order's lines of the product take the new dates. Every line of the
     * product, not only the booking's own (messy-functions.md, "Bugs found").
     */
    private function saveEditedBooking( array $posted ) {
        $this->bookings->update( $posted['id'], [
            'quantity'                   => $posted['quantity'],
            'start_datetime'             => $posted['start_datetime'],
            'start_with_buffer_datetime' => $posted['start_with_buffer_datetime'],
            'end_datetime'               => $posted['end_datetime'],
            'end_with_buffer_datetime'   => $posted['end_with_buffer_datetime'],
            'product_id'                 => $posted['product_id'],
            'order_id'                   => $posted['orderid'],
            'notes'                      => $posted['notes'],
        ] );
        if ( ! $posted['orderid'] ) {
            return;
        }
        $order = wc_get_order( $posted['orderid'] );
        foreach ( $order ? $order->get_items() : [] as $orderItem ) {
            if ( $orderItem->get_product_id() == $posted['product_id'] ) {
                $this->order->update_order_item_dates( $orderItem, $posted['start_datetime'], $posted['end_datetime'] );
            }
        }
    }

    /** The add / edit form, its fields in the 'booking' meta box (booking_form_meta_box_handler()). */
    private function render_form( $id, array $item ) {
        add_meta_box('booking_form_meta_box', 'Booking', [$this,'booking_form_meta_box_handler'], 'booking', 'normal', 'default');
        ?>
            <div class="wrap">
                <div class="icon32 icon32-posts-post" id="icon-edit"><br></div>
                <h2><?php esc_html_e('Booking', 'sales-igniter-rentals-bookings-lite')?></h2>

                <form id="form" method="POST">
                    <input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) )?>"/>
                    <input type="hidden" name="id" value="<?php echo (int) $id ?>"/>

                    <div class="metabox-holder" id="poststuff">
                        <div id="post-body">
                            <div id="post-body-content">
                                <?php do_meta_boxes('booking', 'normal', $item); ?>
                                <a class="button sib-btn sib-quiet" href="<?php echo esc_url( admin_url( 'admin.php?page=sibooking-bookings' ) ); ?>">‹ <?php esc_html_e( 'Back to list', 'sales-igniter-rentals-bookings-lite' ); ?></a>
                                <input type="submit" value="<?php esc_attr_e('Save', 'sales-igniter-rentals-bookings-lite')?>" id="submit" class="button-primary" name="submit">
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        <?php
    }

    function booking_form_meta_box_handler($item) {
        ?>

        <table cellspacing="2" cellpadding="5" style="width: 100%;" class="form-table">
            <tbody>

            <?php if('new' === $this->current_action()): ?>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="product_id"><?php esc_html_e('Product', 'sales-igniter-rentals-bookings-lite')?></label>
                </th>
                <td>
                    <select class="wc-product-search" style="width: 50%;" name="product_id" data-placeholder="<?php esc_attr_e( 'Search for a product&hellip;', 'sales-igniter-rentals-bookings-lite' ); ?>" data-action="woocommerce_json_search_products_and_variations" data-minimum_input_length="2" required>
                        <?php
                        if(!empty($item['product_id'])){
                            $product = wc_get_product($item['product_id']);
                            $product_label = $product ? wp_strip_all_tags( $product->get_formatted_name() ) : sprintf( /* translators: %d: product id */ __( 'Product #%d (deleted)', 'sales-igniter-rentals-bookings-lite' ), $item['product_id'] );
                            echo '<option value="' . esc_attr( $item['product_id'] ) . '"' . selected( true, true, false ) . '>' . esc_html( $product_label ) . '</option>';
                        }
                        ?>
                    </select>
                </td>
            </tr>
        <?php endif; ?>
        <?php if('edit' === $this->current_action()): ?>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="product_id"><?php esc_html_e('Product', 'sales-igniter-rentals-bookings-lite')?></label>
                </th>
                <td>
                        <?php
                        if(!empty($item['product_id'])){
                            $product = wc_get_product($item['product_id']);
                            echo $product ? esc_html( $product->get_name() ) : esc_html( sprintf( /* translators: %d: product id */ __( 'Product #%d (deleted)', 'sales-igniter-rentals-bookings-lite' ), $item['product_id'] ) );
                        }
                        ?>
                    <input type="hidden" value="<?php echo (int) $item['product_id'] ?>" name="product_id"/>
                </td>
            </tr>
        <?php endif; ?>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="quantity"><?php esc_html_e('Quantity', 'sales-igniter-rentals-bookings-lite')?></label>
                </th>
                <td>
                    <input id="quantity" name="quantity" value="<?php echo esc_attr($item['quantity'])?>">
                </td>
            </tr>
        <?php
        // the party booked on the order line (read-only here: guests are edited on the order)
        $sibParty = \Sibooking\Model\Guests::forItemId( $item['item_id'] ?? 0 );
        if ( $sibParty && ! \Sibooking\Model\Guests::isEmpty( $sibParty ) ) : ?>
            <tr class="form-field sib-be-guests">
                <th valign="top" scope="row"><?php esc_html_e( 'Guests', 'sales-igniter-rentals-bookings-lite' ); ?></th>
                <td>
                    <?php echo esc_html( \Sibooking\Model\Guests::summary( $sibParty ) ); ?>
                    <p class="description"><?php esc_html_e( 'From the order line. Change the party on the order, where the price follows it.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
                </td>
            </tr>
        <?php endif; ?>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="start_datetime"><?php esc_html_e('Start Date', 'sales-igniter-rentals-bookings-lite')?></label> <?php echo wp_kses( wc_help_tip( __( 'Start Date as chosen by customer', 'sales-igniter-rentals-bookings-lite' ) ), self::help_tip_html() ); ?>
                </th>
                <td>
                    <input id="start_datetime" name="start_datetime" type="text" class="sib-be-date" autocomplete="off" value="<?php echo esc_attr($item['start_datetime'])?>"
                           size="50" required  />

                </td>
            </tr>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="start_with_buffer_datetime"><?php esc_html_e('Start Date With Turnover', 'sales-igniter-rentals-bookings-lite')?></label> <?php echo wp_kses( wc_help_tip( __( 'Start Date with turnover - start date actually reserved', 'sales-igniter-rentals-bookings-lite' ) ), self::help_tip_html() ); ?>
                </th>
                <td>
                    <input id="start_with_buffer_datetime" name="start_with_buffer_datetime" type="text" class="sib-be-date" autocomplete="off" value="<?php echo esc_attr($item['start_with_buffer_datetime'])?>"
                           size="50" required   />
                </td>
            </tr>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="end_datetime"><?php esc_html_e('End Date', 'sales-igniter-rentals-bookings-lite')?></label> <?php echo wp_kses( wc_help_tip( __( 'End Date as chosen by customer', 'sales-igniter-rentals-bookings-lite' ) ), self::help_tip_html() ); ?>
                </th>
                <td>
                    <input id="end_datetime" name="end_datetime" type="text" class="sib-be-date" autocomplete="off" value="<?php echo esc_attr($item['end_datetime'])?>"
                           size="50" required   />
                </td>
            </tr>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="end_with_buffer_datetime"><?php esc_html_e('End Date With Turnover', 'sales-igniter-rentals-bookings-lite')?></label> <?php echo wp_kses( wc_help_tip( __( 'End Date with turnover - end date actually reserved', 'sales-igniter-rentals-bookings-lite' ) ), self::help_tip_html() ); ?>
                </th>
                <td>
                    <input id="end_with_buffer_datetime" name="end_with_buffer_datetime" type="text" class="sib-be-date" autocomplete="off" value="<?php echo esc_attr($item['end_with_buffer_datetime'])?>"
                           size="50" required   />
                </td>
            </tr>

            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="notes"><?php esc_html_e('Notes', 'sales-igniter-rentals-bookings-lite')?></label>
                </th>
                <td>
                    <textarea id="notes" name="notes"><?php echo esc_attr($item['notes'])?></textarea>
                </td>
            </tr>
            <?php if('edit' === $this->current_action() && !empty($item['order_id'])): ?>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="orderid"><?php esc_html_e('Order ID', 'sales-igniter-rentals-bookings-lite')?></label>
                </th>
                <td>
                    <?php echo esc_attr($item['order_id'])?>
                    <input type="hidden" name="orderid" value="<?php echo esc_attr($item['order_id'])?>"/>
                </td>
            </tr>
            <?php endif; ?>
            </tbody>
        </table>
        <?php
    }

    /** wc_help_tip()'s markup: a focusable span whose tooltip text is in data-tip. */
    private static function help_tip_html() {
        return [ 'span' => [ 'class' => true, 'tabindex' => true, 'aria-label' => true, 'data-tip' => true ] ];
    }

    /**
     * Gets the current action selected from the bulk actions dropdown.
     *
     * @since 3.1.0
     *
     * @return string|false The action name. False if no action was selected.
     */
    public function current_action() {
        // Read-only: which list action the request names (sanitised); each action checks its own nonce.
        if ( isset( $_REQUEST['filter_action'] ) && ! empty( $_REQUEST['filter_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
            return false;
        }

        if ( isset( $_REQUEST['action'] ) && -1 != $_REQUEST['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
            return sanitize_key( wp_unslash( $_REQUEST['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
        }

        return false;
    }
}
