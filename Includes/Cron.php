<?php

namespace Sibooking\Includes;

class Cron {

    public $emailEvents;
    

    public function __construct()
    {
        $this->emailEvents = new EmailEvents();
    }

    public function register_cron_tasks() {
        // The hourly Action Scheduler sweep is what actually drives the reminders: a
        // daily WP-Cron tick cannot express "2 hours before pickup".
        Reminders::schedule();

        // The daily WP-Cron events stay, under their existing hook names, as a second
        // belt. They run the same sweep, so a site whose Action Scheduler is not
        // running degrades to the pre-1.0.4 daily behaviour instead of going silent.
        foreach ( Scheduler::cronHooks() as $hook ) {
            if ( ! wp_next_scheduled( $hook ) ) {
                wp_schedule_event( time(), 'daily', $hook );
            }
        }
    }

    public function deregister_cron_tasks() {
        Reminders::unschedule();
        foreach ( Scheduler::cronHooks() as $hook ) {
            wp_clear_scheduled_hook( $hook );
        }
    }

}
