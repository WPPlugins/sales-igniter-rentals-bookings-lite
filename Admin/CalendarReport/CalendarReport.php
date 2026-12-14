<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bookings Calendar — month view. Default "Out / In" shows units going out and coming
 * back per day, plus the marks of any booking state that has one
 * (Model\BookingStates::calendar()); "By order" is the classic one-bar-per-booking view.
 * Data: Ajax\CalendarReport; rendering: sibooking-fullcalendar.js.
 */
$sibooking_booking_data = (new Sibooking\Ajax\CalendarReport())->getAjaxUrlOnly();
$sibooking_booking_data['nonce'] = wp_create_nonce('sibooking_full_calendar');
$sibooking_booking_data['today'] = current_time('Y-m-d');
$sibooking_booking_data['i18n'] = [
    'out'        => __( 'going out', 'sales-igniter-rentals-bookings-lite' ),
    'in'         => __( 'coming back', 'sales-igniter-rentals-bookings-lite' ),
    'orders'     => __( 'Orders', 'sales-igniter-rentals-bookings-lite' ),
    'customer'   => __( 'Customer', 'sales-igniter-rentals-bookings-lite' ),
    'product'    => __( 'Items', 'sales-igniter-rentals-bookings-lite' ),
    'none'       => __( 'Nothing moves on this day', 'sales-igniter-rentals-bookings-lite' ),
    'loadFailed' => __( 'Could not load this day', 'sales-igniter-rentals-bookings-lite' ),
    'copied'     => __( 'ICS link copied', 'sales-igniter-rentals-bookings-lite' ),
    'copy'       => __( 'Copy', 'sales-igniter-rentals-bookings-lite' ),
    'resetAsk'   => __( 'Make a new ICS feed link? The current link stops working: calendars subscribed to it stop updating until they are given the new one.', 'sales-igniter-rentals-bookings-lite' ),
    'manual'     => __( 'Manual booking', 'sales-igniter-rentals-bookings-lite' ),
    'due'        => __( 'due', 'sales-igniter-rentals-bookings-lite' ),
    'close'        => __( 'Close', 'sales-igniter-rentals-bookings-lite' ),
    'allLabel'     => __( 'All', 'sales-igniter-rentals-bookings-lite' ),
    'outLabel'     => __( 'Out', 'sales-igniter-rentals-bookings-lite' ),
    'inLabel'      => __( 'In', 'sales-igniter-rentals-bookings-lite' ),
    'filterOrders' => __( 'Filter orders', 'sales-igniter-rentals-bookings-lite' ),
    'showAllDay'   => __( 'Show all orders', 'sales-igniter-rentals-bookings-lite' ),
];
// the booking states that mark the calendar (another plugin's): key, label, glyph, class
$sibooking_booking_data['marks'] = [];
foreach ( \Sibooking\Model\BookingStates::calendar() as $sibooking_state => $sibooking_def ) {
    $sibooking_booking_data['marks'][] = [
        'key'    => $sibooking_state,
        'label'  => $sibooking_def['label'],
        'word'   => $sibooking_def['calendar']['word'],
        'symbol' => $sibooking_def['calendar']['symbol'],
        'css'    => $sibooking_def['calendar']['css'],
        'due'    => $sibooking_def['calendar']['due'],
    ];
}

// the feed's secret key: created on first visit, the same key after that
$sibooking_ics_url = add_query_arg(
    [
        'action' => 'sibooking_export_bookings',
        'key'    => (new \Sibooking\Includes\FieldGroups)->add_ics_export_field(),
    ],
    get_site_url()
);
$sibooking_ics_reset = \Sibooking\Includes\CsvIcsExport::can_reset();
?>
<div class="wrap sib-wrap">
    <h1 class="wp-heading-inline"><?php esc_html_e('Bookings Calendar','sales-igniter-rentals-bookings-lite') ?></h1>
    <?php \Sibooking\Admin\Ui\Format::header_end(); ?>
    <?php if ( \Sibooking\Includes\CsvIcsExport::just_reset() ) : ?>
    <div class="notice notice-success"><p><?php esc_html_e( 'The ICS feed has a new link. The old one no longer works: give the new link to the calendars that should keep showing your bookings.', 'sales-igniter-rentals-bookings-lite' ); ?></p></div>
    <?php endif; ?>
    <?php if ( $sibooking_ics_reset ) : ?>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="sib-ics-reset" hidden>
        <input type="hidden" name="action" value="<?php echo esc_attr( \Sibooking\Includes\CsvIcsExport::RESET_ACTION ); ?>">
        <?php wp_nonce_field( \Sibooking\Includes\CsvIcsExport::RESET_ACTION ); ?>
    </form>
    <?php endif; ?>

    <?php wp_print_inline_script_tag( 'var sibooking = {}; sibooking.data = ' . wp_json_encode( $sibooking_booking_data ) . ';' ); ?>

    <div class="sib-panel" id="sib-calendar-panel">
        <div class="sib-titlerow">
            <h1><?php esc_html_e('Bookings Calendar','sales-igniter-rentals-bookings-lite') ?></h1>
            <span class="sib-count" id="sib-cal-count"></span>
        </div>

        <form id="filters">
            <div class="sib-toolbar">
                <div class="sib-stepper">
                    <button type="button" id="sib-cal-prev" aria-label="<?php esc_attr_e('Previous month', 'sales-igniter-rentals-bookings-lite') ?>">‹</button>
                    <span class="sib-range" id="sib-cal-range"></span>
                    <button type="button" id="sib-cal-next" aria-label="<?php esc_attr_e('Next month', 'sales-igniter-rentals-bookings-lite') ?>">›</button>
                </div>
                <button type="button" class="sib-btn" id="sib-cal-today"><?php esc_html_e('Today','sales-igniter-rentals-bookings-lite') ?></button>
                <div class="sib-seg" role="group" aria-label="<?php esc_attr_e('Calendar view', 'sales-igniter-rentals-bookings-lite') ?>" id="sib-cal-view">
                    <button type="button" data-view="counts" aria-pressed="true"><?php esc_html_e('Out / In','sales-igniter-rentals-bookings-lite') ?></button>
                    <button type="button" data-view="orders" aria-pressed="false"><?php esc_html_e('By order','sales-igniter-rentals-bookings-lite') ?></button>
                </div>
                <span id="sib-cal-chips"></span>
                <button type="button" class="sib-btn" data-sib-filters aria-expanded="false">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 5h18M6 12h12M10 19h4"/></svg>
                    <?php esc_html_e('Filters','sales-igniter-rentals-bookings-lite') ?>
                </button>
                <span class="sib-grow"></span>
                <?php // the feed's link sits in a dialog: a button here, the details only when asked for ?>
                <button type="button" class="sib-btn" id="sib-ics-open" aria-haspopup="dialog" aria-controls="sib-ics-dialog">
                    <?php echo wp_kses( \Sibooking\Admin\Nav\Icons::svg( 'calendar', 14 ), \Sibooking\Admin\Nav\Icons::allowed_html() ); ?>
                    <?php esc_html_e( 'ICS feed', 'sales-igniter-rentals-bookings-lite' ); ?>
                </button>
            </div>

            <div class="sib-filters">
                <?php
                acf_form([
                    'field_groups' => ['group_61e510f9d85b9'],
                    'post_id'      => false,
                    'form'         => false,
                ]);
                ?>
                <div class="sib-toolbar sib-toolbar-sub" style="padding-left:0;padding-right:0">
                    <button type="button" id="sib-cal-apply" class="sib-btn sib-primary"><?php esc_html_e('Apply filters', 'sales-igniter-rentals-bookings-lite') ?></button>
                    <button type="button" id="sib-cal-clear" class="sib-btn sib-quiet"><?php esc_html_e('Clear', 'sales-igniter-rentals-bookings-lite') ?></button>
                </div>
            </div>
            <input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce('sibooking_full_calendar') ) ?>">
        </form>

        <div id="sibooking-calendar"></div>

        <div class="sib-panelfoot">
            <div class="sib-legend" id="sib-cal-legend">
                <?php // the keys carry no number (W38: "Out 3 / In 2" read as the store's own counts); a day's own chip has its count ?>
                <span><span class="sib-cal-key sib-out">↑ <?php esc_html_e('Out','sales-igniter-rentals-bookings-lite') ?></span> <?php esc_html_e('units going out','sales-igniter-rentals-bookings-lite') ?></span>
                <span><span class="sib-cal-key sib-in">↓ <?php esc_html_e('In','sales-igniter-rentals-bookings-lite') ?></span> <?php esc_html_e('units coming back','sales-igniter-rentals-bookings-lite') ?></span>
                <?php // a booking state's mark: shown by the script once the month has one ?>
                <?php foreach ( $sibooking_booking_data['marks'] as $sibooking_mark ) : ?>
                <span id="sib-cal-key-<?php echo esc_attr( $sibooking_mark['key'] ); ?>" data-sib-mark="<?php echo esc_attr( $sibooking_mark['key'] ); ?>" style="display:none"><span class="sib-cal-key <?php echo esc_attr( $sibooking_mark['css'] ); ?>"><?php echo esc_html( trim( $sibooking_mark['symbol'] . ' ' . $sibooking_mark['label'] ) ); ?></span> <?php echo esc_html( $sibooking_mark['word'] ); ?></span>
                <?php endforeach; ?>
                <span><?php esc_html_e('Click Out, In, or a day to list orders','sales-igniter-rentals-bookings-lite') ?></span>
            </div>
        </div>
    </div>

    <dialog class="sib-dialog" id="sib-ics-dialog" aria-labelledby="sib-ics-title" aria-describedby="sib-ics-desc">
        <div class="sib-dialog-in">
            <div class="sib-dialog-head">
                <h2 id="sib-ics-title"><?php esc_html_e( 'ICS feed', 'sales-igniter-rentals-bookings-lite' ); ?></h2>
                <button type="button" class="sib-dialog-x" data-sib-dialog-close aria-label="<?php esc_attr_e( 'Close', 'sales-igniter-rentals-bookings-lite' ); ?>"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="sib-dialog-body">
                <p class="sib-ics-help" id="sib-ics-desc"><?php esc_html_e( 'Subscribe to this link in Google Calendar, Outlook or Apple Calendar to see your bookings there. Anyone with the link can read your bookings; Reset link makes a new one.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
                <label class="sib-ics-label" for="icsurl"><?php esc_html_e( 'Feed link', 'sales-igniter-rentals-bookings-lite' ); ?></label>
                <span class="sib-ics">
                    <input id="icsurl" type="text" dir="ltr" readonly autofocus value="<?php echo esc_url( $sibooking_ics_url ); ?>">
                    <button type="button" class="icsurlbtn" data-clipboard-target="#icsurl"><?php esc_html_e( 'Copy', 'sales-igniter-rentals-bookings-lite' ); ?></button>
                    <?php if ( $sibooking_ics_reset ) : ?>
                    <button type="submit" form="sib-ics-reset" data-sib-ics-reset><?php esc_html_e( 'Reset link', 'sales-igniter-rentals-bookings-lite' ); ?></button>
                    <?php endif; ?>
                </span>
                <p class="sib-ics-status" role="status" aria-live="polite"></p>
                <h3 class="sib-ics-how"><?php esc_html_e( 'How to subscribe', 'sales-igniter-rentals-bookings-lite' ); ?></h3>
                <ul class="sib-ics-steps">
                    <li><strong><?php esc_html_e( 'Google Calendar', 'sales-igniter-rentals-bookings-lite' ); ?></strong> <?php esc_html_e( 'Other calendars, +, From URL: paste the link.', 'sales-igniter-rentals-bookings-lite' ); ?></li>
                    <li><strong><?php esc_html_e( 'Outlook', 'sales-igniter-rentals-bookings-lite' ); ?></strong> <?php esc_html_e( 'Add calendar, Subscribe from web: paste the link.', 'sales-igniter-rentals-bookings-lite' ); ?></li>
                    <li><strong><?php esc_html_e( 'Apple Calendar', 'sales-igniter-rentals-bookings-lite' ); ?></strong> <?php esc_html_e( 'File, New Calendar Subscription: paste the link.', 'sales-igniter-rentals-bookings-lite' ); ?></li>
                </ul>
                <p class="sib-ics-note"><?php esc_html_e( 'Calendars fetch the feed on their own schedule, so a new booking can take a few hours to show there.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
            </div>
            <div class="sib-dialog-foot">
                <button type="button" class="sib-btn" data-sib-dialog-close><?php esc_html_e( 'Close', 'sales-igniter-rentals-bookings-lite' ); ?></button>
            </div>
        </div>
    </dialog>
</div>
