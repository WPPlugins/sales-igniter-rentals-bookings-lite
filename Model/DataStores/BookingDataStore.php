<?php

namespace Sibooking\Model\DataStores;

use Sibooking\Model\DataObjects\BookingDataObject;


defined( 'ABSPATH' ) || exit;

/**
 * Reference: wp-content/plugins/woocommerce/packages/woocommerce-admin/src/Notes/DataStore.php:6
 *
 * @deprecated 1.0.13 Nothing creates this store (DEAD-01); it bypasses the checked insert and its lock.
 *             Bookings are read and written through \Sibooking\Model\Bookings. It goes, with its
 *             `woocommerce_data_stores` registration, in a later release.
 */


    // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $wpdb repository for the plugin's own bookings table (legacy data store): table names come from $wpdb->prefix, every value goes through prepare(), and the rows change on every booking so they are not cached
class BookingDataStore extends \WC_Data_Store_WP implements \WC_Object_Data_Store_Interface {
    /**
     * Deprecated since 1.0.13: says so once per load (WP_DEBUG).
     */
    public function __construct() {
        _deprecated_class( __CLASS__, '1.0.13', '\Sibooking\Model\Bookings' );
    }

    /**
     * Method to create a new booking in the database.
     *
     *
     * @param BookingDataObject $booking
     */
    public function create( &$booking ) {
//        $date_created = time();
//        $booking->set_date_created( $date_created );

        global $wpdb;

        $booking_to_be_inserted = array(
            'quantity' => $booking->get_quantity(),
            'start_datetime'         => $booking->get_start_datetime(),
            'start_with_buffer_datetime' => $booking->get_start_with_buffer_datetime(),
            'end_datetime'         => $booking->get_end_datetime(),
            'end_with_buffer_datetime' => $booking->get_end_with_buffer_datetime(),
            'product_id' => $booking->get_product_id(),
            'order_id' => $booking->get_order_id(),
            'item_id' => $booking->get_item_id(),
            'is_booked' => $booking->get_is_booked(),

        );

        // Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
        $wpdb->insert( $wpdb->prefix . 'sibooking_bookings', $booking_to_be_inserted );
        $booking_id = $wpdb->insert_id;
        $booking->set_id( $booking_id );
        //$booking->save_meta_data();
        //$this->save_actions( $booking );
        $booking->apply_changes();
    }

    /**
     * Method to read a Booking.
     *
     * @param BookingDataObject $booking booking.
     * @throws \Exception Throws exception when invalid data is found.
     */
    public function read( &$booking ) {
        global $wpdb;

        $booking->set_defaults();
        $booking_row = false;

        $booking_id = $booking->get_id();
        if ( 0 !== $booking_id || '0' !== $booking_id ) {
            // Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
            $booking_row = \Sibooking\Model\DbRead::checked( 'DataStores\BookingDataStore::read', $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}sibooking_bookings WHERE booking_id = %d LIMIT 1",
                    $booking->get_id()
                )
            ) );
        }

        if ( 0 === $booking->get_id() || '0' === $booking->get_id() ) {
//            $this->read_actions( $booking );
            $booking->read_meta_data();
            $booking->set_object_read( true );

            /**
             * Fires when an admin booking is loaded.
             *
             * @since 1.0.2
             *
             * @param int $booking_id booking ID.
             */
            do_action( 'sibooking_booking_loaded', $booking );
        } elseif ( $booking_row ) {
            foreach($booking_row as $key=>$value){
                $methodname = 'set_' . $key;
                $booking->$methodname($value);
            }
            $booking->set_object_read( true );

            /**
             * Fires when an admin booking is loaded.
             *
             * @since 1.0.2
             *
             * @param int $booking_id Booking ID.
             */
            do_action( 'sibooking_booking_loaded', $booking );
        } else {
            throw new \Exception( esc_html__( 'Invalid booking', 'sales-igniter-rentals-bookings-lite' ) );
        }
    }

    /**
     * Updates a booking in the database.
     *
     * @param BookingDataObject $booking
     */
    public function update( &$booking ) {
        global $wpdb;

        if ( $booking->get_id() ) {
            $date_created           = $booking->get_date_created();
            $date_created_timestamp = $date_created->getTimestamp();
            $date_created_to_db     = gmdate( 'Y-m-d H:i:s', $date_created_timestamp );

            $date_reminder = $booking->get_date_reminder();
            if ( is_null( $date_reminder ) ) {
                $date_reminder_to_db = null;
            } else {
                $date_reminder_timestamp = $date_reminder->getTimestamp();
                $date_reminder_to_db     = gmdate( 'Y-m-d H:i:s', $date_reminder_timestamp );
            }


            // Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
            $wpdb->update(
                $wpdb->prefix . 'sibooking_bookings',
                array(
                    'name'          => $booking->get_name(),
                    'type'          => $booking->get_type(),
                    'locale'        => $booking->get_locale(),
                    'title'         => $booking->get_title(),
                    'content'       => $booking->get_content(),
                    'status'        => $booking->get_status(),
                    'source'        => $booking->get_source(),
                    'date_created'  => $date_created_to_db,
                    'date_reminder' => $date_reminder_to_db,
                    'is_snoozable'  => $booking->get_is_snoozable(),
                    'layout'        => $booking->get_layout(),
                    'image'         => $booking->get_image(),
                    'is_deleted'    => $booking->get_is_deleted(),
                ),
                array( 'booking_id' => $booking->get_id() )
            );
        }

        $booking->save_meta_data();
//        $this->save_actions( $booking );
        $booking->apply_changes();

        // Documented where it fires for every row: Model\Bookings::update().
        do_action( 'sibooking_booking_updated', $booking->get_id() );
    }

    /**
     * Deletes a note from the database.
     *
     * @param BookingDataObject  $booking Admin note.
     * @param array $args Array of args to pass to the delete method (not used).
     */
    public function delete( &$booking, $args = array() ) {
        $booking_id = $booking->get_id();
        if ( $booking_id ) {
            global $wpdb;
            // Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
            $wpdb->delete( $wpdb->prefix . 'sibooking_bookings', array( 'booking_id' => $booking_id ) );
            $booking->set_id( null );
        }

        /**
         * Fires when a booking is deleted.
         *
         * @since 1.0.2
         *
         * @param int $booking_id Booking ID.
         */
        do_action( 'sibooking_booking_deleted', $booking_id );
    }


    public function get_bookings_by_product_id(int $product_id, array $exclude_order_id = []) {
        global $wpdb;
        // one %d per id -- imploding first and passing the string to a single %d
        // cast it back to an int, so only the first order was ever excluded
        $exclude = array_values( array_map( 'intval', $exclude_order_id ) );
        if ( $exclude ) {
            // Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
            return \Sibooking\Model\DbRead::checked( 'DataStores\BookingDataStore::get_bookings_by_product_id #1', $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own bookings table, changes on every booking
                "SELECT start_with_buffer_datetime, end_with_buffer_datetime, quantity FROM %i AS bookings
                  WHERE bookings.product_id = %d AND bookings.is_booked = '1'
                    AND bookings.order_id NOT IN (" . implode( ',', array_fill( 0, count( $exclude ), '%d' ) ) . ')',
                array_merge( [ $wpdb->prefix . 'sibooking_bookings', $product_id ], $exclude )
            ) ) );
        }
        return \Sibooking\Model\DbRead::checked( 'DataStores\BookingDataStore::get_bookings_by_product_id #2', $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own bookings table, changes on every booking
            "SELECT start_with_buffer_datetime, end_with_buffer_datetime, quantity FROM %i AS bookings
              WHERE bookings.product_id = %d AND bookings.is_booked = '1'",
            $wpdb->prefix . 'sibooking_bookings',
            $product_id
        ) ) );
    }

    /**
     * Return an ordered list of notes.
     *
     * @param array $args Query arguments.
     * @return array An array of objects containing a note id.
     */
//    public function get_notes( $args = array() ) {
//        global $wpdb;
//
//        $defaults = array(
//            'per_page' => get_option( 'posts_per_page' ),
//            'page'     => 1,
//            'order'    => 'DESC',
//            'orderby'  => 'date_created',
//        );
//        $args     = wp_parse_args( $args, $defaults );
//
//        $offset        = $args['per_page'] * ( $args['page'] - 1 );
//        $where_clauses = $this->get_notes_where_clauses( $args );
//
//        $query = $wpdb->prepare(
//        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
//            "SELECT * FROM {$wpdb->prefix}sibooking_bookings WHERE 1=1{$where_clauses} ORDER BY {$args['orderby']} {$args['order']} LIMIT %d, %d",
//            $offset,
//            $args['per_page']
//        );
//
//        return $wpdb->get_results( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
//    }

    /**
     * Return a count of notes.
     *
     * @param string $type Comma separated list of note types.
     * @param string $status Comma separated list of statuses.
     * @return array An array of objects containing a note id.
     */
//    public function get_notes_count( $type = array(), $status = array() ) {
//        global $wpdb;
//
//        $where_clauses = $this->get_notes_where_clauses(
//            array(
//                'type'   => $type,
//                'status' => $status,
//            )
//        );
//
//        if ( ! empty( $where_clauses ) ) {
//            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
//            return $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sibooking_bookings WHERE 1=1{$where_clauses}" );
//        }
//
//        return $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sibooking_bookings" );
//    }

    /**
     * Parses the query arguments passed in as arrays and escapes the values.
     *
     * @param array      $args the query arguments.
     * @param string     $key the key of the specific argument.
     * @param array|null $allowed_types optional allowed_types if only a specific set is allowed.
     * @return array the escaped array of argument values.
     */
//    private function get_escaped_arguments_array_by_key( $args = array(), $key = '', $allowed_types = null ) {
//        $arg_array = array();
//        if ( isset( $args[ $key ] ) ) {
//            foreach ( $args[ $key ] as $args_type ) {
//                $args_type = trim( $args_type );
//                $allowed   = is_null( $allowed_types ) || in_array( $args_type, $allowed_types, true );
//                if ( $allowed ) {
//                    $arg_array[] = sprintf( "'%s'", esc_sql( $args_type ) );
//                }
//            }
//        }
//        return $arg_array;
//    }

    /**
     * Return where clauses for getting notes by status and type. For use in both the count and listing queries.
     *
     *  @param array $args Array of args to pass.
     * @return string Where clauses for the query.
     */
//    public function get_notes_where_clauses( $args = array() ) {
//        $where_type_array = $this->get_escaped_arguments_array_by_key( $args, 'type', $allowed_types );
//
//        $allowed_statuses   = Note::get_allowed_statuses();
//        $where_status_array = $this->get_escaped_arguments_array_by_key( $args, 'status', $allowed_statuses );
//
//        $escaped_is_deleted = '';
//        if ( isset( $args['is_deleted'] ) ) {
//            $escaped_is_deleted = esc_sql( $args['is_deleted'] );
//        }
//
//        $where_name_array   = $this->get_escaped_arguments_array_by_key( $args, 'name' );
//        $where_source_array = $this->get_escaped_arguments_array_by_key( $args, 'source' );
//
//        $escaped_where_types  = implode( ',', $where_type_array );
//        $escaped_where_status = implode( ',', $where_status_array );
//        $escaped_where_names  = implode( ',', $where_name_array );
//        $escaped_where_source = implode( ',', $where_source_array );
//        $where_clauses        = '';
//
//        if ( ! empty( $escaped_where_types ) ) {
//            $where_clauses .= " AND type IN ($escaped_where_types)";
//        }
//
//        if ( ! empty( $escaped_where_status ) ) {
//            $where_clauses .= " AND status IN ($escaped_where_status)";
//        }
//
//        if ( ! empty( $escaped_where_names ) ) {
//            $where_clauses .= " AND name IN ($escaped_where_names)";
//        }
//
//        if ( ! empty( $escaped_where_source ) ) {
//            $where_clauses .= " AND source IN ($escaped_where_source)";
//        }
//
//        $where_clauses .= $escaped_is_deleted ? ' AND is_deleted = 1' : ' AND is_deleted = 0';
//
//        /**
//         * Filter the notes WHERE clause before retrieving the data.
//         *
//         * Allows modification of the notes select criterial.
//         *
//         * @param string $where_clauses The generated WHERE clause.
//         * @param array  $args          The original arguments for the request.
//         */
//        return apply_filters( 'woocommerce_booking_where_clauses', $where_clauses, $args );
//    }

    /**
     * Find all the notes with a given name.
     *
     * @param string $name Name to search for.
     * @return array An array of matching note ids.
     */
//    public function get_notes_with_name( $name ) {
//        global $wpdb;
//        return $wpdb->get_col(
//            $wpdb->prepare(
//                "SELECT booking_id FROM {$wpdb->prefix}sibooking_bookings WHERE name = %s ORDER BY booking_id ASC",
//                $name
//            )
//        );
//    }
}
