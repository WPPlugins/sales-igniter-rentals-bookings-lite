<?php

namespace Sibooking\Includes;

use Sibooking\Model\Log;

/**
 * Keeps the reminder jobs scheduled (review finding BOOT-01).
 *
 * The jobs used to be created only by the activation hook. A copy of this plugin
 * bundled inside another plugin is never activated -- WordPress runs activation
 * hooks for installed plugins only -- so on such a site the hourly Action
 * Scheduler sweep and the daily reminder events never existed and no reminder was
 * sent, with nothing to say so.
 *
 * Once a day (an autoloaded timestamp, so the check costs no query the rest of the
 * time) the first admin or Action Scheduler request looks for the jobs and
 * schedules whichever is missing. Scheduling is idempotent (Includes\Cron only
 * adds what is absent).
 * A site that starts sending reminders this way does not mail its back catalogue:
 * a reminder more than `sibooking_reminder_grace_hours` (24) late is never sent.
 */
class Scheduler {

    const CHECKED_OPTION = 'sibooking_schedule_checked_at';

    /** The daily WP-Cron hooks of this plugin's own reminder kinds. */
    const WP_CRON_HOOKS = [ 'sibooking_pickup_reminder', 'sibooking_return_reminder' ];

    /** @return string[] the daily WP-Cron hook of every reminder kind (Rules::kinds()) */
    public static function cronHooks() {
        $hooks = self::WP_CRON_HOOKS;
        foreach ( \Sibooking\Model\Reminders\Rules::kinds() as $def ) {
            if ( '' !== $def['cron'] ) {
                $hooks[] = $def['cron'];
            }
        }
        return array_values( array_unique( $hooks ) );
    }

    public function init() {
        add_action( 'action_scheduler_init', [ $this, 'maybe_self_heal' ] );
        add_action( 'admin_init', [ $this, 'maybe_self_heal' ] );
    }

    public function maybe_self_heal() {
        $checked = (int) get_option( self::CHECKED_OPTION, 0 );
        if ( $checked > time() - DAY_IN_SECONDS ) {
            return;
        }
        update_option( self::CHECKED_OPTION, time(), true );
        self::self_heal();
    }

    /** @return string[] the jobs that were missing (and are now scheduled) */
    public static function self_heal() {
        $missing = self::missing();
        if ( ! $missing ) {
            return [];
        }
        ( new Cron() )->register_cron_tasks();
        Log::warning( 'Reminder jobs were not scheduled and have been scheduled now', [ 'jobs' => implode( ',', $missing ) ] );
        return $missing;
    }

    /** @return string[] */
    public static function missing() {
        $missing = [];
        if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( Reminders::HOOK_SWEEP, [], Reminders::GROUP ) ) {
            $missing[] = Reminders::HOOK_SWEEP;
        }
        foreach ( self::cronHooks() as $hook ) {
            if ( ! wp_next_scheduled( $hook ) ) {
                $missing[] = $hook;
            }
        }
        return $missing;
    }
}
