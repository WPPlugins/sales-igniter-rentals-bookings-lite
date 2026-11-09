<?php

namespace Sibooking\Admin;

use Sibooking\Model\Emails\Defaults;
use Sibooking\Model\Reminders\Rules;
use Sibooking\Model\Reminders\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The live "are my reminders actually working?" line at the bottom of the Emails tab
 * on the settings screen.
 *
 * Deliberately small: a shop owner needs to know that rules are configured, when the
 * next reminder goes out and that some have gone out recently. Every number here is
 * one indexed query against the reminder queue, which is why this falls out of the
 * idempotence record instead of being a feature of its own. A full history screen is
 * out of scope -- see docs/rental-reminders-architecture.md section 9.
 */
class RemindersSummary {

	/** The ACF message field in Model/ACF/group_61d2ba5188b94.json. */
	const FIELD_KEY = 'field_68cf0a1000031';

	public function init() {
		add_filter( 'acf/prepare_field/key=' . self::FIELD_KEY, [ $this, 'render' ] );
	}

	/**
	 * @param array|false $field
	 * @return array|false
	 */
	public function render( $field ) {
		if ( ! is_array( $field ) ) {
			return $field;
		}

		$field['message'] = $this->message();

		return $field;
	}

	public function message() {
		$counts = [];
		$total  = 0;
		foreach ( Rules::kinds() as $kind => $def ) {
			if ( ! empty( $def['event'] ) ) {
				continue; // sent when something happens: no reminder rule to count
			}
			$counts[ $kind ] = count( Rules::forKind( $kind ) );
			$total          += $counts[ $kind ];
		}

		if ( 0 === $total ) {
			return '<p>' . esc_html__( 'No rental reminders are configured yet. Add a row above to remind customers before a pickup or before a return.', 'sales-igniter-rentals-bookings-lite' ) . '</p>';
		}

		$lines = [];

		$parts = [];
		foreach ( $counts as $kind => $count ) {
			/* translators: 1: a kind of reminder, e.g. "Pickup reminder"; 2: how many of its rules are on */
			$parts[] = sprintf( __( '%1$s: %2$d', 'sales-igniter-rentals-bookings-lite' ), Defaults::label( $kind ), $count );
		}
		$lines[] = '<strong>' . esc_html(
			sprintf(
				/* translators: %d: how many reminder rules are switched on */
				_n( '%d reminder rule is active', '%d reminder rules are active', $total, 'sales-igniter-rentals-bookings-lite' ),
				$total
			)
		) . '</strong> — ' . esc_html( implode( ', ', $parts ) );

		$stats = Store::stats();

		if ( $stats['next'] ) {
			$lines[] = esc_html(
				sprintf(
					/* translators: %s: a date and time */
					__( 'Next reminder: %s.', 'sales-igniter-rentals-bookings-lite' ),
					\Sibooking\Model\UtilityDate::localizeDate( $stats['next'], true )
				)
			);
		} else {
			$lines[] = esc_html__( 'Nothing is queued to go out in the next hour.', 'sales-igniter-rentals-bookings-lite' );
		}

		$lines[] = esc_html(
			sprintf(
				/* translators: 1: number of reminders sent, 2: number of reminders skipped */
				__( 'Last 7 days: %1$d sent, %2$d skipped (cancelled orders, changed dates, rentals already collected or returned).', 'sales-igniter-rentals-bookings-lite' ),
				$stats['sent'],
				$stats['skipped']
			)
		);

		return '<p>' . implode( '<br/>', $lines ) . '</p>';
	}
}
