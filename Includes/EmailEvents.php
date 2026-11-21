<?php

namespace Sibooking\Includes;

use Sibooking\Model\Bookings;
use Sibooking\Includes\Emails\Reminder;
use Sibooking\Includes\Emails\Pickup;
use Sibooking\Model\Emails\Settings as EmailSettings;
use Sibooking\Model\Reminders\Rule;
use Sibooking\Model\Reminders\Rules;

class EmailEvents
{

    public $bookings;

    /** @var string[] ids of the emails registered through sibooking_register_email() */
    private static $emailIds = [];

    public function __construct()
    {
        $this->bookings = new Bookings();
    }


    public function init()
    {
        // emails
        add_filter('woocommerce_email_classes', [$this, 'sibooking_register_email'], 90, 1);
        add_filter('woocommerce_email_headers', [$this,'add_bcc'], 9999, 3);
        // The daily reminder hooks ('sibooking_pickup_reminder', 'sibooking_return_reminder')
        // are handled by Includes\Reminders now: it sweeps, queues and sends exactly once.
        // Registering the old handlers here as well would send a second, unguarded copy.
    }

    /**
     * Legacy public API. The work happens in Includes\Reminders, which queues through a
     * table with a UNIQUE key instead of emailing straight out of a day-granularity
     * match; calling either one twice in a day does not send two emails. Nothing in
     * the plugins calls these (DEAD-03); they go in a later release.
     *
     * @deprecated 1.0.13 Use ( new \Sibooking\Includes\Reminders() )->sweep( [ Rule::KIND_RETURN ] ).
     */
    public function send_return_reminder() {
        _deprecated_function( __METHOD__, '1.0.13', 'Sibooking\\Includes\\Reminders::sweep()' );
        (new Reminders())->sweep([ Rule::KIND_RETURN ]);
    }

    /** @deprecated 1.0.13 Use ( new \Sibooking\Includes\Reminders() )->sweep( [ Rule::KIND_PICKUP ] ). */
    public function send_pickup_reminder()
    {
        _deprecated_function( __METHOD__, '1.0.13', 'Sibooking\\Includes\\Reminders::sweep()' );
        (new Reminders())->sweep([ Rule::KIND_PICKUP ]);
    }

    /** @deprecated 1.0.13 Includes\Cron schedules the daily reminder hooks. */
    public function add_pickup_reminder_to_wp_cron(){
        _deprecated_function( __METHOD__, '1.0.13' );
        if (!wp_next_scheduled('sibooking_pickup_reminder')) {
            wp_schedule_event(time(), 'daily', 'sibooking_pickup_reminder');
        }
    }

    /** @deprecated 1.0.13 Includes\Cron schedules the daily reminder hooks. */
    public function remove_pickup_reminder_from_wp_cron(){
        _deprecated_function( __METHOD__, '1.0.13' );
        wp_clear_scheduled_hook('sibooking_pickup_reminder');
    }

    /** @deprecated 1.0.13 Includes\Cron schedules the daily reminder hooks. */
    public function add_return_reminder_to_wp_cron(){
        _deprecated_function( __METHOD__, '1.0.13' );
        if (!wp_next_scheduled('sibooking_return_reminder')) {
            wp_schedule_event(time(), 'daily', 'sibooking_return_reminder');
        }
    }

    /** @deprecated 1.0.13 Includes\Cron schedules the daily reminder hooks. */
    public function remove_return_reminder_from_wp_cron(){
        _deprecated_function( __METHOD__, '1.0.13' );
        wp_clear_scheduled_hook('sibooking_return_reminder');
    }

    function sibooking_register_email($emails)
    {
        // every email's settings in one query, not one each (Model\Emails\Settings::prime())
        EmailSettings::prime();
        $ours = [
            'Sibooking_Pickup'   => new Pickup(),
            'Sibooking_Reminder' => new Reminder(),
        ];
        /**
         * The WooCommerce emails of this plugin, and of plugins built on it: add yours here
         * (class name => WC_Email instance). Each one's "BCC admin recipient(s)" setting
         * (`adminbcc`) is honoured.
         *
         * @since 1.0.2
         *
         * @param \WC_Email[] $emails
         */
        $ours = (array) apply_filters( 'sibooking_email_classes', $ours );
        $ids  = [];
        foreach ( $ours as $email ) {
            if ( is_object( $email ) && ! empty( $email->id ) ) {
                self::$emailIds[ (string) $email->id ] = true;
                $ids[] = (string) $email->id;
            }
        }
        EmailSettings::remember( $ids );
        return array_merge( (array) $emails, $ours );
    }

    /** The "BCC admin recipient(s)" of this plugin's emails, and of those registered with it. */
    function add_bcc($headers, $id, $object)
    {
        if (!isset(self::$emailIds[(string) $id])) {
            return $headers;
        }
        $setting = get_option('woocommerce_' . $id . '_settings');
        $bcc = (is_array($setting) && isset($setting['adminbcc']) ? trim((string) $setting['adminbcc']) : '');
        if ($bcc !== '') {
            $headers .= 'Bcc: ' . $bcc . "\r\n";
        }
        return $headers;
    }
}
