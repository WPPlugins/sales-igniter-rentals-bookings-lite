<?php

namespace Sibooking\Includes\Emails;

use Sibooking\Model\Emails\Defaults;
use Sibooking\Model\Emails\MergeTags;
use Sibooking\Model\Emails\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The editable wording of the three reminder emails.
 *
 * Before this, every word a customer read was hardcoded PHP inside
 * templates/emails/*.php: a shop owner could change the subject and the heading and
 * nothing else. The body now lives in the same WooCommerce option as the rest of the
 * email's settings (Model\Emails\Settings) and is rendered through the merge tags in
 * Model\Emails\MergeTags -- the same vocabulary the Text messages tab uses.
 *
 * EVERYTHING A CUSTOMER READS IS NOW IN THE BODY (1.0.6). The list of products is
 * {items}, the shop address is {store_address} and the map is an anchor around
 * {map_link}; the templates print the header, the body, the additional content and
 * the footer, and nothing else. Until 1.0.6 the list and the address were printed by
 * the templates after the body, which meant the box on the settings screen was not
 * what sends: the address could not be moved, reworded or removed, and WooCommerce's
 * own email preview -- a dummy order with no bookings on it -- showed no items at all.
 *
 * $items IS THE FILTERED OCCURRENCE, NOT THE ORDER. Includes\Reminders keeps only
 * the booking rows whose anchor resolves to this rule's due moment and then narrows
 * again through stillOutstanding(); that array is what arrives here and what {items}
 * renders. Reading the lines off $this->object instead would be tidier and would
 * tell a customer to bring back a trailer that is not due for another week.
 *
 * Used with CustomerLocale, which has already switched the locale by the time
 * get_body() is called, so an unset body falls back to `__()` in the customer's own
 * language.
 */
trait ReminderBody {

	/** The reminder kind ('pickup', 'return', or one another plugin added), from the WooCommerce email id. */
	public function sibooking_kind() {
		return Defaults::kindForEmailId( $this->id );
	}

	public function get_default_subject() {
		return Defaults::subject( $this->sibooking_kind() );
	}

	public function get_default_heading() {
		return Defaults::heading( $this->sibooking_kind() );
	}

	/** The wording we ship, in whatever locale is current. */
	public function get_default_body() {
		return Defaults::body( $this->sibooking_kind() );
	}

	/**
	 * The raw body for this send: the owner's row for the customer's language, else
	 * the owner's main body, else the shipped default. Read straight from the option
	 * rather than through WC_Settings_API::get_option(), which caches a returned
	 * fallback back onto the shared WC_Email instance -- the bug 1.0.65 fixed.
	 */
	public function sibooking_raw_body() {
		return Settings::body( $this->id );
	}

	/**
	 * The body with its merge tags filled in for this order.
	 *
	 * @param array[] $items the filtered occurrence rows -- see the class docblock
	 * @param bool    $plain build {items} and {store_address} as text, not as HTML
	 */
	public function get_body( array $items = [], $plain = false ) {
		$body = $this->sibooking_raw_body();
		$vars = MergeTags::forOrder( $this->object instanceof \WC_Order ? $this->object : null, $items, (bool) $plain );

		/**
		 * The rendered body of a reminder email, after merge tags.
		 *
		 * @since 1.0.5
		 *
		 * @param string         $body
		 * @param \WC_Email      $email
		 * @param array[]        $items booking rows
		 */
		return (string) apply_filters( 'sibooking_email_body', MergeTags::apply( $body, $vars ), $this, $items );
	}

	/** Everything the templates need, for both formats. */
	public function sibooking_template_args( array $items, $plain, $extra = [] ) {
		return array_merge(
			[
				'order'              => $this->object,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => (bool) $plain,
				'email'              => $this,
				'items'              => $items,
				'body'               => $this->get_body( $items, (bool) $plain ),
				// kept for themes that already override a template and read them
				'store_address'      => Settings::storeAddress(),
			],
			$extra
		);
	}

	/**
	 * The `body` form field, so WooCommerce > Settings > Emails edits the same value
	 * our own screen does. The language rows are ours only -- a WC_Settings_API form
	 * has no repeater -- and survive a save there untouched, because
	 * process_admin_options() merges over the stored array.
	 */
	public function sibooking_body_form_field() {
		$tags = [];
		foreach ( MergeTags::palette() as $tag => $what ) {
			$tags[] = '<code>{' . $tag . '}</code> ' . $what;
		}

		return [
			'title'       => __( 'Email body', 'sales-igniter-rentals-bookings-lite' ),
			'type'        => 'textarea',
			'css'         => 'width:400px; height: 150px;',
			'default'     => $this->get_default_body(),
			'description' => __( 'The whole email, apart from the header and footer your shop uses everywhere. {items} prints every product with its own pickup and return date, {store_address} your shop address, and {map_link} a Google Maps address for it.', 'sales-igniter-rentals-bookings-lite' )
				. '<br><br>' . __( 'An edited wording is sent to every customer whatever language they booked in; leave it empty to use the wording we ship, which is already translated. Per-language wording is edited in Rentals → Settings → Emails.', 'sales-igniter-rentals-bookings-lite' )
				. '<br><br>' . implode( '<br>', $tags ),
		];
	}
}
