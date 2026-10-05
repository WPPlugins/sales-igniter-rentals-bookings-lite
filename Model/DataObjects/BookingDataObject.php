<?php

namespace Sibooking\Model\DataObjects;

use Sibooking\Model\DataStores\BookingDataStore;

defined( 'ABSPATH' ) || exit;

/**
 * Booking class.
 *
 * Notes data object used as reference: wp-content/plugins/woocommerce/packages/woocommerce-admin/src/Notes/Note.php
 *
 * @deprecated 1.0.13 Nothing creates it (DEAD-01); use \Sibooking\Model\Bookings. Removed in a later release.
 */
class BookingDataObject extends \WC_Data {


    /**
     * This is the name of this object type.
     *
     * @var string
     */
    protected $object_type = 'sibooking-booking';

    /**
     * Cache group.
     *
     * @var string
     */
    protected $cache_group = 'sibooking-booking';

    /** @var BookingDataStore */
    protected $data_store;

    /**
     * Booking constructor. Loads Booking data.
     *
     * @param mixed $data Booking data, object, or ID.
     */
    public function __construct( $data = '' ) {
        _deprecated_class( __CLASS__, '1.0.13', '\Sibooking\Model\Bookings' );
        // Set default data here to allow `content_data` to be an object.
        $this->data = array(
            'quantity' => '',
            'quantity_sent' => '',
            'quantity_returned' => '',
            'start_datetime'          => '',
            'start_with_buffer_datetime'          => '',
            'end_datetime' => '',
            'end_with_buffer_datetime' => '',
            'rental_duration' => '',
            'product_id' => '',
            'inventory_id' => '',
            'order_id' => '',
            'item_id' => '',
            'lang' => '',
            'created_at' => '',
            'updated_at' => '',
            'notes' => '',
            'block_by' => '',
            'delete_status' => '',
            'booking_status' => '',
            'is_booked' => ''
        );

        parent::__construct( $data );

        if ( $data instanceof BookingDataObject ) {
            $this->set_id( absint( $data->get_id() ) );
        } elseif ( is_numeric( $data ) ) {
            $this->set_id( $data );
        } elseif ( is_object( $data ) && ! empty( $data->booking_id ) ) {
            $this->set_id( $data->booking_id );
            unset( $data->icon ); // Icons are deprecated.
            $this->set_props( (array) $data );
            $this->set_object_read( true );
        } else {
            $this->set_object_read( true );
        }


        $this->data_store = \WC_Data_Store::load( 'sibooking-booking' );
        if ( $this->get_id() > 0 ) {
            $this->data_store->read( $this );
        }
    }

//    https://www.php.net/manual/en/language.oop5.overloading.php  https://stackoverflow.com/questions/251485/dynamic-class-method-invocation-in-php
    public function __call($name, $arguments) {
        //echo 'Method Name:' . $name . ' Arguments:' . implode(',', $arguments);
        //do a get
        if (preg_match('/^get_(.+)/', $name, $matches)) {
            $var_name = $matches[1];
            return $this->get_prop( $var_name );
        }
        //do a set
        if (preg_match('/^set_(.+)/', $name, $matches)) {
            $var_name = $matches[1];
            $this->set_prop( $var_name, $arguments[0] );
        }
    }


    /**
	|--------------------------------------------------------------------------
	| Getters
	|--------------------------------------------------------------------------
	|
	| Methods for getting data from the booking object.
	|
	*/



    public function get_start_datetime( $context = 'view' ) {
        return $this->get_prop( 'start_datetime', $context );
    }

    public function get_end_datetime( $context = 'view' ) {
        return $this->get_prop( 'end_datetime', $context );
    }

    /**
	|--------------------------------------------------------------------------
	| Setters
	|--------------------------------------------------------------------------
	*/


    public function set_start_datetime( $start ) {
        $this->set_prop( 'start_datetime', $start );
    }

    public function set_end_datetime( $end ) {
        $this->set_prop( 'end_datetime', $end );
    }


    // No save() override: WC_Data::save() writes through the data store and fires
    // WooCommerce's own woocommerce_before_ / woocommerce_after_{object_type}_object_save
    // (object_type sibooking-booking), as it does for every WooCommerce data object.

}
