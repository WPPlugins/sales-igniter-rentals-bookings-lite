<?php
/**
 * Rental return reminder email (plain text)
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/reminder.php.
 *
 * GENUINELY PLAIN. $body was built with the text/plain forms of {items} and
 * {store_address} -- real lines, not a stripped <ul> -- and MergeTags::plain()
 * then handles whatever markup the shop owner typed themselves, turning an
 * anchor into "text: https://..." rather than dropping the address on the floor.
 * Every line is still escaped with esc_html(), the way WooCommerce's own plain
 * templates do it. That does not leave "&amp;" in the customer's email:
 * WC_Email::get_content() and the multipart AltBody run the plain part through
 * $plain_search / $plain_replace, which turn &amp; &quot; &lt; &gt; and the
 * typographic entities back into characters. The one entity that pass does not
 * restore is &#039; (it deletes it), so each value is wptexturize()d first: its
 * straight apostrophes become the typographic ’ (U+2019), which esc_html()
 * leaves alone.
 *
 * @see https://docs.woocommerce.com/document/template-structure/
 * @package Sibooking\Templates\Emails\Plain
 * @version 1.0.6
 */

defined( 'ABSPATH' ) || exit;

$sibooking_plain = static function ( $sibooking_text ) {
	return \Sibooking\Model\Emails\MergeTags::plain( $sibooking_text );
};

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( $sibooking_plain( wptexturize( $email_heading ) ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

if ( ! empty( $body ) ) {
	echo esc_html( $sibooking_plain( wptexturize( $body ) ) );
	echo "\n\n";
}

echo "----------------------------------------\n\n";

/**
 * Show user-defined additional content - this is set in each email's settings.
 */
if ( $additional_content ) {
	echo esc_html( $sibooking_plain( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

// WooCommerce's own footer text filter, applied exactly as its plain templates apply it
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook, not this plugin's
echo esc_html( $sibooking_plain( wptexturize( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ) ) );
