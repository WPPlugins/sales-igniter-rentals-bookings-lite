<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Inventory Report — availability per product per day, seven days at a time
 * (Ajax\InventoryReport::views(): another plugin may register more views).
 * Data comes from Ajax\InventoryReport; rendering is InventoryReport.js.
 */
$sibooking_booking_data = (new Sibooking\Ajax\InventoryReport())->getInitialData();
?>
<div class="wrap sib-wrap">
    <h1 class="wp-heading-inline"><?php esc_html_e('Inventory Report','sales-igniter-rentals-bookings-lite') ?></h1>
    <?php \Sibooking\Admin\Ui\Format::header_end(); ?>

    <?php wp_print_inline_script_tag( 'var sibooking = {}; sibooking.data = ' . wp_json_encode( $sibooking_booking_data ) . ';' ); ?>

    <div class="sib-panel" id="sib-inventory-panel">
        <div class="sib-titlerow">
            <h1><?php esc_html_e('Inventory Report','sales-igniter-rentals-bookings-lite') ?></h1>
            <span class="sib-count" id="sib-inv-count"></span>
        </div>
        <?php \Sibooking\Admin\AdminMenu::report_nav( 'inventory' ); // Rentals > Reports' tabs, when another report is there ?>

        <form id="filters" class="sib-inv-form">
            <div class="sib-toolbar">
                <label class="sib-field">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <input type="search" id="sib-inv-search" placeholder="<?php esc_attr_e('Search products', 'sales-igniter-rentals-bookings-lite') ?>" aria-label="<?php esc_attr_e('Search products', 'sales-igniter-rentals-bookings-lite') ?>">
                </label>
                <span id="sib-inv-chips"></span>
                <button type="button" class="sib-btn" data-sib-filters aria-expanded="false">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 5h18M6 12h12M10 19h4"/></svg>
                    <?php esc_html_e('Filters','sales-igniter-rentals-bookings-lite') ?>
                </button>
                <span class="sib-grow"></span>
                <?php if ( count( $sibooking_booking_data['views'] ) > 1 ) : // the view picker: only when a plugin registered more views ?>
                <div class="sib-seg" role="group" aria-label="<?php esc_attr_e('Window length', 'sales-igniter-rentals-bookings-lite') ?>" id="sib-inv-window">
                    <?php foreach ( $sibooking_booking_data['views'] as $sibooking_view ) : ?>
                        <button type="button" data-view="<?php echo esc_attr( $sibooking_view['key'] ); ?>" aria-pressed="<?php echo $sibooking_view['key'] === $sibooking_booking_data['view'] ? 'true' : 'false'; ?>"><?php echo esc_html( $sibooking_view['label'] ); ?></button>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <div class="sib-stepper">
                    <button type="button" id="previous" aria-label="<?php esc_attr_e('Previous window', 'sales-igniter-rentals-bookings-lite') ?>">‹</button>
                    <span class="sib-range" id="sib-inv-range"></span>
                    <button type="button" id="next" aria-label="<?php esc_attr_e('Next window', 'sales-igniter-rentals-bookings-lite') ?>">›</button>
                </div>
                <button type="button" class="sib-btn" id="sib-inv-today"><?php esc_html_e('Today','sales-igniter-rentals-bookings-lite') ?></button>
                <a class="sib-btn sib-primary" id="sib-inv-csv" href="#" download>
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 11l5 5 5-5M4 21h16"/></svg>
                    <?php esc_html_e('Export CSV','sales-igniter-rentals-bookings-lite') ?>
                </a>
            </div>

            <div class="sib-filters">
                <?php
                acf_form([
                    'field_groups' => ['group_61ea29940a9bf'],
                    'post_id'      => false,
                    'form'         => false,
                ]);
                ?>
                <div class="sib-toolbar sib-toolbar-sub" style="padding-left:0;padding-right:0">
                    <button type="button" id="filter" class="sib-btn sib-primary"><?php esc_html_e('Apply filters', 'sales-igniter-rentals-bookings-lite') ?></button>
                    <button type="button" id="sib-inv-clear" class="sib-btn sib-quiet"><?php esc_html_e('Clear', 'sales-igniter-rentals-bookings-lite') ?></button>
                </div>
            </div>
            <input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce('sibooking_inventory_report') ) ?>">
        </form>

        <div class="sib-summary" id="sib-inv-summary">
            <div class="sib-stat"><div class="sib-k"><?php esc_html_e('Units out today','sales-igniter-rentals-bookings-lite') ?></div><div class="sib-v" data-stat="out">—</div><div class="sib-sub"><?php esc_html_e('on this page','sales-igniter-rentals-bookings-lite') ?></div></div>
            <div class="sib-stat sib-warn"><div class="sib-k"><?php esc_html_e('Fully booked product-days','sales-igniter-rentals-bookings-lite') ?></div><div class="sib-v" data-stat="full">—</div><div class="sib-sub"><?php esc_html_e('in this window','sales-igniter-rentals-bookings-lite') ?></div></div>
            <div class="sib-stat sib-crit"><div class="sib-k"><?php esc_html_e('Overbooked','sales-igniter-rentals-bookings-lite') ?></div><div class="sib-v" data-stat="over">—</div><div class="sib-sub"><?php esc_html_e('products with more booked than stocked','sales-igniter-rentals-bookings-lite') ?></div></div>
            <div class="sib-stat"><div class="sib-k"><?php esc_html_e('Due back in window','sales-igniter-rentals-bookings-lite') ?></div><div class="sib-v" data-stat="due">—</div><div class="sib-sub"><?php esc_html_e('rentals ending','sales-igniter-rentals-bookings-lite') ?></div></div>
        </div>

        <div class="sib-scroll">
            <table id="sibooking-inventory" class="sib-grid" style="width:100%">
                <thead></thead>
                <tfoot><tr id="sib-inv-totals"></tr></tfoot>
            </table>
        </div>

        <div class="sib-panelfoot">
            <div class="sib-legend">
                <span><i class="sib-sw" style="background:var(--sib-surface)"></i><?php esc_html_e('Available','sales-igniter-rentals-bookings-lite') ?></span>
                <span><i class="sib-sw" style="background:var(--sib-util-2);border-color:var(--sib-util-3)"></i><?php esc_html_e('Partly booked','sales-igniter-rentals-bookings-lite') ?></span>
                <span><i class="sib-sw" style="background:var(--sib-crit-bg);border-color:var(--sib-crit-line)"></i><?php esc_html_e('Fully booked','sales-igniter-rentals-bookings-lite') ?></span>
                <span><i class="sib-sw" style="background:var(--sib-crit);border-color:var(--sib-crit)"></i><?php esc_html_e('Overbooked','sales-igniter-rentals-bookings-lite') ?></span>
                <span><i class="sib-sw" style="background:var(--sib-closed)"></i><?php esc_html_e('Store closed','sales-igniter-rentals-bookings-lite') ?></span>
                <span><b class="sib-mono" style="font-size:10px;color:var(--sib-ink-3)">3</b> <?php esc_html_e('rentals that day — click to list','sales-igniter-rentals-bookings-lite') ?></span>
            </div>
            <div class="sib-pager" id="sib-inv-pager"></div>
        </div>
    </div>
</div>
