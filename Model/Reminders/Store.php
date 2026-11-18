<?php

namespace Sibooking\Model\Reminders;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The reminder queue: one row per (kind, rule row, order, due moment), with a UNIQUE
 * key on exactly that.
 *
 * Idempotence lives here and nowhere else. queue() cannot create a second row for the
 * same reminder because the database will not let it, and claim() cannot hand the same
 * row to two processes because "UPDATE ... WHERE status='queued'" is atomic. A flag on
 * the order or the booking could do neither -- see the architecture, section 7.2.
 */
class Store {

	/** Bumped when the schema below changes. Deliberately independent of SIBOOKING_VERSION. */
	const DB_VERSION = '1';

	const OPTION_DB_VERSION = 'sibooking_reminders_db_version';

	const STATUS_QUEUED  = 'queued';
	const STATUS_SENDING = 'sending';
	const STATUS_SENT    = 'sent';
	const STATUS_SKIPPED = 'skipped';
	const STATUS_FAILED  = 'failed';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'sibooking_reminders';
	}

	public static function exists() {
		global $wpdb;
		$table = self::table();
		// Own table ({prefix}sibooking_reminders), which no WordPress API reads; prepared, and not cached because the queue changes as reminders go out.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/**
	 * Create the table if this site has not got this version of it yet.
	 *
	 * Gated on its own option rather than on sibooking_db_version, which is keyed to
	 * SIBOOKING_VERSION: a feature branch must not have to bump the plugin version to
	 * get its table, and a schema change here should not force a full dbDelta of the
	 * bookings table either.
	 */
	public static function maybe_install() {
		if ( get_option( self::OPTION_DB_VERSION ) === self::DB_VERSION && self::exists() ) {
			return false;
		}
		self::install();
		update_option( self::OPTION_DB_VERSION, self::DB_VERSION, false );
		return true;
	}

	/**
	 * At sibooking_loaded, on every request: maybe_install(), but a visitor's request (the
	 * storefront, its ajax calls, the REST API) trusts the version stamp and skips the
	 * `SHOW TABLES` that confirms the table is still there (1.0.27: one query on every page
	 * and every calendar refresh). A missing or older stamp installs on any request, as
	 * before; a table dropped behind a current stamp is put back on the next admin page,
	 * cron run or WP-CLI command, and before every sweep (Reminders::sweep() checks it).
	 *
	 * @return bool whether the table was installed
	 */
	public static function boot() {
		$confirm = ( is_admin() && ! wp_doing_ajax() ) || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
		if ( ! $confirm && get_option( self::OPTION_DB_VERSION ) === self::DB_VERSION ) {
			return false;
		}
		return self::maybe_install();
	}

	public static function install() {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( self::schema_sql() );
	}

	/** The queue table as dbDelta reads it; also what StoreSchemaTest runs twice. */
	public static function schema_sql() {
		global $wpdb;

		$collate = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : '';
		$table   = self::table();

		// dbDelta's rules: one definition per line, types in lowercase with their lengths and
		// exactly as the server reports them (anything else is "changed" on every run),
		// two spaces after PRIMARY KEY, KEY rather than INDEX, no backticks. The table is
		// the one DB_VERSION 1 created; only the spelling changed.
		$schema = "CREATE TABLE {$table} (
			reminder_id bigint(20) unsigned NOT NULL auto_increment,
			dedupe_key char(40) NOT NULL,
			reminder_kind varchar(20) NOT NULL,
			rule_index smallint(5) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NOT NULL,
			booking_ids text NULL,
			scheduled_for datetime NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'queued',
			sent_at datetime NULL,
			note varchar(191) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (reminder_id),
			UNIQUE KEY dedupe (dedupe_key),
			KEY sched (status, scheduled_for),
			KEY order_id (order_id)
		) {$collate};";

		return $schema;
	}

	/**
	 * The identity of a reminder. scheduled_for is part of it on purpose: a rental that
	 * moves gets a fresh reminder at its new time, which is what a customer who changed
	 * their booking needs. See the architecture, section 7.3.
	 */
	public static function dedupe_key( $kind, $ruleIndex, $orderId, $scheduledFor ) {
		return sha1( $kind . '|' . (int) $ruleIndex . '|' . (int) $orderId . '|' . $scheduledFor );
	}

	/**
	 * Write a queue row, unless it is already there.
	 *
	 * @return int the reminder_id of a row this call created, or 0 when the reminder
	 *             already existed (queued, sent, skipped -- all of them mean "not again").
	 */
	public static function queue( $kind, $ruleIndex, $orderId, $scheduledFor, array $bookingIds ) {
		global $wpdb;

		$table = self::table();
		$key   = self::dedupe_key( $kind, $ruleIndex, $orderId, $scheduledFor );
		$now   = current_time( 'mysql' );

		// INSERT IGNORE rather than a SELECT first: only the unique index can make
		// "exactly once" true, because any check-then-write has a race between the two.
		// Own table ({prefix}sibooking_reminders), which no WordPress API reads; prepared, and not cached because the queue changes as reminders go out.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i
					(dedupe_key, reminder_kind, rule_index, order_id, booking_ids, scheduled_for, status, created_at, updated_at)
				 VALUES (%s, %s, %d, %d, %s, %s, %s, %s, %s)", $table,
				$key,
				$kind,
				(int) $ruleIndex,
				(int) $orderId,
				implode( ',', array_map( 'intval', $bookingIds ) ),
				$scheduledFor,
				self::STATUS_QUEUED,
				$now,
				$now
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery

		return $wpdb->rows_affected > 0 ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Take ownership of a queued row. Exactly one caller can ever get a given row: the
	 * WHERE clause makes the read and the write one statement, so there is no window
	 * between "is it still queued" and "mark it mine".
	 *
	 * @return array|null the row, or null if somebody else has it / it is already done
	 */
	public static function claim( $id ) {
		global $wpdb;
		$table = self::table();

		// Own table ({prefix}sibooking_reminders), which no WordPress API reads; prepared, and not cached because the queue changes as reminders go out.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, updated_at = %s WHERE reminder_id = %d AND status = %s", $table,
				self::STATUS_SENDING,
				current_time( 'mysql' ),
				(int) $id,
				self::STATUS_QUEUED
			)
		);
		if ( 1 !== (int) $claimed ) {
			return null;
		}
		return \Sibooking\Model\DbRead::checked( 'Reminders\Store::claim', $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE reminder_id = %d", $table, (int) $id ), ARRAY_A ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	public static function mark( $id, $status, $note = '' ) {
		global $wpdb;
		$table = self::table();
		$data  = [
			'status'     => $status,
			'note'       => '' === $note ? null : substr( $note, 0, 191 ),
			'updated_at' => current_time( 'mysql' ),
		];
		if ( self::STATUS_SENT === $status ) {
			$data['sent_at'] = current_time( 'mysql' );
		}
		// Own table ({prefix}sibooking_reminders), which no WordPress API reads; prepared, and not cached because the queue changes as reminders go out.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $table, $data, [ 'reminder_id' => (int) $id ] );
	}

	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		// Own table ({prefix}sibooking_reminders), which no WordPress API reads; prepared, and not cached because the queue changes as reminders go out.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return \Sibooking\Model\DbRead::checked( 'Reminders\Store::get', $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE reminder_id = %d", $table, (int) $id ), ARRAY_A ) );
	}

	/** Queued rows that are due now or overdue, oldest first. */
	public static function due( $limit = 200 ) {
		global $wpdb;
		$table = self::table();
		// Own table ({prefix}sibooking_reminders), which no WordPress API reads; prepared, and not cached because the queue changes as reminders go out.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return \Sibooking\Model\DbRead::checked( 'Reminders\Store::due', $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE status = %s AND scheduled_for <= %s ORDER BY scheduled_for ASC LIMIT %d", $table,
				self::STATUS_QUEUED,
				current_time( 'mysql' ),
				(int) $limit
			),
			ARRAY_A
		) );
	}

	/** Queued rows due between now and $until, for handing to Action Scheduler. */
	public static function upcoming( $until, $limit = 500 ) {
		global $wpdb;
		$table = self::table();
		// Own table ({prefix}sibooking_reminders), which no WordPress API reads; prepared, and not cached because the queue changes as reminders go out.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return \Sibooking\Model\DbRead::checked( 'Reminders\Store::upcoming', $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE status = %s AND scheduled_for > %s AND scheduled_for <= %s ORDER BY scheduled_for ASC LIMIT %d", $table,
				self::STATUS_QUEUED,
				current_time( 'mysql' ),
				$until,
				(int) $limit
			),
			ARRAY_A
		) );
	}

	/**
	 * The numbers the settings summary shows. One indexed query, which is the whole
	 * reason the admin visibility in section 9 is cheap rather than a project.
	 *
	 * @return array{sent:int,skipped:int,next:?string}
	 */
	public static function stats( $days = 7 ) {
		global $wpdb;
		if ( ! self::exists() ) {
			return [
				'sent'    => 0,
				'skipped' => 0,
				'next'    => null,
			];
		}
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - $days * DAY_IN_SECONDS );

		// Own table ({prefix}sibooking_reminders), which no WordPress API reads; prepared, and not cached because the queue changes as reminders go out.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$sent    = (int) \Sibooking\Model\DbRead::checked( 'Reminders\Store::stats #1', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = %s AND sent_at >= %s", $table, self::STATUS_SENT, $since ) ) );
		$skipped = (int) \Sibooking\Model\DbRead::checked( 'Reminders\Store::stats #2', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = %s AND updated_at >= %s", $table, self::STATUS_SKIPPED, $since ) ) );
		$next    = \Sibooking\Model\DbRead::checked( 'Reminders\Store::stats #3', $wpdb->get_var( $wpdb->prepare( "SELECT MIN(scheduled_for) FROM %i WHERE status = %s AND scheduled_for >= %s", $table, self::STATUS_QUEUED, current_time( 'mysql' ) ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery

		return [
			'sent'    => $sent,
			'skipped' => $skipped,
			'next'    => $next ? (string) $next : null,
		];
	}

	/** Every row for an order, newest first. Used by tests and by support. */
	public static function forOrder( $orderId ) {
		global $wpdb;
		$table = self::table();
		// Own table ({prefix}sibooking_reminders), which no WordPress API reads; prepared, and not cached because the queue changes as reminders go out.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return \Sibooking\Model\DbRead::checked( 'Reminders\Store::forOrder', $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE order_id = %d ORDER BY reminder_id DESC", $table, (int) $orderId ), ARRAY_A ) );
	}
}
