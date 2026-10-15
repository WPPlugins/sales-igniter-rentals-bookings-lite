<?php

namespace Sibooking\Includes;

use Sibooking\Model\Bookings;
use Sibooking\Model\Reminders\Rule;
use Sibooking\Model\Reminders\Rules;
use Sibooking\Model\Reminders\Store;
use Sibooking\Vendor\Carbon\Carbon;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The reminder engine: sweep, queue, send.
 *
 * Three stages on purpose, because each one fails differently (see
 * docs/rental-reminders-architecture.md section 6):
 *
 *   sweep   hourly, one indexed query per rule, writes queue rows, sends nothing
 *   queue   {prefix}sibooking_reminders, UNIQUE on (kind, rule row, order, due moment)
 *   send    per row, at its own minute, claims the row and re-validates everything
 *
 * The horizon is deliberately short (75 minutes): nothing is queued for a booking
 * whose dates might still change next week, so almost nothing ever needs
 * invalidating, and the little that can go stale is caught by the re-validation in
 * send(). A queue row is a proposal, not a promise.
 */
class Reminders {

	const HOOK_SWEEP = 'sibooking_reminders_sweep';
	const HOOK_SEND  = 'sibooking_reminder_send';
	const GROUP      = 'sibooking-reminders';

	/** Default grace: how late a reminder may be and still go out. */
	const GRACE_HOURS = 24;

	/** Default horizon: one sweep interval plus slack for a late cron. */
	const LOOKAHEAD_MINUTES = 75;

	/** @var Bookings */
	public $bookings;

	public function __construct() {
		$this->bookings = new Bookings();
	}

	public function init() {
		add_action( 'sibooking_loaded', [ Store::class, 'maybe_install' ] );

		add_action( self::HOOK_SWEEP, [ $this, 'sweep' ] );
		add_action( self::HOOK_SEND, [ $this, 'send' ] );

		// The daily WP-Cron hooks keep their names: customers have real crontabs and
		// `wp cron event run` lines pointed at them. They now run the sweep for their
		// own kind, so a site without Action Scheduler degrades to today's behaviour
		// instead of stopping.
		add_action( 'sibooking_pickup_reminder', [ $this, 'sweep_pickup' ] );
		add_action( 'sibooking_return_reminder', [ $this, 'sweep_return' ] );
		// the daily hooks of kinds other plugins add, once they have all loaded
		add_action( 'plugins_loaded', [ $this, 'hook_daily_sweeps' ], 20 );
	}

	// ------------------------------------------------------------------ the sweep

	public function sweep_pickup() {
		$this->sweep( [ Rule::KIND_PICKUP ] );
	}

	public function sweep_return() {
		$this->sweep( [ Rule::KIND_RETURN ] );
	}

	/** Each added kind's daily WP-Cron hook runs the sweep for that kind. */
	public function hook_daily_sweeps() {
		foreach ( Rules::kinds() as $kind => $def ) {
			if ( '' === $def['cron'] || in_array( $kind, [ Rule::KIND_PICKUP, Rule::KIND_RETURN ], true ) ) {
				continue;
			}
			add_action( $def['cron'], function () use ( $kind ) {
				$this->sweep( [ $kind ] );
			} );
		}
	}

	/**
	 * Queue every reminder that comes due between (now - grace) and (now + lookahead),
	 * then dispatch what is already due and hand the rest to Action Scheduler.
	 *
	 * @param string[] $kinds restrict to these kinds, or [] for all
	 * @return int how many queue rows this sweep created
	 */
	public function sweep( $kinds = [] ) {
		Store::maybe_install();

		$kinds  = is_array( $kinds ) ? $kinds : [];
		$now    = $this->now();
		$window = $this->dueWindow( $now );
		$queued = 0;

		foreach ( Rules::all() as $rule ) {
			if ( $kinds && ! in_array( $rule->kind, $kinds, true ) ) {
				continue;
			}
			$queued += $this->sweepRule( $rule, $now, $window['from'], $window['to'] );
		}

		$this->dispatch( $window['to'] );

		return $queued;
	}

	/** @return int rows queued */
	private function sweepRule( Rule $rule, Carbon $now, Carbon $dueFrom, Carbon $dueTo ) {
		// due = anchor + sign*offset, so anchor = due - sign*offset. A time of day can
		// move the due moment up to a day either side of the plain offset, so the SQL
		// window is padded and dueAt() decides exactly, in PHP.
		$shift      = -$rule->sign() * $rule->offsetHours();
		$pad        = $rule->windowPaddingHours() + $this->anchorReach( $rule );
		$anchorFrom = $dueFrom->copy()->addHours( $shift )->subHours( $pad );
		$anchorTo   = $dueTo->copy()->addHours( $shift )->addHours( $pad );

		$rows = $this->bookings->getForReminderWindow(
			$rule->anchorColumn(),
			$anchorFrom->format( 'Y-m-d H:i:s' ),
			$anchorTo->format( 'Y-m-d H:i:s' )
		);

		$groups = [];
		foreach ( $rows as $row ) {
			$anchor = $this->anchorOf( $rule, $row );
			if ( '' === $anchor || 0 === strpos( $anchor, '0000-00-00' ) ) {
				continue;
			}
			// never queue a reminder about something that has already happened, unless
			// the kind is a reminder about exactly that (sent after its anchor)
			if ( ! $rule->afterEvent() && strtotime( $anchor ) <= $now->getTimestamp() ) {
				continue;
			}
			$due = $rule->dueAt( $anchor );
			if ( $due->lt( $dueFrom ) || $due->gt( $dueTo ) ) {
				continue;
			}
			$key = (int) $row['order_id'] . '|' . $due->format( 'Y-m-d H:i:s' );
			$groups[ $key ][] = $row;
		}

		$queued = 0;
		foreach ( $groups as $key => $rowset ) {
			list( $orderId, $due ) = explode( '|', $key, 2 );
			$id                    = Store::queue(
				$rule->kind,
				$rule->index,
				(int) $orderId,
				$due,
				array_map( 'intval', array_column( $rowset, 'booking_id' ) )
			);
			if ( ! $id ) {
				continue;
			}
			++$queued;
		}

		return $queued;
	}

	/**
	 * Send what is due, schedule what is imminent.
	 *
	 * Rows already due are sent inline so nothing is stranded when an Action Scheduler
	 * action is lost; rows due before the next sweep get their own action so an "N hours
	 * before" reminder lands on the minute rather than on the hour.
	 */
	private function dispatch( Carbon $until ) {
		foreach ( Store::due() as $row ) {
			$this->send( (int) $row['reminder_id'] );
		}

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		foreach ( Store::upcoming( $until->format( 'Y-m-d H:i:s' ) ) as $row ) {
			$args = [ (int) $row['reminder_id'] ];
			if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_SEND, $args, self::GROUP ) ) {
				continue;
			}
			as_schedule_single_action( $this->toTimestamp( $row['scheduled_for'] ), self::HOOK_SEND, $args, self::GROUP );
		}
	}

	// ------------------------------------------------------------------ the send

	/**
	 * Send one queued reminder, if the world still agrees it should go out.
	 *
	 * @param int $id reminder_id
	 * @return bool whether an email was sent
	 */
	public function send( $id ) {
		$row = Store::claim( $id );
		if ( ! $row ) {
			// somebody else has it, or it is already sent / skipped. This is the guard
			// that makes a double cron fire harmless.
			return false;
		}

		$decision = $this->evaluate( $row );

		if ( is_string( $decision ) ) {
			Store::mark( $id, Store::STATUS_SKIPPED, $decision );
			/**
			 * A reminder was not sent, and why.
			 *
			 * @since 1.0.5
			 *
			 * @param array  $row    the queue row
			 * @param string $reason a short machine-readable note
			 */
			do_action( 'sibooking_reminder_skipped', $row, $decision );
			return false;
		}

		list( $rule, $order, $items ) = $decision;

		/**
		 * An occurrence is due and fully validated, and its reminder is about to go out.
		 * Carries the same three arguments as `sibooking_reminder_sent`, in the same
		 * order, so a listener can be moved between the two by changing the hook name.
		 *
		 * This is the hook a second channel -- SMS, WhatsApp, a webhook -- listens on.
		 * `sibooking_reminder_sent` fires after `WC_Email::trigger()` has returned, so
		 * anything hanging off it can only ever *accompany* an email; a shop that turns
		 * the reminder email off silences the text with it. This one fires first, and
		 * before the email-channel checks, so a text can go out instead of an email.
		 *
		 * What a listener may rely on:
		 *
		 * - **`sibooking_reminder_should_send` has already been honoured.** It is the
		 *   last thing `evaluate()` consults, and a veto returns a skip reason, so a
		 *   suppressed occurrence is marked `skipped`, fires
		 *   `sibooking_reminder_skipped`, and never reaches this line. Quiet hours or
		 *   any other veto therefore silence every channel, not just the email. That
		 *   filter is the single place an occurrence is suppressed, by design: a
		 *   channel that wants to opt *itself* out should decline in its own listener
		 *   rather than veto the occurrence for everybody.
		 * - **Every other guard has run too**: the rule still exists and still puts a
		 *   reminder at exactly this moment, the order is live, the items are still
		 *   outstanding, the reminder is inside `sibooking_reminder_grace_hours`, and
		 *   a pickup/return reminder has not been overtaken by its own event.
		 * - **Exactly once per claimed occurrence**, the same guarantee
		 *   `sibooking_reminder_sent` gives. `Store::claim()` has already moved the row
		 *   out of `queued` under the UNIQUE `dedupe_key`, so a second sweep, a
		 *   duplicated Action Scheduler action or a concurrent request finds nothing to
		 *   claim and returns above. `$row['dedupe_key']` is a safe idempotency key for
		 *   a listener's own queue.
		 *
		 * What it may *not* rely on: **that an email follows.** Two ways it may not.
		 * The email-channel checks come after this action -- the `WC_Email` may be
		 * disabled or the order may have no billing address, in which case the row is
		 * marked `skipped` and `sibooking_reminder_skipped` fires with `email-disabled`
		 * / `no-recipient`. And `trigger()` may throw, in which case the row is marked
		 * `failed`. Either way the text has already gone. That is the intended trade:
		 * a customer told once by text has been told, whereas holding the text until
		 * the mail server answered would let an MTA outage silence the channel that was
		 * still working. `sibooking_reminder_sent` remains the hook for a listener that
		 * needs the email to have succeeded -- the two are the before and after of one
		 * send, not alternatives to hook together.
		 *
		 * @since 1.0.4
		 *
		 * @param array     $row   the queue row: `dedupe_key`, `reminder_kind`,
		 *                         `rule_index`, `order_id`, `booking_ids`, `scheduled_for`
		 * @param \WC_Order $order
		 * @param Rule      $rule
		 */
		do_action( 'sibooking_reminder_due', $row, $order, $rule );

		// The email channel's own conditions, deliberately checked *after* the action
		// above so that a shop with the reminder email switched off still reaches a
		// second channel. Nothing here is a property of the occurrence.
		$emailSkip = $this->emailSkipReason( $rule, $order );
		if ( $emailSkip ) {
			Store::mark( $id, Store::STATUS_SKIPPED, $emailSkip );
			do_action( 'sibooking_reminder_skipped', $row, $emailSkip );
			return false;
		}

		try {
			// emailSkipReason() has already established there is one and it is enabled.
			$this->email( $rule->kind )->trigger( $order->get_id(), $order, $items );
		} catch ( \Throwable $err ) {
			Store::mark( $id, Store::STATUS_FAILED, $err->getMessage() );
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error(
					sprintf( 'reminder %d (%s) failed: %s', (int) $id, $row['reminder_kind'], $err->getMessage() ),
					[ 'source' => 'sibooking-reminders' ]
				);
			}
			return false;
		}

		Store::mark( $id, Store::STATUS_SENT );

		$order->add_order_note(
			sprintf(
				/* translators: 1: the kind of reminder, e.g. "Pickup reminder"; 2: the name of the rule that sent it */
				__( '%1$s sent (%2$s).', 'sales-igniter-rentals-bookings-lite' ),
				$rule->kindLabel(),
				$rule->name()
			)
		);

		/**
		 * A reminder went out.
		 *
		 * @since 1.0.5
		 *
		 * @param array     $row   the queue row
		 * @param \WC_Order $order
		 * @param Rule      $rule
		 */
		do_action( 'sibooking_reminder_sent', $row, $order, $rule );

		return true;
	}

	/**
	 * Re-read everything and decide whether this queue row should still send.
	 *
	 * The row may have been written 75 minutes ago; by now the order could be
	 * cancelled, the dates moved, the kayak collected or the rule switched off.
	 *
	 * @return array{0:Rule,1:\WC_Order,2:array[]}|string the send payload, or a skip reason
	 */
	private function evaluate( array $row ) {
		$rule = Rules::find( $row['reminder_kind'], (int) $row['rule_index'] );
		if ( ! $rule ) {
			return 'rule-changed';
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $row['order_id'] ) : false;
		if ( ! $order instanceof \WC_Order ) {
			return 'order-not-live';
		}
		/**
		 * Order statuses a reminder is never sent for. "pending" is deliberately not
		 * in the list: shops that take payment on collection leave orders there.
		 *
		 * @since 1.0.5
		 *
		 * @param string[] $statuses
		 */
		$dead = apply_filters( 'sibooking_reminder_dead_order_statuses', [ 'cancelled', 'refunded', 'failed', 'trash', 'draft', 'checkout-draft' ] );
		if ( in_array( $order->get_status(), (array) $dead, true ) ) {
			return 'order-not-live';
		}

		$bookings = $this->bookings->getLiveBookingsForOrder( (int) $row['order_id'] );
		if ( ! $bookings ) {
			return 'booking-gone';
		}

		// only the rows this rule still puts at exactly this moment: a rental that moved
		// no longer belongs to this queue row, and the next sweep will queue a new one
		$items = [];
		foreach ( $bookings as $booking ) {
			$anchor = $this->anchorOf( $rule, (array) $booking );
			if ( '' === $anchor || 0 === strpos( $anchor, '0000-00-00' ) ) {
				continue;
			}
			if ( $rule->dueAt( $anchor )->format( 'Y-m-d H:i:s' ) === $row['scheduled_for'] ) {
				$items[] = $booking;
			}
		}
		if ( ! $items ) {
			return 'dates-changed';
		}

		/**
		 * The booking rows this reminder is about, narrowed by what is known about them.
		 * A plugin that records when rentals are handed over and brought back removes
		 * the rows already collected (a pickup reminder) or already back (the others);
		 * without one every row counts. An empty array skips the reminder with the
		 * kind's `done` note (already-collected / already-returned).
		 *
		 * @since 1.0.9
		 *
		 * @param array[]   $items the booking rows, as arrays
		 * @param Rule      $rule
		 * @param \WC_Order $order
		 */
		$items = apply_filters( 'sibooking_reminder_items', $items, $rule, $order );
		if ( ! is_array( $items ) || ! $items ) {
			$kind = Rules::kind( $rule->kind );
			return $kind ? $kind['done'] : 'already-returned';
		}

		$late = $this->lateness( $row['scheduled_for'] );
		if ( $late > $this->graceHours() * HOUR_IN_SECONDS ) {
			return 'too-late';
		}

		if ( ! $rule->afterEvent() ) {
			// "your rental starts tomorrow" delivered after it started is worse than silence
			$passed = true;
			foreach ( $items as $item ) {
				if ( strtotime( $this->anchorOf( $rule, (array) $item ) ) > $this->now()->getTimestamp() ) {
					$passed = false;
					break;
				}
			}
			if ( $passed ) {
				return 'event-passed';
			}
		}

		/**
		 * The last word before a reminder is sent. Return a non-empty string to skip
		 * it (the string is recorded as the reason); an SMS add-on's quiet hours hook
		 * here.
		 *
		 * @since 1.0.5
		 *
		 * @param bool|string $skip
		 * @param array       $row   the queue row
		 * @param \WC_Order   $order
		 * @param Rule        $rule
		 */
		$veto = apply_filters( 'sibooking_reminder_should_send', false, $row, $order, $rule );
		if ( is_string( $veto ) && '' !== $veto ) {
			return $veto;
		}

		return [ $rule, $order, $items ];
	}

	/**
	 * Why the *email* cannot go out, or '' if it can.
	 *
	 * Split out of evaluate() when `sibooking_reminder_due` was added: these two are
	 * conditions of the email channel, not of the occurrence, so they are checked
	 * after that action rather than before it. A shop that disables the reminder
	 * email still reaches an SMS add-on; the queue row is still marked skipped with
	 * the same two reasons it always recorded.
	 *
	 * @return string
	 */
	private function emailSkipReason( Rule $rule, \WC_Order $order ) {
		$email = $this->email( $rule->kind );
		if ( ! $email || ! $email->is_enabled() ) {
			return 'email-disabled';
		}
		if ( ! $order->get_billing_email() ) {
			return 'no-recipient';
		}
		return '';
	}

	// ------------------------------------------------------------------ helpers

	/** Seconds by which a scheduled moment is already in the past (0 when it is not). */
	private function lateness( $scheduledFor ) {
		return max( 0, $this->now()->getTimestamp() - strtotime( (string) $scheduledFor ) );
	}

	/**
	 * The moment a reminder about one booking counts from: its start (pickup reminders) or its
	 * end (the others), unless a plugin knows a better moment for that booking.
	 *
	 * @param Rule  $rule
	 * @param array $row a booking row
	 * @return string 'Y-m-d H:i:s', or '' when the row has none
	 */
	private function anchorOf( Rule $rule, array $row ) {
		$anchor = isset( $row[ $rule->anchorColumn() ] ) ? (string) $row[ $rule->anchorColumn() ] : '';
		if ( '' === $anchor || 0 === strpos( $anchor, '0000-00-00' ) ) {
			return $anchor;
		}
		/**
		 * The moment a reminder about this booking counts from. By default the booking's start
		 * for a pickup reminder and its end for the others; a plugin that plans when a rental
		 * actually leaves or comes back answers with that moment instead. Answer within
		 * `sibooking_reminder_anchor_reach` hours of the default, or the sweep will not find the
		 * booking in time.
		 *
		 * @since 1.0.17
		 *
		 * @param string $anchor 'Y-m-d H:i:s' (store time)
		 * @param array  $row    the booking row
		 * @param Rule   $rule
		 */
		$filtered = apply_filters( 'sibooking_reminder_anchor', $anchor, $row, $rule );
		return is_string( $filtered ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $filtered ) ? ( 16 === strlen( $filtered ) ? $filtered . ':00' : $filtered ) : $anchor;
	}

	/** Extra hours either side of the sweep's window (see `sibooking_reminder_anchor`). */
	private function anchorReach( Rule $rule ) {
		/**
		 * How far (in hours) a `sibooking_reminder_anchor` answer may sit from a booking's own
		 * start or end. The sweep looks that much further either side for bookings to remind
		 * about. 0 when nothing moves an anchor.
		 *
		 * @since 1.0.17
		 *
		 * @param int  $hours
		 * @param Rule $rule
		 */
		return max( 0, min( 24 * 90, (int) apply_filters( 'sibooking_reminder_anchor_reach', 0, $rule ) ) );
	}

	private function graceHours() {
		/**
		 * How late a reminder may be and still go out. This is also the bound that
		 * makes switching on a new rule safe: it can only ever affect reminders that
		 * came due within this window.
		 *
		 * @since 1.0.5
		 *
		 * @param float $hours
		 */
		return (float) apply_filters( 'sibooking_reminder_grace_hours', self::GRACE_HOURS );
	}

	private function dueWindow( Carbon $now ) {
		/**
		 * How far ahead the sweep queues, in minutes. Keeping this short is what
		 * bounds the number of pending Action Scheduler rows and what keeps almost
		 * everything from ever needing invalidation.
		 *
		 * @since 1.0.5
		 *
		 * @param int $minutes
		 */
		$lookahead = (int) apply_filters( 'sibooking_reminder_sweep_lookahead', self::LOOKAHEAD_MINUTES );

		return [
			'from' => $now->copy()->subMinutes( (int) round( $this->graceHours() * 60 ) ),
			'to'   => $now->copy()->addMinutes( max( 1, $lookahead ) ),
		];
	}

	/** Site time, like every other datetime in this plugin. */
	private function now() {
		return Carbon::parse( current_time( 'mysql' ) );
	}

	/** Site-time 'Y-m-d H:i:s' to the UTC timestamp Action Scheduler wants. */
	private function toTimestamp( $siteTime ) {
		return (int) strtotime( get_gmt_from_date( (string) $siteTime ) . ' +0000' );
	}

	/**
	 * The registered WC_Email instance for a reminder kind, so the shop's own subject,
	 * heading, content and enable switch are the ones that apply.
	 *
	 * @return \WC_Email|null
	 */
	public function email( $kind ) {
		$def = Rules::kind( $kind );
		if ( ! $def || '' === $def['email'] ) {
			return null;
		}

		if ( function_exists( 'WC' ) && WC()->mailer() ) {
			foreach ( WC()->mailer()->get_emails() as $email ) {
				if ( isset( $email->id ) && $email->id === $def['email'] ) {
					return $email;
				}
			}
		}

		$class = (string) $def['email_class'];
		return '' !== $class && class_exists( $class ) ? new $class() : null;
	}

	// ------------------------------------------------------------------ scheduling

	/** Register the hourly Action Scheduler sweep. Called from Includes\Cron. */
	public static function schedule() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_SWEEP, [], self::GROUP ) ) {
			return;
		}
		as_schedule_recurring_action( time() + 60, HOUR_IN_SECONDS, self::HOOK_SWEEP, [], self::GROUP );
	}

	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_SWEEP, [], self::GROUP );
			as_unschedule_all_actions( self::HOOK_SEND, null, self::GROUP );
		}
	}
}
