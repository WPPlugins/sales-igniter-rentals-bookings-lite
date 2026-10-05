<?php

namespace Sibooking\Model;

/**
 * One migration runner for the base plugin and its add-ons (review finding BOOT-03).
 *
 * A step is a numbered, idempotent piece of upgrade work: `register( $plugin, $id,
 * $callback, $description )`. The callback returns
 *   - true      done (recorded, never run again),
 *   - false     more to do: a batched step that stopped at its batch size; it is
 *               called again in the same run while the time budget lasts, and in the
 *               next run otherwise,
 *   - WP_Error  failed (recorded with the message, retried after an hour);
 * and a throw counts as a failure. Steps run in id order within a plugin, and a
 * plugin's later steps wait while an earlier one is unfinished.
 *
 * Where it runs: never in a storefront request. A storefront request that notices
 * pending work only queues an Action Scheduler async action (`sibooking_run_migrations`);
 * an admin page load (not AJAX), that action, or WP-CLI (`wp eval 'Sibooking\Model\Migrations::run();'`)
 * does the work, one runner at a time: an add_option() mutex with an expiry, so a
 * crashed run cannot hold the lock for ever.
 *
 * State: one small autoloaded option per plugin, `sibooking_migrations_<plugin>`, with
 * the completed step ids and the failures. Deciding that nothing is pending costs no
 * query beyond that option. Each step's result is logged (Model\Log).
 *
 * Add-ons register on the `sibooking_register_migrations` action, which fires once,
 * the first time the runner is asked anything.
 */
final class Migrations {

    const HOOK         = 'sibooking_run_migrations';
    const GROUP        = 'sibooking';
    const LOCK         = 'sibooking_migration_lock';
    const LOCK_SECONDS = 600;
    const STATE_PREFIX = 'sibooking_migrations_';
    const RETRY_AFTER  = HOUR_IN_SECONDS;

    /** @var array<string, array<string, array{callback: callable, description: string}>> */
    private static $steps = [];

    /** @var bool */
    private static $collected = false;

    public function init() {
        add_action( 'admin_init', [ $this, 'run_on_admin' ], 1 );
        add_action( self::HOOK, [ __CLASS__, 'run' ] );
        add_action( 'init', [ $this, 'queue_if_pending' ], 99 );
    }

    /**
     * @param string   $plugin      'lite', or an add-on's slug
     * @param string   $id          sortable, e.g. '2026-09-27-01-send-return-site-time'
     * @param callable $callback    returns true | false | WP_Error, see the class docblock
     * @param string   $description one line for the log and System Status
     */
    public static function register( $plugin, $id, callable $callback, $description = '' ) {
        self::$steps[ (string) $plugin ][ (string) $id ] = [
            'callback'    => $callback,
            'description' => (string) $description,
        ];
        ksort( self::$steps[ (string) $plugin ], SORT_STRING );
    }

    /** @return array<string, array<string, array>> every registered step, by plugin */
    public static function steps() {
        if ( ! self::$collected ) {
            self::$collected = true;
            /**
             * Register migration steps: Migrations::register( $plugin, $id, $callback, $description ).
             * Fires once, the first time the runner is asked anything.
             *
             * @since 1.0.9
             */
            do_action( 'sibooking_register_migrations' );
        }
        return self::$steps;
    }

    /** @return array{done: array<string,int>, failed: array<string,array>} */
    public static function state( $plugin ) {
        $state = get_option( self::STATE_PREFIX . $plugin, [] );
        $state = is_array( $state ) ? $state : [];
        return [
            'done'   => isset( $state['done'] ) && is_array( $state['done'] ) ? $state['done'] : [],
            'failed' => isset( $state['failed'] ) && is_array( $state['failed'] ) ? $state['failed'] : [],
        ];
    }

    private static function save_state( $plugin, array $state ) {
        update_option( self::STATE_PREFIX . $plugin, $state, true );
    }

    /** @return array<string, string[]> the step ids not yet done, by plugin */
    public static function pending() {
        $out = [];
        foreach ( self::steps() as $plugin => $steps ) {
            $done = self::state( $plugin )['done'];
            foreach ( array_keys( $steps ) as $id ) {
                if ( ! isset( $done[ $id ] ) ) {
                    $out[ $plugin ][] = $id;
                }
            }
        }
        return $out;
    }

    /** @return bool */
    public static function isDone( $plugin, $id ) {
        return isset( self::state( $plugin )['done'][ $id ] );
    }

    /**
     * Mark a step to run again (an add-on found rows it has to convert after all, for
     * example ones an older release wrote after a rollback). Safe because every step
     * is idempotent.
     */
    public static function reopen( $plugin, $id ) {
        $state = self::state( $plugin );
        unset( $state['done'][ $id ], $state['failed'][ $id ] );
        self::save_state( $plugin, $state );
    }

    public function run_on_admin() {
        if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
            return;
        }
        if ( self::pending() ) {
            self::run();
        }
    }

    /** A storefront request only queues the work. */
    public function queue_if_pending() {
        if ( is_admin() || ! self::pending() || ! function_exists( 'as_enqueue_async_action' ) ) {
            return;
        }
        if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, [], self::GROUP ) ) {
            return;
        }
        as_enqueue_async_action( self::HOOK, [], self::GROUP );
    }

    /**
     * Run what is pending, under the lock, for at most $budget seconds.
     *
     * @param int $budget seconds
     * @return array<string, array<string, string>> plugin => id => 'done' | 'partial' | 'failed' | 'waiting'
     */
    public static function run( $budget = 8 ) {
        $pending = self::pending();
        if ( ! $pending || ! self::lock() ) {
            return [];
        }
        $report = [];
        $until  = microtime( true ) + max( 1, (int) $budget );
        try {
            foreach ( $pending as $plugin => $ids ) {
                $steps = self::steps()[ $plugin ];
                foreach ( $ids as $id ) {
                    $state  = self::state( $plugin );
                    $failed = $state['failed'][ $id ] ?? null;
                    if ( $failed && ( time() - (int) ( $failed['at'] ?? 0 ) ) < self::RETRY_AFTER ) {
                        $report[ $plugin ][ $id ] = 'waiting';
                        break; // later steps of this plugin wait for this one
                    }
                    $result = self::runStep( $plugin, $id, $steps[ $id ], $until );
                    $report[ $plugin ][ $id ] = $result;
                    if ( 'done' !== $result ) {
                        break;
                    }
                }
                if ( microtime( true ) >= $until ) {
                    break;
                }
            }
        } finally {
            self::unlock();
        }
        if ( self::pending() && function_exists( 'as_enqueue_async_action' ) && ! ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, [], self::GROUP ) ) ) {
            // out of time or failed: carry on in the background rather than on the next admin page
            as_enqueue_async_action( self::HOOK, [], self::GROUP );
        }
        return $report;
    }

    /** @return string done | partial | failed */
    private static function runStep( $plugin, $id, array $step, $until ) {
        $passes = 0;
        do {
            $passes++;
            try {
                $result = call_user_func( $step['callback'] );
            } catch ( \Throwable $e ) {
                $result = new \WP_Error( 'sibooking_migration_exception', $e->getMessage() );
            }
            if ( is_wp_error( $result ) ) {
                $state = self::state( $plugin );
                $tries = (int) ( $state['failed'][ $id ]['tries'] ?? 0 ) + 1;
                $state['failed'][ $id ] = [ 'at' => time(), 'error' => $result->get_error_message(), 'tries' => $tries ];
                self::save_state( $plugin, $state );
                Log::error( 'Upgrade step failed; it is retried in an hour', [ 'plugin' => $plugin, 'step' => $id, 'error' => $result->get_error_message(), 'tries' => $tries ] );
                return 'failed';
            }
            if ( true === $result ) {
                $state = self::state( $plugin );
                $state['done'][ $id ] = time();
                unset( $state['failed'][ $id ] );
                self::save_state( $plugin, $state );
                Log::info( 'Upgrade step done', [ 'plugin' => $plugin, 'step' => $id, 'passes' => $passes, 'description' => $step['description'] ] );
                return 'done';
            }
            // false: a batch is done and there is more; a runaway step is bounded by the budget
        } while ( microtime( true ) < $until && $passes < 10000 );
        Log::info( 'Upgrade step paused; it continues in the next run', [ 'plugin' => $plugin, 'step' => $id, 'passes' => $passes ] );
        return 'partial';
    }

    /** @return bool */
    private static function lock() {
        if ( add_option( self::LOCK, time() + self::LOCK_SECONDS, '', false ) ) {
            return true;
        }
        $until = (int) get_option( self::LOCK );
        if ( $until > time() ) {
            return false;
        }
        // a crashed run left it behind
        delete_option( self::LOCK );
        return (bool) add_option( self::LOCK, time() + self::LOCK_SECONDS, '', false );
    }

    private static function unlock() {
        delete_option( self::LOCK );
    }

    /** @return bool */
    public static function columnExists( $table, $column ) {
        global $wpdb;
        // Schema check of the plugin's own tables; prepared; never cached, because a check must see the live schema.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check, never cached
        return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ) );
    }

    /** @return bool */
    public static function indexExists( $table, $index ) {
        global $wpdb;
        // Schema check of the plugin's own tables; prepared; never cached, because a check must see the live schema.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check, never cached
        return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ) );
    }

    /** For tests: forget every registration so a test can register its own steps. */
    public static function resetRegistry() {
        self::$steps     = [];
        self::$collected = false;
    }
}
