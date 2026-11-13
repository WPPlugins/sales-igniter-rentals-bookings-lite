<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Main calendar template file, used on product page and for shortcode widget type calendar
 */

$sibooking_calendar_type = isset($args['calendar_type'])?$args['calendar_type']:'product';
// 'preview' = the Calendar Styler's live preview (Admin\CalendarStyler): no product, sample bookings
if($sibooking_calendar_type != 'global' && $sibooking_calendar_type != 'preview'){
    $sibooking_product = wc_get_product();
    $sibooking_product_id = $sibooking_product->get_id();
} else {
    $sibooking_product_id = null;
}
// the product page prints the day prices of the months the picker opens on; it loads the rest (forPage())
$sibooking_booking_data = (new Sibooking\Ajax\Calendar())->forPage()->getCalendarData($sibooking_calendar_type,$sibooking_product_id);

// the picker's scripts and styles load only where a calendar renders (PERF-01); a
// calendar in a widget, a page builder or a theme template enqueues them here (a simple
// rental's without the scripts of other kinds of product, LoadAssets::KIND_SCRIPTS)
Sibooking\Includes\LoadAssets::ensure_frontend_assets( isset( $sibooking_product ) ? $sibooking_product : null );

// printed here, before the picker scripts run; sibooking-fresh.js refetches the volatile
// half of it on a cached page
wp_print_inline_script_tag( 'var sibooking = {}; sibooking.data = ' . wp_json_encode( $sibooking_booking_data ) . ';' );

// JS-02: the date fields are filled only by the picker. Until it has built itself this
// line says so (LoadAssets::pickerStartedScript() removes it); if a theme error stops the
// picker, the line stays and, after a few seconds, says to reload -- rather than leaving
// empty fields nobody can fill and an add to cart that fails. Without JavaScript at all,
// the noscript notice says why nothing can be booked.
?>
<p class="sib-js-loading" role="status"><span class="sib-js-loading-now"><?php esc_html_e( 'Loading the booking calendar…', 'sales-igniter-rentals-bookings-lite' ); ?></span> <span class="sib-js-loading-stuck"><?php esc_html_e( 'If this message stays, reload the page.', 'sales-igniter-rentals-bookings-lite' ); ?></span></p>
<noscript><p class="sib-noscript"><?php esc_html_e( 'Choosing rental dates needs JavaScript. Turn JavaScript on in your browser to book.', 'sales-igniter-rentals-bookings-lite' ); ?></p></noscript>
<?php
$sibooking_use_time = \Sibooking\Model\RentalTypes::usesTime( $sibooking_booking_data['calendarType'] );

// the party size (the product's Guests tab); nothing at all when it is Off
$sibooking_guests_config = ( $sibooking_product_id && $sibooking_calendar_type === 'product' ) ? \Sibooking\Model\Guests::config( $sibooking_product_id ) : null;
$sibooking_guests_part   = function ( $layout ) use ( $sibooking_guests_config ) {
    if ( ! $sibooking_guests_config || \Sibooking\Model\Guests::MODE_OFF === $sibooking_guests_config['mode'] ) {
        return;
    }
    wc_get_template( '/single-product/add-to-cart/guests.php', [ 'sibooking_config' => $sibooking_guests_config, 'sibooking_layout' => $layout ], '', SIBOOKING_PLUGIN_ROOT . 'templates/' );
};

?>

<?php
/* -------------------------------------------------------------------------
 * The date picker, driven by sibookingCalendarUi.js: a "Select your dates"
 * field that opens the guided panel. The hidden inputs keep the names
 * DatesCart.php reads (sibooking-from, sibooking-to, sibooking-from-time,
 * sibooking-to-time) and the ids the product-type scripts look for
 * (#flatpickr, #flatpickr2, #timepicker, #timepicker2).
 * ----------------------------------------------------------------------- */
$sibooking_style = new Sibooking\Model\CalendarStyle();
?>
<div id="sib-cal" class="<?php echo esc_attr( $sibooking_style->getWrapperClasses() ) ?>" data-calendar-type="<?php echo esc_attr( $sibooking_booking_data['calendarType'] ) ?>">
    <input name="isbookingpurchase" type="hidden"/>
    <?php // the add-to-cart nonce DatesCart checks; sibooking-fresh.js keeps it current on a cached page ?>
    <input name="<?php echo esc_attr( \Sibooking\Includes\DatesCart::NONCE_FIELD ) ?>" type="hidden" value="<?php echo esc_attr( $sibooking_booking_data['nonce'] ?? '' ) ?>"/>

    <button type="button" class="sib-trigger" aria-haspopup="dialog" aria-expanded="false">
        <svg class="sib-ic" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"></rect><path d="M3 10h18M8 3v4M16 3v4"></path></svg>
        <span class="sib-trigger-text"><?php esc_html_e( 'Select your dates', 'sales-igniter-rentals-bookings-lite' ) ?></span>
        <span class="sib-trigger-caret" aria-hidden="true"></span>
    </button>
    <div class="sib-backdrop"></div>
    <div class="sib-panel" role="dialog" aria-label="<?php esc_attr_e( 'Select your dates', 'sales-igniter-rentals-bookings-lite' ) ?>">
        <button type="button" class="sib-panel-close" aria-label="<?php esc_attr_e( 'Close', 'sales-igniter-rentals-bookings-lite' ) ?>">&times;</button>
        <div class="sib-steps" aria-label="<?php esc_attr_e( 'Booking steps', 'sales-igniter-rentals-bookings-lite' ) ?>"></div>
        <div class="sib-hidden-fields">
            <input id="flatpickr" type="text" name="sibooking-from" class="sibooking-from" readonly tabindex="-1" aria-hidden="true" />
            <input id="flatpickr2" type="text" name="sibooking-to" class="sibooking-to" readonly tabindex="-1" aria-hidden="true" />
            <?php if ( $sibooking_use_time ) : ?>
                <input id="timepicker" type="text" name="sibooking-from-time" readonly tabindex="-1" aria-hidden="true" />
                <input id="timepicker2" type="text" name="sibooking-to-time" readonly tabindex="-1" aria-hidden="true" />
            <?php endif ?>
        </div>

        <div class="sib-stage" data-active="date">
            <div class="sib-pane sib-pane--date">
                <div class="sib-pane-head"></div>
                <div class="sib-cal-mount"></div>
                <div class="sib-stage-hint"></div>
            </div>
            <?php if ( $sibooking_use_time ) : ?>
            <div class="sib-pane sib-pane--time">
                <div class="sib-pane-head"></div>
                <div class="sib-slots"></div>
            </div>
            <?php endif ?>
        </div>

        <div class="sib-summary">
            <div class="sib-summary-text"></div>
            <div class="sibooking-before-button-container"></div>
            <?php if ( $sibooking_calendar_type == 'global' ) : ?>
                <button id="siwidget-update" class="button button-primary sib-btn"><?php esc_html_e( 'Update', 'sales-igniter-rentals-bookings-lite' ) ?></button>
            <?php endif ?>
        </div>
    </div><!-- .sib-panel -->
    <?php // the party, a row under the dates (outside the panel) ?>
    <?php $sibooking_guests_part( 'inline' ); ?>
</div>

