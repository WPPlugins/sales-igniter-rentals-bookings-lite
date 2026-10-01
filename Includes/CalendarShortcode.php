<?php

namespace Sibooking\Includes;

class CalendarShortcode {

    /** The shortcode's tag. It was [sicalendar_widget] until the WordPress.org review of September 2026, which requires a plugin prefix. */
    const TAG = 'sibooking_calendar_widget';

    public function init( ) {
        add_shortcode( self::TAG, [$this, 'display_calendar'] );
    }

    /**
     * [sibooking_calendar_widget]: the global availability calendar. The template escapes
     * what it prints and hands the calendar data to the scripts with
     * wp_print_inline_script_tag(); the shortcode only collects that output.
     *
     * @return string
     */
    public function display_calendar(){
        ob_start();
        wc_get_template( '/single-product/add-to-cart/calendar.php', [ 'calendar_type' => 'global' ], '', dirname( __FILE__, 2 ) . '/templates/' );
        return (string) ob_get_clean();
    }

}
