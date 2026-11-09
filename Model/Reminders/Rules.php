<?php

namespace Sibooking\Model\Reminders;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the reminder repeaters off the settings options page and hands back Rule
 * objects, and knows the kinds of reminder there are.
 *
 * This is the only place that knows the ACF field names, and the only place that
 * knows about the shape those settings had before this feature existed. **There is
 * no data migration**: an install that saved plain integer day counts against
 * sibooking_days_before_return_reminder has no *_unit, *_enabled or *_at_time meta
 * rows at all, and the defaults below are exactly what those rows used to mean.
 * See docs/rental-reminders-architecture.md section 5 for why reading both shapes
 * beats rewriting the stored data.
 */
class Rules {

	/**
	 * kind => [ repeater field name, amount sub-field name, prefix of the sub-fields added
	 * in this release ]. The return amount name is the legacy one and must never change:
	 * a sub-field's name is the meta key of every value already stored under it.
	 */
	const REPEATERS = [
		Rule::KIND_PICKUP  => [
			'field'  => 'sibooking_pickup_reminder',
			'amount' => 'sibooking_pickup_reminder_amount',
			'prefix' => 'sibooking_pickup_reminder',
		],
		Rule::KIND_RETURN  => [
			'field'  => 'sibooking_return_reminder',
			'amount' => 'sibooking_days_before_return_reminder',
			'prefix' => 'sibooking_return_reminder',
		],
	];

	/**
	 * Every kind of reminder: kind => [
	 *   field, amount, prefix   the repeater it is configured in (see REPEATERS)
	 *   anchor                  start_datetime | end_datetime, the moment it counts from
	 *   sign                    -1 before the anchor, +1 after it
	 *   after_event             true when it is sent after its anchor has passed
	 *   done                    the skip note when none of its rows is left to remind about
	 *   email                   the WooCommerce email id it sends
	 *   email_class             that email's class, built when WooCommerce has not
	 *   cron                    the daily WP-Cron hook that runs its sweep
	 *   label, note, blurb      what the settings screen, an order note and the Emails
	 *                           section call it
	 *   subject, heading, body  its shipped wording (translated when read)
	 *   event                   true: an email its plugin sends when something happens, with
	 *                           no repeater and no timings (field and amount stay empty)
	 * ]
	 *
	 * @return array<string, array>
	 */
	public static function kinds() {
		$kinds = [
			Rule::KIND_PICKUP => self::REPEATERS[ Rule::KIND_PICKUP ] + [
				'anchor'      => 'start_datetime',
				'sign'        => -1,
				'after_event' => false,
				'done'        => 'already-collected',
				'email'       => 'sibooking_pickup',
				'email_class' => \Sibooking\Includes\Emails\Pickup::class,
				'cron'        => 'sibooking_pickup_reminder',
			],
			Rule::KIND_RETURN => self::REPEATERS[ Rule::KIND_RETURN ] + [
				'anchor'      => 'end_datetime',
				'sign'        => -1,
				'after_event' => false,
				'done'        => 'already-returned',
				'email'       => 'sibooking_reminder',
				'email_class' => \Sibooking\Includes\Emails\Reminder::class,
				'cron'        => 'sibooking_return_reminder',
			],
		];
		/**
		 * The kinds of reminder the engine sweeps, queues and sends. A plugin adds a kind
		 * with its own repeater, anchor, email and wording (see Rules::kinds() for the
		 * keys); the two here are always there. A kind with `event` true is an email the plugin
		 * sends itself when something happens: it needs no repeater, has no timings, and the
		 * engine only lists it in Rentals > Settings > Emails to be edited with the others.
		 *
		 * @since 1.0.9
		 *
		 * @param array $kinds kind => definition
		 */
		$filtered = apply_filters( 'sibooking_reminder_kinds', $kinds );
		$shape    = [
			'field' => '', 'amount' => '', 'prefix' => '', 'anchor' => 'end_datetime', 'sign' => -1, 'after_event' => false,
			'done' => 'already-returned', 'email' => '', 'email_class' => '', 'cron' => '', 'label' => '', 'note' => '', 'blurb' => '',
			'subject' => '', 'heading' => '', 'body' => '', 'event' => false,
		];
		$out = [];
		foreach ( is_array( $filtered ) ? $filtered : [] as $kind => $def ) {
			if ( ! is_string( $kind ) || ! preg_match( '/^[a-z][a-z0-9_]*$/', $kind ) || ! is_array( $def ) ) {
				continue;
			}
			if ( empty( $def['event'] ) && ( empty( $def['field'] ) || empty( $def['amount'] ) ) ) {
				continue;
			}
			$def           = array_intersect_key( $def + $shape, $shape );
			$def['anchor'] = 'start_datetime' === $def['anchor'] ? 'start_datetime' : 'end_datetime';
			$def['sign']   = (int) $def['sign'] > 0 ? 1 : -1;
			$out[ $kind ]  = $def;
		}
		foreach ( $kinds as $kind => $def ) {
			$out[ $kind ] = isset( $out[ $kind ] ) ? $out[ $kind ] : $def + $shape;
		}
		return $out;
	}

	/** One kind's definition (see kinds()), or null. */
	public static function kind( $kind ) {
		$kinds = self::kinds();
		return isset( $kinds[ $kind ] ) ? $kinds[ $kind ] : null;
	}

	/**
	 * Every configured rule, enabled ones only.
	 *
	 * @return Rule[]
	 */
	public static function all() {
		$rules = [];
		foreach ( array_keys( self::kinds() ) as $kind ) {
			foreach ( self::forKind( $kind ) as $rule ) {
				$rules[] = $rule;
			}
		}

		/**
		 * The rules the sweep will act on.
		 *
		 * A channel add-on (SMS, WhatsApp) adds or filters rules here rather than
		 * reading the repeaters itself.
		 *
		 * @since 1.0.5
		 *
		 * @param Rule[] $rules
		 */
		return apply_filters( 'sibooking_reminder_rules', $rules );
	}

	/**
	 * @param string $kind   a kind (see kinds())
	 * @param bool   $all    true to include rows whose per-row switch is off
	 * @return Rule[]
	 */
	public static function forKind( $kind, $all = false ) {
		$map = self::kind( $kind );
		if ( ! $map || ! empty( $map['event'] ) ) {
			return [];
		}
		$rules = [];

		foreach ( self::rows( $map['field'] ) as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$rule = self::fromRow( $kind, $index, $row, $map );
			if ( null === $rule ) {
				continue;
			}
			if ( ! $all && ! $rule->enabled ) {
				continue;
			}
			$rules[] = $rule;
		}

		return $rules;
	}

	/** One rule by kind and repeater row index, or null. Used when a queued row is sent. */
	public static function find( $kind, $index ) {
		foreach ( self::forKind( $kind ) as $rule ) {
			if ( $rule->index === (int) $index ) {
				return $rule;
			}
		}
		return null;
	}

	/**
	 * Turn one repeater row into a Rule, filling in everything a pre-update row does
	 * not have. A row with no amount at all is not a rule -- ACF leaves an empty row
	 * behind when somebody clicks "Add Row" and then saves.
	 *
	 * @return Rule|null
	 */
	private static function fromRow( $kind, $index, array $row, array $map ) {
		$amount = $row[ $map['amount'] ] ?? null;
		if ( null === $amount || '' === $amount || ! is_numeric( $amount ) ) {
			return null;
		}

		$unit = $row[ $map['prefix'] . '_unit' ] ?? '';
		if ( ! in_array( $unit, [ Rule::UNIT_DAYS, Rule::UNIT_HOURS ], true ) ) {
			// no stored unit: this row predates the setting, and it meant days
			$unit = Rule::UNIT_DAYS;
		}

		$enabled = $row[ $map['prefix'] . '_enabled' ] ?? null;
		// no stored switch: this row predates the setting, and it was on
		$enabled = ( null === $enabled || '' === $enabled ) ? true : (bool) $enabled;

		$atTime = (string) ( $row[ $map['prefix'] . '_at_time' ] ?? '' );
		if ( Rule::UNIT_HOURS === $unit ) {
			// "3 hours before, at 09:00" has no coherent meaning; the field is hidden
			// for hours in the admin, but a row edited before the unit was switched
			// can still carry one
			$atTime = '';
		}

		return new Rule(
			$kind,
			$index,
			[
				'enabled' => $enabled,
				'label'   => (string) ( $row[ $map['prefix'] . '_label' ] ?? '' ),
				'amount'  => max( 0, (int) $amount ),
				'unit'    => $unit,
				'at_time' => $atTime,
			]
		);
	}

	/**
	 * The raw repeater rows, through Model\Config: with SCF it asks get_field(), without it
	 * (SCF deactivated or mid-update) it reads the stored rows directly, so the reminders
	 * keep going out (review BOOT-04).
	 *
	 * @return array[]
	 */
	private static function rows( $field ) {
		$rows = \Sibooking\Model\Config::option( $field );
		return is_array( $rows ) ? array_values( $rows ) : [];
	}
}
