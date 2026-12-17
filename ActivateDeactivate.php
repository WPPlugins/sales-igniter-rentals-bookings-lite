<?php

namespace Sibooking;

use Sibooking\Includes\FieldGroups;
use Sibooking\Includes\Cron;

/**
 * Activate and deactive method of the plugin and relates.
 */
class ActivateDeactivate {


    /**
     * Short Description. (use period)
     *
     * Long Description.
     *
     */
    public static function activate() {
        // before anything writes the stamps it reads: on for a new store only
        \Sibooking\Model\SameDates::seed();
        self::create_tables();
        (new Cron())->register_cron_tasks();

        // Consumed by FieldGroups::apply_default_settings_once() on the next acf/init
        // (ACF's own local JSON sync hasn't necessarily run yet within this
        // same activation request, so the write is deferred rather than
        // attempted here).
        update_option(FieldGroups::APPLY_DEFAULTS_FLAG, '1');

        // a new install gets the Quick Tour once (an update never runs this)
        \Sibooking\Admin\QuickTour::mark_first_run();
    }


    /**
     * Create custom tables
     *
     * @return void
     */
    public static function create_tables()
    {
        global $wpdb;

        $collate = '';

        if ($wpdb->has_cap('collation')) {
            $collate = $wpdb->get_charset_collate();
        }

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        dbDelta(self::dbdelta_sql($collate));

        // The reminder queue. It carries its own schema-version option rather than
        // riding on sibooking_db_version, so a release that only changes this table
        // does not force a dbDelta of the bookings table (and a branch that adds it
        // does not have to bump the plugin version to reach an existing install).
        \Sibooking\Model\Reminders\Store::maybe_install();

        /**
         * The base table exists: add-ons create theirs (send / return / serials) here.
         *
         * @since 1.0.2
         *
         * @param string $collate the charset/collation clause to append
         */
        do_action( 'sibooking_create_tables', $collate );
    }

    /**
     * Bumped whenever schema_sql() changes. The stamp is "<plugin version>-<schema
     * version>", so a schema change reaches a site without waiting for a version bump
     * and a version bump still re-runs dbDelta.
     *
     * 2: bookings.variation_id (review DATA-03).
     * 3: created_at datetime NULL (was a timestamp defaulting to 0, which only works with
     *    the strict SQL modes off) and tinyint(1) for the two flags (`boolean` never matched
     *    what MySQL reports, so dbDelta re-altered both columns on every upgrade) (DATA-07).
     *    The integer columns are written as MySQL reports them (bigint(20)), for the same
     *    reason: dbDelta re-altered every one of them on MariaDB and MySQL 5.7.
     * 4: bookings.nightly -- the row was written under the stay-of-nights rule (its check-out
     *    day free, Model\Stay); 0 for every row written before, which is what they are.
     */
    const SCHEMA_VERSION = '4';

    /** @return string the stamp `sibooking_db_version` holds once the tables are in place */
    public static function schema_stamp() {
        return SIBOOKING_VERSION . '-' . self::SCHEMA_VERSION;
    }

    /**
     * The base plugin's table, as dbDelta reads it (one definition per line). Also what
     * Model\Schema checks the database against before it stamps the upgrade as done.
     *
     * `variation_id` (DATA-03): `product_id` stays the product a line belongs to (the
     * parent of a variation, as every writer has always stored it); the variation is
     * its own column, 0 for a simple product. Model\StockPool decides which rows share
     * a pool of stock.
     *
     * @param string $collate
     * @return string
     */
    public static function schema_sql($collate = '')
    {
        global $wpdb;
        return "CREATE TABLE {$wpdb->prefix}sibooking_bookings (
                booking_id bigint(20) unsigned NOT NULL auto_increment,
                quantity bigint(20) DEFAULT 0,
                quantity_sent bigint(20) DEFAULT 0,
                quantity_returned bigint(20) DEFAULT 0,
                start_datetime datetime NULL,
                start_with_buffer_datetime datetime NULL,
                end_datetime datetime NULL,
                end_with_buffer_datetime datetime NULL,
                rental_duration varchar(200) NULL,
                product_id bigint(20) unsigned NULL,
                variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
                inventory_id bigint(20) unsigned NULL,
                order_id bigint(20) unsigned NULL,
                item_id bigint(20) unsigned NULL,
                lang varchar(200) NOT NULL DEFAULT 'en',
                created_at datetime NULL,
                updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                notes varchar(200) NULL,
                block_by enum('FRONTEND_ORDER','BACKEND_ORDER','CUSTOM') NOT NULL DEFAULT 'CUSTOM',
                delete_status tinyint(1) NOT NULL DEFAULT 0,
                is_booked tinyint(1) DEFAULT 1,
                nightly tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (booking_id),
                KEY start_datetime (start_datetime),
                KEY start_with_buffer_datetime (start_with_buffer_datetime),
                KEY end_datetime (end_datetime),
                KEY end_with_buffer_datetime (end_with_buffer_datetime),
                KEY product_id (product_id),
                KEY order_id (order_id),
                KEY item_id (item_id),
                KEY product_window (product_id, start_with_buffer_datetime, end_with_buffer_datetime)
						) $collate;";
    }



    /**
     * schema_sql() as dbDelta is handed it. dbDelta lowercases the type it reads from the
     * query and compares it with the type the server reports, which keeps the capitals of
     * an enum's values -- so block_by would be "changed" (an ALTER TABLE ... CHANGE COLUMN
     * of the whole table) on every run, however it is written. Where the column exists it
     * is left out: dbDelta never drops a column it is not shown, and block_by has had the
     * same three values since the first release. A new table gets the full definition.
     *
     * @param string $collate
     * @return string
     */
    public static function dbdelta_sql($collate = '')
    {
        global $wpdb;
        return self::without_existing_enum(self::schema_sql($collate), $wpdb->prefix . 'sibooking_bookings');
    }

    /**
     * $sql without the block_by line when $table already has that column (see dbdelta_sql()).
     *
     * @param string $sql   a CREATE TABLE statement for $table
     * @param string $table
     * @return string
     */
    public static function without_existing_enum($sql, $table)
    {
        // Model\Schema reads the live table the way dbDelta does ("table" or "table.column" when missing)
        $missing = \Sibooking\Model\Schema::missing($sql);
        $exists  = !in_array($table, $missing, true) && !in_array($table . '.block_by', $missing, true);
        return $exists ? (string) preg_replace('/^[ \t]*block_by enum\(.*\R/m', '', $sql) : $sql;
    }

    /**
     * Deactivation removes the scheduled jobs, never the data (review finding BOOT-05;
     * deleting data is the double opt-in of Model\DataRemoval, run by uninstall.php).
     */
    public static function deactivate() {
        (new Cron())->deregister_cron_tasks();
        \Sibooking\Model\DataRemoval::jobs();
    }

    /**
     * Run the table schema through dbDelta once per schema stamp. Activation is the only
     * other place create_tables() runs, and a plugin update never re-activates, so
     * without this a new column or index never reaches an existing site.
     *
     * Through Model\Schema (review BOOT-03): never in a storefront request (those queue
     * the background run), under a lock, and stamped only once every column and index
     * of schema_sql() is really there.
     *
     * @param bool $force run now whatever the request
     * @return bool true when the tables are in place
     */
    public static function maybe_upgrade_tables($force = false) {
        return \Sibooking\Model\Schema::ensure(
            'lite',
            'sibooking_db_version',
            self::schema_stamp(),
            static function () {
                // before the stamp is written (a store without one is new: same dates on)
                \Sibooking\Model\SameDates::seed();
                self::create_tables();
                \Sibooking\Model\Bookings::resetColumns();
                // one-time repairs that ride on the first load of a new version
                \Sibooking\Model\Emails\SlashRepair::run_once();
            },
            static function () {
                return self::schema_sql();
            },
            (bool) $force
        );
    }
}
