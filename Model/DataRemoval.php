<?php

namespace Sibooking\Model;

/**
 * "Delete all rental data when the plugin is deleted" (review finding BOOT-05, and
 * The owner's answer to §7 Q8: keep everything by default; deleting is a DOUBLE opt-in that
 * needs the confirmation typed).
 *
 * - Ticking the box alone does nothing. It is saved as on only with the exact phrase
 *   typed (self::PHRASE); anything else saves it as off and says why. Who switched it on
 *   and when is recorded, and shown on the Plugins screen and in System Status while it
 *   is on, so nobody deletes by accident weeks later.
 * - uninstall.php deletes data only when the stored record says on, confirmed with the
 *   phrase (isConfirmed()); `wp plugin uninstall` goes through the same file.
 * - The base data (bookings, reminders, the rental settings) is shared by this plugin and
 *   any plugin that carries its own copy of it (in its lib/sibookinglite/ folder): it is
 *   never removed while another copy is still installed. A plugin that carries a copy
 *   runs uninstall( 'bundle', $own ) from its own uninstall.php and names its own data in
 *   $own (tables, scheduled jobs, options, product meta); that goes with it.
 * - Scheduled jobs are removed on deactivation whatever this says (jobs()).
 * - Per site on a multisite network.
 *
 * Deliberately free of the rest of the plugin (only WordPress, $wpdb and, when present,
 * Action Scheduler): uninstall.php runs with the plugin not loaded.
 */
final class DataRemoval {

    const OPTION = 'sibooking_delete_data_on_uninstall';
    const PHRASE = 'DELETE RENTAL DATA';

    /** Lite's tables, without the prefix. */
    const BASE_TABLES = [ 'sibooking_bookings', 'sibooking_reminders' ];

    /** Action Scheduler groups and WP-Cron hooks. */
    const BASE_GROUPS = [ 'sibooking-reminders', 'sibooking' ];
    const BASE_HOOKS  = [ 'sibooking_pickup_reminder', 'sibooking_return_reminder' ];

    /** The shape of a deleting plugin's own data (see uninstall()). */
    const OWN = [ 'tables' => [], 'groups' => [], 'hooks' => [], 'options' => [], 'postmeta' => [] ];

    /** @return array{confirmed: bool, by: int, login: string, at: int}|null */
    public static function record() {
        $r = get_option( self::OPTION, null );
        return is_array( $r ) ? $r : null;
    }

    /** @return bool on, and switched on with the phrase typed */
    public static function isConfirmed() {
        $r = self::record();
        return $r && true === ( $r['confirmed'] ?? false ) && self::PHRASE === ( $r['phrase'] ?? '' );
    }

    /**
     * Switch it on with the typed phrase, or off.
     *
     * @param bool   $on    the box
     * @param string $typed what was typed in the confirmation field
     * @return true|\WP_Error an error (and off) when the box was ticked without the exact phrase
     */
    public static function save( $on, $typed, $userId ) {
        if ( ! $on ) {
            delete_option( self::OPTION );
            return true;
        }
        if ( self::PHRASE !== trim( (string) $typed ) ) {
            delete_option( self::OPTION );
            /* translators: %s: the confirmation phrase */
            return new \WP_Error( 'sibooking_data_removal_phrase', sprintf( __( 'Rental data will NOT be deleted: to switch this on, tick the box and type %s exactly.', 'sales-igniter-rentals-bookings-lite' ), self::PHRASE ) );
        }
        $user = get_userdata( (int) $userId );
        update_option( self::OPTION, [
            'confirmed' => true,
            'phrase'    => self::PHRASE,
            'by'        => (int) $userId,
            'login'     => $user ? (string) $user->user_login : '',
            'at'        => time(),
        ], false );
        return true;
    }

    /** One line for the Plugins screen and System Status. @return string '' while off */
    public static function warning() {
        $r = self::record();
        if ( ! self::isConfirmed() ) {
            return '';
        }
        return sprintf(
            /* translators: 1: user login, 2: date */
            __( 'Deleting this plugin will also delete all rental data: bookings, reminders, rental settings and product rental fields. Switched on by %1$s on %2$s under Rentals > Settings > Advanced.', 'sales-igniter-rentals-bookings-lite' ),
            $r['login'] ? $r['login'] : '#' . (int) $r['by'],
            wp_date( get_option( 'date_format' ), (int) $r['at'] )
        );
    }

    /* ---------------------------------------------------------------- jobs */

    /** $own with every key present and only strings in each list. */
    private static function own( array $own ) {
        $out = [];
        foreach ( self::OWN as $key => $none ) {
            $out[ $key ] = array_values( array_filter( (array) ( $own[ $key ] ?? [] ), 'is_string' ) );
        }
        return $out;
    }

    /**
     * Unschedule every job of the base, and the deleting or deactivated plugin's own
     * ($own groups and hooks). Deactivation always does this; the data stays.
     *
     * @param array $own see uninstall()
     */
    public static function jobs( array $own = [] ) {
        $own    = self::own( $own );
        $groups = array_merge( self::BASE_GROUPS, $own['groups'] );
        $hooks  = array_merge( self::BASE_HOOKS, $own['hooks'] );
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            foreach ( $groups as $group ) {
                as_unschedule_all_actions( '', [], $group );
            }
        }
        foreach ( $hooks as $hook ) {
            wp_unschedule_hook( $hook ); // every event of the hook, whatever its arguments
        }
        delete_option( 'sibooking_schedule_checked_at' );
    }

    /* ------------------------------------------------------------ uninstall */

    /**
     * May the base data go when $deleting is deleted? Not while another copy of the base
     * is still installed: another plugin's bundled copy when this plugin is deleted, this
     * plugin when a plugin carrying a copy is.
     *
     * @param string $deleting  'lite' (this plugin) | 'bundle' (a plugin carrying a copy)
     * @param string $pluginDir WP_PLUGIN_DIR (a test passes its own)
     * @return bool
     */
    public static function baseDataMayGo( $deleting, $pluginDir = null ) {
        $pluginDir = rtrim( null === $pluginDir ? WP_PLUGIN_DIR : $pluginDir, '/' );
        if ( 'lite' === $deleting ) {
            $copies = glob( $pluginDir . '/*/lib/sibookinglite/sales-igniter-rentals-bookings-lite.php' );
            return ! $copies;
        }
        foreach ( [ 'sales-igniter-rentals-bookings-lite/sales-igniter-rentals-bookings-lite.php', 'sales-igniter-rentals-bookings-lite/sibookinglite.php', 'sibookinglite/sibookinglite.php', 'sibookinglite/sales-igniter-rentals-bookings-lite.php' ] as $lite ) {
            if ( file_exists( $pluginDir . '/' . $lite ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether the shop's wording (Settings > Text) may go with the base data: the text library is shared with the
     * standalone add-ons, so it stays while another installed plugin carries a copy of it.
     *
     * @param string $pluginDir WP_PLUGIN_DIR (a test passes its own)
     * @return bool
     */
    public static function textDataMayGo( $pluginDir = null ) {
        $pluginDir = rtrim( null === $pluginDir ? WP_PLUGIN_DIR : $pluginDir, '/' );
        $own       = realpath( SIBOOKING_PLUGIN_ROOT );
        foreach ( (array) glob( $pluginDir . '/*/vendor-prefixed/salesigniter/text-overrides/load.php' ) as $copy ) {
            $root = realpath( dirname( $copy, 4 ) );
            if ( $root && $root !== $own && false === strpos( (string) $own, $root . '/' ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * What uninstall.php runs, per site of a network.
     *
     * @param string $deleting 'lite' (this plugin) | 'bundle' (a plugin carrying a copy of it)
     * @param array  $own      the deleting plugin's own data, removed with it: 'tables'
     *                         (without the prefix), 'groups' (Action Scheduler), 'hooks'
     *                         (WP-Cron), 'options' and 'postmeta' (LIKE patterns)
     * @return array[] per site: [ 'site' => id, 'removed' => bool, 'base' => bool ]
     */
    public static function uninstall( $deleting, array $own = [] ) {
        $out = [];
        if ( is_multisite() && function_exists( 'get_sites' ) ) {
            foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $siteId ) {
                switch_to_blog( $siteId );
                $out[] = [ 'site' => (int) $siteId ] + self::uninstallSite( $deleting, $own );
                restore_current_blog();
            }
            return $out;
        }
        $out[] = [ 'site' => get_current_blog_id() ] + self::uninstallSite( $deleting, $own );
        return $out;
    }

    /** @return array{removed: bool, base: bool} */
    private static function uninstallSite( $deleting, array $own ) {
        // the jobs go in any case: the plugin that ran them is gone
        self::jobs( $own );
        if ( ! self::isConfirmed() ) {
            return [ 'removed' => false, 'base' => false ];
        }
        $base = self::baseDataMayGo( $deleting );
        self::remove( [ 'own' => true, 'base' => $base ], [], $own );
        return [ 'removed' => true, 'base' => $base ];
    }

    /**
     * Remove the data. $target names the tables to work on (a test passes sandbox copies).
     *
     * @param array $what   [ 'base' => bool, 'own' => bool ]
     * @param array $target [ 'prefix', 'options', 'postmeta', 'usermeta', 'itemmeta' ]
     * @param array $own    the deleting plugin's own data (see uninstall())
     */
    public static function remove( array $what, array $target = [], array $own = [] ) {
        $own = self::own( $own );
        global $wpdb;
        $t = $target + [
            'prefix'   => $wpdb->prefix,
            'options'  => $wpdb->options,
            'postmeta' => $wpdb->postmeta,
            'usermeta' => $wpdb->usermeta,
            'itemmeta' => $wpdb->prefix . 'woocommerce_order_itemmeta',
        ];
        $mine   = ! empty( $what['own'] );
        $tables = array_merge( ! empty( $what['base'] ) ? self::BASE_TABLES : [], $mine ? $own['tables'] : [] );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own data on an uninstall the owner confirmed
        foreach ( $tables as $table ) {
            // Data removal the owner opted into (typed confirmation): drops the plugin's own tables and deletes only its own rows (sibooking_ prefix); prepared; nothing to cache.
            $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t['prefix'] . $table ) );
        }
        if ( ! empty( $what['base'] ) ) {
            // options: the plugin's own, its ACF settings, the reminder emails' settings, transients
            $option_likes = [ 'sibooking\_%', 'sibookinglite\_%', 'options\_sibooking\_%', '\_options\_sibooking\_%', 'woocommerce\_sibooking\_%', '\_transient\_sibooking%', '\_transient\_timeout\_sibooking%', '\_site\_transient\_sibooking%', '\_site\_transient\_timeout\_sibooking%', '\_transient\_sibookinglite%', '\_transient\_timeout\_sibookinglite%' ];
            // the shop's own wording (Settings > Text): only when no other plugin carries a copy of the text library
            if ( self::textDataMayGo() ) {
                $option_likes[] = 'salesigniter\_text\_%';
            }
            foreach ( $option_likes as $like ) {
                $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $t['options'], $like ) );
            }
            // product rental fields (ACF stores the value under the name and a key reference under _name)
            foreach ( [ 'sibooking\_%', '\_sibooking\_%', 'use\_default\_store\_closed\_days\_\_holidays', '\_use\_default\_store\_closed\_days\_\_holidays' ] as $like ) {
                $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $t['postmeta'], $like ) );
            }
            $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $t['usermeta'], 'sibooking\_%' ) );
            // the rental dates and party on order lines
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t['itemmeta'] ) ) ) {
                foreach ( [ 'sibooking-%', '\_sibooking-%', '\_sibooking\_%' ] as $like ) {
                    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $t['itemmeta'], $like ) );
                }
            }
        }
        if ( $mine ) {
            // the deleting plugin's own options and product meta (with the base kept, the
            // shared settings stay)
            foreach ( $own['options'] as $like ) {
                $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $t['options'], $like ) );
            }
            foreach ( $own['postmeta'] as $like ) {
                $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $t['postmeta'], $like ) );
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
    }
}
