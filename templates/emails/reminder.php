<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- woocommerce_email_header / woocommerce_email_footer are WooCommerce's own email template hooks, fired as every WooCommerce email template fires them

/**
 * Rental return reminder email (HTML)
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/reminder.php.
 *
 * HOWEVER, on occasion the plugin will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility.
 *
 * THERE IS NOTHING LEFT IN HERE THAT A CUSTOMER READS. The header, the body, the
 * additional content and the footer -- that is the whole file. Every word is
 * $body, edited in Rentals > Settings > Emails (or in WooCommerce > Settings >
 * Emails) and rendered through Sibooking\Model\Emails\MergeTags.
 *
 * Until 1.0.6 this file also printed the item list and the store address, after
 * the body and in wording nobody could change. That made the settings box a lie:
 * a shop owner could see the address in a real email and not find it anywhere in
 * the box, and WooCommerce's email preview -- a dummy order carrying no bookings
 * -- rendered no items at all. They are merge tags now: {items} prints every
 * product with its own pickup and return date, {store_address} the shop address,
 * and {map_link} a Google Maps address to put in a link.
 *
 * $items and $store_address are still passed in, for a theme that already
 * overrides this file and reads them.
 *
 * @see https://docs.woocommerce.com/document/template-structure/
 * @package Sibooking\Templates\Emails\HTML
 * @version 1.0.6
 */

defined( 'ABSPATH' ) || exit;

/*
 * @hooked WC_Emails::email_header() Output the email header
 */
// WooCommerce's own email hook, fired exactly as its email templates do.
do_action( 'woocommerce_email_header', $email_heading, $email );

if ( ! empty( $body ) ) {
	echo wp_kses_post( wpautop( wptexturize( $body ) ) );
}

/**
 * Show user-defined additional content - this is set in each email's settings.
 */
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

/*
 * @hooked WC_Emails::email_footer() Output the email footer
 */
// WooCommerce's own email hook, fired exactly as its email templates do.
do_action( 'woocommerce_email_footer', $email );
