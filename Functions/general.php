<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/**
 * The Settings options page. Registered on acf/init (ACF's documented hook for
 * options pages, and what the add-ons' options pages already do) rather than
 * when this file loads: registering it at plugin-include time made the field
 * framework translate its default labels before `init`, which WordPress 6.7+
 * reports as a "translation loading triggered too early" notice when the site
 * runs Secure Custom Fields instead of the bundled ACF Pro.
 */
add_action( 'acf/init', 'sibooking_add_settings_options_page' );
function sibooking_add_settings_options_page() {
    if ( ! function_exists( 'acf_add_options_page' ) ) {
        return;
    }
    acf_add_options_page(array(
        'page_title' 	=> 'Rentals & Bookings Settings',
        'menu_title'	=> 'Settings',
        'menu_slug' 	=> 'sibooking-settings',
        'redirect'		=> false,
        'parent_slug'   => 'sibooking-inventory-report',
        // Without it ACF falls back to edit_posts, so Authors and Contributors could
        // open and save every rental setting. Shop managers and administrators only.
        'capability'    => \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::CONFIGURE ),
    ));
}
/**
 * Is this product rented by date (the product's "Enable Booking" switch)?
 *
 * Reads the value ACF stores for the true/false field straight from post meta
 * (review findings PERF-02 and BOOT-04): this runs wherever a price is shown -- every
 * product in every loop, the cart, the mini cart -- and get_field() cost a field
 * lookup and formatting each time, on top of the storefront needing a custom-fields
 * plugin just to answer it. ACF formats a true/false value as "not empty", with a
 * default of off, which is exactly what this returns. Null-safe: anything that is not
 * a product or a product id is not a rental (it used to fatal on null).
 *
 * @param \WC_Product|int|null $product
 * @return bool
 */
function sibooking_is_booking($product = null) {
    // a variation is a rental when its product is: the rental settings live on the parent
    // (up to 1.0.9 a variation read its own meta, found none, and every variable rental's
    // order reduced WooCommerce's stock and got no price quote)
    if ($product instanceof \WC_Product) {
        $id = $product->is_type('variation') && $product->get_parent_id() ? (int) $product->get_parent_id() : $product->get_id();
    } elseif (is_numeric($product)) {
        $id = (int) $product;
        if ($id > 0 && 'product_variation' === get_post_type($id)) {
            $id = (int) wp_get_post_parent_id($id);
        }
    } else {
        return false;
    }
    return $id > 0 && ! empty( get_post_meta( $id, 'sibooking_enable_booking', true ) );
}

add_filter( 'woocommerce_data_stores', 'sibooking_register_data_stores', 10, 1 );

/**
 * Register data stores for bookings.
 *
 * The store is deprecated since 1.0.13 (nothing loads it, DEAD-01); this registration goes
 * with it in a later release.
 *
 * @param  array  $data_stores
 * @return array
 */
function sibooking_register_data_stores( $data_stores = array() ) {
    $data_stores['sibooking-booking'] = 'Sibooking\Model\DataStores\BookingDataStore';
    return $data_stores;
}





/**
 * The onward arrow used between a start and an end value ("Mon 14 Sep → Wed 16 Sep",
 * "Line total £40 → £55").
 *
 * It means "onward", not "rightwards", so on a right-to-left site it has to point
 * the other way. Nothing does this for us: U+2192 RIGHTWARDS ARROW has
 * Bidi_Mirrored=No, so the bidi algorithm reorders the text around it correctly and
 * still draws the glyph pointing right. (Contrast U+003E GREATER-THAN SIGN, which is
 * mirrored and does flip by itself -- which is why the "Rentals > Settings" menu
 * paths need no help and these do.)
 *
 * Returns a bare glyph, not escaped and not translated: callers escape their own
 * output, and an arrow is not a word.
 *
 * @return string '←' on an RTL site, '→' otherwise.
 */
function sibooking_onward_arrow() {
	return is_rtl() ? "\xE2\x86\x90" : "\xE2\x86\x92";
}

/**
 * Isolate a left-to-right run -- a phone number, an id, a time range, a version --
 * so the bidi algorithm cannot reorder it against surrounding Arabic or Hebrew text.
 *
 * The problem this solves: a masked number like "+1 310•••4123" is several runs of
 * European digits separated by neutral characters. In a right-to-left paragraph rule
 * N1 of the Unicode bidi algorithm gives those neutrals the paragraph's direction, so
 * the digit runs are laid out in reverse and the number reads "4123•••310 1+". The
 * digits themselves are right, the order of the groups is not -- which is worse than
 * ugly, because it is silently a different number.
 *
 * Uses U+2066 LEFT-TO-RIGHT ISOLATE / U+2069 POP DIRECTIONAL ISOLATE rather than a
 * <bdi> element on purpose: these are ordinary characters, so the same helper works
 * in HTML, in a WooCommerce order note, in a log line and in an email, and it
 * survives esc_html() and wp_kses_post() untouched.
 *
 * **On a left-to-right site this returns the string completely unchanged**, so it can
 * never affect an English shop.
 *
 * @param string $text the run to isolate
 * @return string
 */
function sibooking_bidi_ltr( $text ) {
	$text = (string) $text;
	if ( '' === $text || ! is_rtl() ) {
		return $text;
	}
	return "\xE2\x81\xA6" . $text . "\xE2\x81\xA9";
}
