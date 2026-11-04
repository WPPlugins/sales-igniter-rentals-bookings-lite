<?php

namespace Sibooking\Includes;

use Sibooking\Model\AdminAlerts;
use Sibooking\Model\Log;
use Sibooking\Model\Overbooking;

defined( 'ABSPATH' ) || exit;

/**
 * The pay link of an unpaid order checks that its rentals are still free before any gateway runs (MVP-12).
 *
 * A failed (or a released pending) order no longer holds its units: Order::sync_bookings_with_order_status()
 * releases its booking rows, and other orders may book them meanwhile. Its pay link still worked: the
 * customer paid and MVP-04's check (Order::rebook()) could only flag the order afterwards. Now the
 * released rows are checked as they would come back (Overbooking::restoreShortfalls(), the same count
 * rebook() makes once they are live) and, when the stock cannot cover them, the payment is refused with
 * "<item> is no longer available for <dates>. Please contact us.":
 *
 * - the order-pay page (`before_woocommerce_pay_form`): the notice replaces the payment form, so no
 *   gateway form or script is drawn at all (WooPayments, Stripe and PayPal Payments mount on that form;
 *   WooCommerce's own order-pay code prints an exception thrown here instead of the form);
 * - the classic pay form posted anyway (`woocommerce_before_pay_action`): an error notice, and
 *   WC_Form_Handler::pay_action() calls the gateway only while there is none;
 * - the Store API's pay-for-order route, POST /wc/store/v1/checkout/{id}, used by the block order-pay
 *   and the express buttons on the pay page (`woocommerce_checkout_validate_order_before_payment`): a
 *   400 before process_payment(). The same validation runs for the block checkout's own order, whose
 *   released rows (a retried failed order) are checked the same way; a new order has none.
 *
 * The order stays unpaid. Each new refusal adds a private order note, raises the "booking-clash" staff
 * alert and logs; the same refusal repeated (the customer reloads the page) adds nothing more. Rows the
 * order still holds are its own units and are never refused, unless the order is flagged as a double
 * booking that still stands (Lite 1.0.22, the overbook gap: Overbooking::standing(), a line saved over
 * the stock without an overbooking anyone confirmed, a checkout race, a reopened order; never a staff
 * override): then the same refusal, until staff fix the line (Edit dates to a free time, Swap item) or
 * the other booking lets go of the unit. Once paid by other means, rebook() checks again (the fallback).
 */
class PayAvailability {

	/** Order meta: the shortfall last reported for this order (one note per refusal, not per page view). */
	const REFUSED_META = '_sibooking_pay_refused';

	public function init() {
		add_action( 'before_woocommerce_pay_form', [ $this, 'pay_page' ], 1, 1 );
		add_action( 'woocommerce_before_pay_action', [ $this, 'pay_action' ], 1, 1 );
		add_action( 'woocommerce_checkout_validate_order_before_payment', [ $this, 'store_api' ], 10, 2 );
	}

	/**
	 * The order-pay page: thrown, so WooCommerce prints the message where the form would be.
	 *
	 * @param \WC_Order $order
	 * @throws \Exception when the rentals are no longer free
	 */
	public function pay_page( $order ) {
		$message = $this->refusal( $order );
		if ( '' !== $message ) {
			throw new \Exception( esc_html( $message ) );
		}
	}

	/**
	 * The classic pay form, posted: an error notice keeps the gateway from running.
	 *
	 * @param \WC_Order $order
	 */
	public function pay_action( $order ) {
		$message = $this->refusal( $order );
		if ( '' !== $message ) {
			wc_add_notice( esc_html( $message ), 'error' );
		}
	}

	/**
	 * The Store API (block order-pay, express buttons on the pay page): an error turns into a 400.
	 *
	 * @param \WC_Order $order
	 * @param \WP_Error $errors
	 */
	public function store_api( $order, $errors ) {
		$message = $this->refusal( $order );
		if ( '' !== $message && $errors instanceof \WP_Error ) {
			$errors->add( 'sibooking_unavailable', $message );
		}
	}

	/**
	 * The refusal for paying this order now, '' when nothing stands in the way.
	 *
	 * @param mixed $order
	 * @return string
	 */
	private function refusal( $order ) {
		if ( ! $order instanceof \WC_Order || ! $order->get_id() || ! $order->needs_payment() ) {
			return '';
		}
		$shorts   = Overbooking::restoreShortfalls( $order );
		$standing = $shorts ? [] : Overbooking::standing( $order );
		if ( ! $shorts && ! $standing ) {
			return '';
		}
		$shorts = $shorts ? $shorts : $standing;
		$parts = [];
		foreach ( $shorts as $short ) {
			$item = ! empty( $short['item'] ) ? $order->get_item( (int) $short['item'] ) : null;
			$line = $item instanceof \WC_Order_Item_Product && '' !== (string) $item->get_meta( 'sibooking-from' )
				? [ 'from' => (string) $item->get_meta( 'sibooking-from' ), 'to' => (string) $item->get_meta( 'sibooking-to' ) ]
				: [ 'from' => (string) $short['start'], 'to' => (string) $short['end'] ];
			$parts[] = sprintf(
				/* translators: 1: product name, 2: rental dates */
				__( '%1$s is no longer available for %2$s. Please contact us.', 'sales-igniter-rentals-bookings-lite' ),
				$item ? $item->get_name() : $short['name'],
				CartAvailability::period( $line )
			);
		}
		$this->report( $order, $shorts, (bool) $standing );
		return implode( ' ', array_values( array_unique( $parts ) ) );
	}

	/**
	 * A private note, the staff alert and a log line, once per refusal.
	 *
	 * @param \WC_Order $order
	 * @param array[]   $shorts
	 * @param bool      $standing a double booking that still stands (Overbooking::standing()), not released rows
	 */
	private function report( \WC_Order $order, array $shorts, $standing = false ) {
		$what = implode( ' ', array_column( $shorts, 'text' ) );
		if ( (string) $order->get_meta( self::REFUSED_META ) === md5( $what ) ) {
			return;
		}
		$order->update_meta_data( self::REFUSED_META, md5( $what ) );
		$order->save_meta_data();
		$note = $standing
			/* translators: %s: what is over the stock, e.g. "Kayak: 1 needed, 0 free. Booked (turnover included): Fri 20 Nov → Sun 22 Nov." */
			? __( 'Payment refused on the pay link: %s The order is flagged as a double booking. The order stays unpaid; fix the line first (Edit dates to a free time, or Swap item to a free unit), then the customer can pay.', 'sales-igniter-rentals-bookings-lite' )
			/* translators: %s: what is no longer free, e.g. "Kayak: 1 needed, 0 free. Booked (turnover included): Fri 20 Nov → Sun 22 Nov." */
			: __( 'Payment refused on the pay link: %s Other orders booked the units after this order released them. The order stays unpaid; contact the customer to change the dates, or free a unit.', 'sales-igniter-rentals-bookings-lite' );
		$order->add_order_note( sprintf( $note, $what ) );
		AdminAlerts::raise( 'booking-clash', sprintf(
			/* translators: %s: order number */
			__( 'The customer of order #%s tried to pay, but its rentals are no longer available. The payment was refused; see the order note.', 'sales-igniter-rentals-bookings-lite' ),
			$order->get_order_number()
		) );
		Log::warning( 'A payment was refused: the order\'s rentals are no longer available', [ 'order' => (int) $order->get_id(), 'what' => $what ] );
	}
}
