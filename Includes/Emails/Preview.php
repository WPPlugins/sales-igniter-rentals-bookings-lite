<?php

namespace Sibooking\Includes\Emails;

use Sibooking\Model\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce's email preview (WooCommerce > Settings > Emails, W-09): sample rental data for
 * the rental emails.
 *
 * The preview builds a dummy order that has no booking rows, so the reminders read "Your
 * rental ... starts on ." with {pickup}, {return} and {items} empty. Before the preview is
 * rendered, `woocommerce_prepare_email_for_preview` hands us the email: one that has a
 * `sibooking_preview()` method fills itself in. The reminders (Reminder, Pickup) take booking
 * rows for the dummy order's lines from rows() below; an add-on's email adds the method and
 * fills in what its own template reads (the same convention, so no add-on is named here).
 *
 * Nothing is saved: the rows live on the email object for the one render.
 */
class Preview {

	public function init() {
		add_filter( 'woocommerce_prepare_email_for_preview', [ $this, 'prepare' ] );
	}

	/**
	 * @param \WC_Email|mixed $email
	 * @return \WC_Email|mixed
	 */
	public function prepare( $email ) {
		if ( is_object( $email ) && method_exists( $email, 'sibooking_preview' ) ) {
			try {
				$email->sibooking_preview();
			} catch ( \Throwable $e ) {
				// a preview without sample data beats a settings screen that fails
				\Sibooking\Model\Log::warning( 'Email preview: sample data could not be set: ' . $e->getMessage(), [ 'email' => (string) ( $email->id ?? '' ) ] );
			}
		}
		return $email;
	}

	/** The sample rental's first moment: tomorrow at 09:00 (store time). */
	public static function start() {
		return Clock::now()->addDay()->setTime( 9, 0 )->format( 'Y-m-d H:i:s' );
	}

	/** The sample rental's last moment: four days from now at 17:00 (store time). */
	public static function end() {
		return Clock::now()->addDays( 4 )->setTime( 17, 0 )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Booking rows for an order's product lines, as the reminders receive them, each booked from
	 * start() to end(): product_id, quantity, start_datetime, end_datetime, item_id, and the
	 * line's name (the preview's dummy product is not a saved product, see MergeTags::productName()).
	 * A rental with no lines gets one sample line.
	 *
	 * @param \WC_Order|null $order
	 * @return array[]
	 */
	public static function rows( $order ) {
		$rows = [];
		$base = [
			'start_datetime'             => self::start(),
			'end_datetime'               => self::end(),
			'start_with_buffer_datetime' => self::start(),
			'end_with_buffer_datetime'   => self::end(),
			'item_id'                    => 0,
		];
		if ( $order instanceof \WC_Order ) {
			foreach ( $order->get_items() as $line ) {
				if ( $line instanceof \WC_Order_Item_Product ) {
					$rows[] = [
						'product_id' => (int) ( $line->get_variation_id() ? $line->get_variation_id() : $line->get_product_id() ),
						'quantity'   => max( 1, (int) $line->get_quantity() ),
						'name'       => (string) $line->get_name(),
					] + $base;
				}
			}
		}
		if ( ! $rows ) {
			$rows[] = [
				'product_id' => 0,
				'quantity'   => 1,
				'name'       => __( 'Sea Kayak', 'sales-igniter-rentals-bookings-lite' ),
			] + $base;
		}
		return $rows;
	}
}
