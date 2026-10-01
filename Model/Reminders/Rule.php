<?php

namespace Sibooking\Model\Reminders;

use Sibooking\Vendor\Carbon\Carbon;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One reminder rule: a single row of one of the reminder repeaters, in the one shape
 * every kind shares (Rules::kinds()).
 *
 * The whole timing model is Rule::dueAt():
 *
 *     due = anchor -/+ amount * unit          (the kind's sign: minus for pickup and return)
 *     due = due->setTime( at_time )           (only when the unit is days and a time was set)
 *
 * Nothing else in the plugin is allowed to work out when a reminder is due; see
 * docs/rental-reminders-architecture.md section 4.
 */
class Rule {

	const KIND_PICKUP  = 'pickup';
	const KIND_RETURN  = 'return';

	const UNIT_DAYS  = 'days';
	const UNIT_HOURS = 'hours';

	/** @var string a kind (Rules::kinds()) */
	public $kind;

	/** @var int the repeater row index this rule came from (0 based) */
	public $index;

	/** @var bool */
	public $enabled;

	/** @var string a name the shop gave this rule, or '' */
	public $label;

	/** @var int how much time, in $unit */
	public $amount;

	/** @var string days|hours */
	public $unit;

	/** @var string 'H:i:s', or '' for "exactly at the offset" */
	public $atTime;

	public function __construct( $kind, $index, array $values ) {
		$this->kind    = $kind;
		$this->index   = (int) $index;
		$this->enabled = (bool) $values['enabled'];
		$this->label   = (string) $values['label'];
		$this->amount  = (int) $values['amount'];
		$this->unit    = $values['unit'];
		$this->atTime  = (string) $values['at_time'];
	}

	/** The bookings-table column this kind of reminder counts from. */
	public function anchorColumn() {
		$kind = Rules::kind( $this->kind );
		if ( $kind ) {
			return $kind['anchor'];
		}
		return self::KIND_PICKUP === $this->kind ? 'start_datetime' : 'end_datetime';
	}

	/** -1 when the reminder lands before the anchor, +1 when it lands after it. */
	public function sign() {
		$kind = Rules::kind( $this->kind );
		return $kind ? $kind['sign'] : -1;
	}

	/** Whether this kind is sent after its anchor has passed (a reminder about something late). */
	public function afterEvent() {
		$kind = Rules::kind( $this->kind );
		return $kind ? (bool) $kind['after_event'] : false;
	}

	/** Only the days unit can carry a time of day; see the architecture, section 4.2. */
	public function usesTimeOfDay() {
		return self::UNIT_DAYS === $this->unit && '' !== $this->atTime;
	}

	/**
	 * The moment this rule wants its reminder sent for a booking anchored at $anchor.
	 *
	 * @param string|\DateTimeInterface $anchor start_datetime or end_datetime, site time.
	 * @return Carbon
	 */
	public function dueAt( $anchor ) {
		$due = $anchor instanceof \DateTimeInterface
			? Carbon::instance( $anchor instanceof \DateTime ? $anchor : new \DateTime( $anchor->format( 'Y-m-d H:i:s' ) ) )
			: Carbon::parse( (string) $anchor );
		$due = $due->copy();

		if ( self::UNIT_HOURS === $this->unit ) {
			$due = $this->sign() < 0 ? $due->subHours( $this->amount ) : $due->addHours( $this->amount );
			return $due;
		}

		$due = $this->sign() < 0 ? $due->subDays( $this->amount ) : $due->addDays( $this->amount );

		if ( '' !== $this->atTime ) {
			list( $h, $i, $s ) = self::parseTime( $this->atTime );
			$due               = $due->setTime( $h, $i, $s );
		}

		return $due;
	}

	/** How wide the anchor window has to be, in hours, to be sure of catching this rule. */
	public function windowPaddingHours() {
		// a time of day can move the due moment up to a day either side of the plain offset
		return $this->usesTimeOfDay() ? 24 : 0;
	}

	/** The offset expressed in hours, for the SQL window. */
	public function offsetHours() {
		return self::UNIT_HOURS === $this->unit ? $this->amount : $this->amount * 24;
	}

	/** A name for order notes and the settings summary: the shop's label, or a generated one. */
	public function name() {
		if ( '' !== $this->label ) {
			return $this->label;
		}
		if ( self::UNIT_HOURS === $this->unit ) {
			return sprintf(
				/* translators: %d: a number of hours */
				_n( '%d hour', '%d hours', $this->amount, 'sales-igniter-rentals-bookings-lite' ),
				$this->amount
			);
		}
		return sprintf(
			/* translators: %d: a number of days */
			_n( '%d day', '%d days', $this->amount, 'sales-igniter-rentals-bookings-lite' ),
			$this->amount
		);
	}

	/** The human name of the kind, translated. */
	public function kindLabel() {
		switch ( $this->kind ) {
			case self::KIND_PICKUP:
				return __( 'Pickup reminder', 'sales-igniter-rentals-bookings-lite' );
			case self::KIND_RETURN:
				return __( 'Return reminder', 'sales-igniter-rentals-bookings-lite' );
		}
		$kind = Rules::kind( $this->kind );
		return $kind && '' !== $kind['note'] ? $kind['note'] : __( 'Reminder', 'sales-igniter-rentals-bookings-lite' );
	}

	/**
	 * ACF's time picker can be configured to return H:i:s, H:i or a display format;
	 * accept whatever is stored rather than depend on one setting surviving an edit.
	 *
	 * @return int[] [ hour, minute, second ]
	 */
	public static function parseTime( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return [ 0, 0, 0 ];
		}
		if ( preg_match( '/^(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(am|pm)?$/i', $value, $m ) ) {
			$h = (int) $m[1];
			$i = (int) $m[2];
			$s = isset( $m[3] ) && '' !== $m[3] ? (int) $m[3] : 0;
			if ( ! empty( $m[4] ) ) {
				$meridiem = strtolower( $m[4] );
				$h        = $h % 12;
				if ( 'pm' === $meridiem ) {
					$h += 12;
				}
			}
			return [ min( 23, $h ), min( 59, $i ), min( 59, $s ) ];
		}
		$time = strtotime( $value );
		if ( false === $time ) {
			return [ 0, 0, 0 ];
		}
		return [ (int) gmdate( 'G', $time ), (int) gmdate( 'i', $time ), (int) gmdate( 's', $time ) ];
	}
}
