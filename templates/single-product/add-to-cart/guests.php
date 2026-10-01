<?php
/**
 * The party size on the product page: one stepper row per guest type.
 *
 * Override at yourtheme/woocommerce/single-product/add-to-cart/guests.php
 *
 * Included from calendar.php when the product's Guests tab is not Off. Guests are
 * never a picker step: every row starts on a valid value (the product's minimum,
 * or the party last searched for, which sibooking-guests.js applies), so the
 * guided date steps and "every step done" are exactly what they were.
 *
 * Works without JavaScript: every row is a real number input posted under its own
 * name (sibooking-guests, sibooking-adults ...). sibooking-guests.js turns each into
 * a stepper -- 44px minus / plus buttons around a polite <output> -- and, with more
 * than one row, folds them into a "2 guests" button that opens a dialog (a bottom
 * sheet under 640px).
 *
 * @var array  $sibooking_config Sibooking\Model\Guests::config()
 * @var string $sibooking_layout a class modifier naming the calendar layout; "plain" prints plain inputs with no stepper script
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$sibooking_config = isset( $sibooking_config ) && is_array( $sibooking_config ) ? $sibooking_config : [];
if ( empty( $sibooking_config['rows'] ) || empty( $sibooking_config['mode'] ) || 'off' === $sibooking_config['mode'] ) {
	return;
}
$sibooking_layout = isset( $sibooking_layout ) ? (string) $sibooking_layout : 'inline';
$sibooking_rows   = $sibooking_config['rows'];
$sibooking_multi  = count( $sibooking_rows ) > 1;
$sibooking_uid    = wp_unique_id( 'sib-guests-' );
$sibooking_lower  = static function ( $s ) {
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $s ) : strtolower( (string) $s );
};

$sibooking_classes = 'sib-guests sib-guests--' . ( $sibooking_multi ? 'multi' : 'single' ) . ' sib-guests--' . sanitize_html_class( $sibooking_layout ) . ' sib-guests--' . sanitize_html_class( $sibooking_config['mode'] );
?>
<div class="<?php echo esc_attr( $sibooking_classes ); ?>"
     data-mode="<?php echo esc_attr( $sibooking_config['mode'] ); ?>"
     data-max="<?php echo esc_attr( null === $sibooking_config['max'] ? '' : (string) (int) $sibooking_config['max'] ); ?>"
     data-min="<?php echo esc_attr( (string) (int) $sibooking_config['min'] ); ?>"
     data-capacity="<?php echo esc_attr( null === $sibooking_config['capacity'] ? '' : (string) (int) $sibooking_config['capacity'] ); ?>"
     data-stock="<?php echo esc_attr( null === $sibooking_config['stock'] ? '' : (string) (int) $sibooking_config['stock'] ); ?>"
     data-infants-seat="<?php echo ! empty( $sibooking_config['infants_seat'] ) ? '1' : '0'; ?>"
     data-label="<?php echo esc_attr( $sibooking_config['label'] ); ?>"
     data-custom-label="<?php echo ! empty( $sibooking_config['custom_label'] ) ? '1' : '0'; ?>">

	<?php if ( $sibooking_multi ) : ?>
		<span class="sib-guests-title" id="<?php echo esc_attr( $sibooking_uid ); ?>-title"><?php echo esc_html( $sibooking_config['label'] ); ?></span>
		<button type="button" class="sib-guests-trigger" hidden
		        aria-haspopup="dialog" aria-expanded="false"
		        aria-controls="<?php echo esc_attr( $sibooking_uid ); ?>-pop"
		        aria-describedby="<?php echo esc_attr( $sibooking_uid ); ?>-title">
			<span class="sib-guests-trigger-text"></span>
			<span class="sib-guests-caret" aria-hidden="true"></span>
		</button>
		<div class="sib-guests-pop" id="<?php echo esc_attr( $sibooking_uid ); ?>-pop" role="dialog" aria-labelledby="<?php echo esc_attr( $sibooking_uid ); ?>-title">
	<?php endif; ?>

	<?php
	foreach ( $sibooking_rows as $sibooking_key => $sibooking_row ) :
		$sibooking_rid   = $sibooking_uid . '-' . sanitize_html_class( $sibooking_key );
		$sibooking_label = (string) $sibooking_row['label'];
		$sibooking_value = isset( $sibooking_row['default'] ) ? (int) $sibooking_row['default'] : 0;
		?>
		<div class="sib-guests-row" role="group" aria-labelledby="<?php echo esc_attr( $sibooking_rid ); ?>-label"
		     data-key="<?php echo esc_attr( $sibooking_key ); ?>"
		     data-min="<?php echo esc_attr( (string) (int) $sibooking_row['min'] ); ?>"
		     data-max="<?php echo esc_attr( null === $sibooking_row['max'] ? '' : (string) (int) $sibooking_row['max'] ); ?>"
		     data-per-unit="<?php echo esc_attr( empty( $sibooking_row['per_unit'] ) ? '' : (string) (int) $sibooking_row['per_unit'] ); ?>"
		     data-counts="<?php echo ! empty( $sibooking_row['counts'] ) ? '1' : '0'; ?>">
			<span class="sib-guests-text">
				<label class="sib-guests-label" id="<?php echo esc_attr( $sibooking_rid ); ?>-label" for="<?php echo esc_attr( $sibooking_rid ); ?>"><?php echo esc_html( $sibooking_label ); ?></label>
				<?php if ( ! empty( $sibooking_row['note'] ) ) : ?>
					<span class="sib-guests-note"><?php echo esc_html( $sibooking_row['note'] ); ?></span>
				<?php endif; ?>
			</span>
			<span class="sib-guests-stepper">
				<?php if ( 'plain' !== $sibooking_layout ) : ?>
					<button type="button" class="sib-guests-btn sib-guests-minus" hidden
					        aria-controls="<?php echo esc_attr( $sibooking_rid ); ?>"
					        aria-label="<?php echo esc_attr( sprintf( /* translators: %s: what is counted, e.g. "adults" */ __( 'Fewer %s', 'sales-igniter-rentals-bookings-lite' ), $sibooking_lower( $sibooking_label ) ) ); ?>">
						<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 12h12"></path></svg>
					</button>
				<?php endif; ?>
				<input type="number" class="sib-guests-input" id="<?php echo esc_attr( $sibooking_rid ); ?>"
				       name="<?php echo esc_attr( \Sibooking\Model\Guests::PREFIX . $sibooking_key ); ?>"
				       value="<?php echo esc_attr( (string) $sibooking_value ); ?>"
				       min="<?php echo esc_attr( (string) (int) $sibooking_row['min'] ); ?>"
				       <?php if ( null !== $sibooking_row['max'] ) : ?>max="<?php echo esc_attr( (string) (int) $sibooking_row['max'] ); ?>"<?php endif; ?>
				       step="1" inputmode="numeric">
				<?php if ( 'plain' !== $sibooking_layout ) : ?>
					<output class="sib-guests-value" for="<?php echo esc_attr( $sibooking_rid ); ?>" aria-live="polite" hidden><?php echo esc_html( (string) $sibooking_value ); ?></output>
					<button type="button" class="sib-guests-btn sib-guests-plus" hidden
					        aria-controls="<?php echo esc_attr( $sibooking_rid ); ?>"
					        aria-label="<?php echo esc_attr( sprintf( /* translators: %s: what is counted, e.g. "adults" */ __( 'More %s', 'sales-igniter-rentals-bookings-lite' ), $sibooking_lower( $sibooking_label ) ) ); ?>">
						<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 12h12M12 6v12"></path></svg>
					</button>
				<?php endif; ?>
			</span>
			<span class="sib-guests-why" aria-live="polite"></span>
		</div>
	<?php endforeach; ?>

	<?php if ( $sibooking_multi ) : ?>
			<div class="sib-guests-foot">
				<button type="button" class="sib-guests-done"><?php esc_html_e( 'Done', 'sales-igniter-rentals-bookings-lite' ); ?></button>
			</div>
		</div>
		<input type="hidden" class="sib-guests-total" name="<?php echo esc_attr( \Sibooking\Model\Guests::PREFIX . 'guests' ); ?>" value="">
	<?php endif; ?>

	<?php
	// each unit holds so many guests: say how many, beside How many (or once, when there is one to book)
	if ( 'unit' === $sibooking_config['mode'] && null !== $sibooking_config['max'] ) :
		$sibooking_fits_product = function_exists( 'wc_get_product' ) && ! empty( $sibooking_config['product_id'] ) ? wc_get_product( $sibooking_config['product_id'] ) : null;
		$sibooking_fits_one     = $sibooking_fits_product && ( $sibooking_fits_product->is_sold_individually() || ( $sibooking_fits_product->managing_stock() && (int) $sibooking_fits_product->get_stock_quantity() <= 1 ) );
		$sibooking_fits_max     = (int) $sibooking_config['max'];
		?>
		<p class="sib-guests-fits"><?php
			echo esc_html( $sibooking_fits_one
				/* translators: %d: the most guests the rental takes */
				? sprintf( _n( 'Fits up to %d guest.', 'Fits up to %d guests.', $sibooking_fits_max, 'sales-igniter-rentals-bookings-lite' ), $sibooking_fits_max )
				/* translators: %d: the most guests one unit takes */
				: sprintf( _n( 'Each one fits up to %d guest.', 'Each one fits up to %d guests.', $sibooking_fits_max, 'sales-igniter-rentals-bookings-lite' ), $sibooking_fits_max ) );
		?></p>
	<?php endif; ?>

	<p class="sib-guests-msg" aria-live="polite" hidden></p>
</div>
