<?php

namespace Sibooking\Ajax;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Vendor\Carbon\Exceptions\InvalidFormatException;
use Sibooking\Includes\DatesCart;
use Sibooking\Model\DisabledDates;
use Sibooking\Model\Inventory;
use Sibooking\Model\InventoryArray;
use Sibooking\Model\CalendarConfig;

class CalendarGlobal {


    public Inventory $inventory;
    public InventoryArray $inventoryArray;
    public DatesCart $datesCart;

    public function init( ) {
        add_action( 'wp_ajax_sibooking_calendar_global', [$this, 'sibooking_calendar_global'] );
        add_action( 'wp_ajax_nopriv_sibooking_calendar_global', [$this,'sibooking_calendar_global'] );
    }

    public function __construct() {
        $this->datesCart = new DatesCart();
    }

    public function sibooking_calendar_global(){
        // Stores the visitor's own chosen dates in their WooCommerce session, for the
        // global widget and for "remember these dates" on a product page. Both send the
        // calendar's nonce (sibooking.data.nonce, renewed on cached pages).
        if ( false === check_ajax_referer( 'sibooking-calendar', 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => 'expired' ], 403 );
        }
        if ( ! \Sibooking\Model\RateLimit::hit( 'calendar' ) ) {
            \Sibooking\Model\RateLimit::refuse();
        }
        // scope=widget: the shop-wide date widget (or the order screen's "Dates for items you
        // add"), the shopper's own choice for this visit; anything else is a range finished on
        // a product page, remembered only while the store remembers dates between products
        // (Model\RememberDates). A script from before 1.0.26 sends no scope.
        $widget = isset( $_POST['scope'] ) && 'widget' === sanitize_key( wp_unslash( $_POST['scope'] ) );
        $from = isset( $_POST['fromDate'] ) ? sanitize_text_field( wp_unslash( $_POST['fromDate'] ) ) : '';
        $to = isset( $_POST['toDate'] ) ? sanitize_text_field( wp_unslash( $_POST['toDate'] ) ) : '';
        // The widget script has always sent fromTime / toTime while this read
        // fromtime / totime, so every time of day was silently dropped. Accept both.
        $fromtime = isset($_POST['fromtime']) ? sanitize_text_field( wp_unslash( $_POST['fromtime'] ) ) : ( isset($_POST['fromTime']) ? sanitize_text_field( wp_unslash( $_POST['fromTime'] ) ) : null );
        $totime = isset($_POST['totime']) ? sanitize_text_field( wp_unslash( $_POST['totime'] ) ) : ( isset($_POST['toTime']) ? sanitize_text_field( wp_unslash( $_POST['toTime'] ) ) : null );

        // a pair that is not two real dates in order is not a range to remember
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) || $to < $from ) {
            wp_send_json_error( [ 'message' => 'invalid range' ], 400 );
        }

        // the widget sends HH:mm; anything Carbon cannot read is a bad request, answered like a
        // bad range above (it threw before: a visitor's request ended in a fatal error and the
        // site owner's "technical issue" email)
        try {
            if(!empty($fromtime)){
                $fromtime = Carbon::parse($fromtime)->format('H:i:s');
                $fromDateTime = $from . ' ' . $fromtime;
            } else {
                $fromDateTime = $from;
            }

            if(!empty($totime)){
                $totime = Carbon::parse($totime)->format('H:i:s');
                $toDateTime = $to . ' ' . $totime;
            } else {
                // set to end of day if time of day is not enabled
                $toDateTime = $to . ' 23:59:00';
            }
        } catch ( InvalidFormatException $e ) {
            wp_send_json_error( [ 'message' => 'invalid time' ], 400 );
        }

        if ( $widget ) {
            DatesCart::choose( $fromDateTime, $toDateTime );
        } else {
            // does nothing while "Remember dates between products" is off
            $this->datesCart->set_global_dates( $fromDateTime, $toDateTime );
        }
        $result = [
            'ajaxurl' => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'sibooking-calendar-global' ),
            // whether the dates were kept (false: a product page's range, the setting off)
            'remembered' => $widget || \Sibooking\Model\RememberDates::enabled(),
        ];
        wp_send_json_success($result);
    }

}
