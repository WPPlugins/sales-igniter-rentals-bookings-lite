<?php

namespace Sibooking\Includes\Emails;

use Sibooking\Model\Emails\Settings as EmailSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Email' ) ) {
	// WC_ABSPATH is WooCommerce's own root: the plugin does not load without WooCommerce
	if ( defined( 'WC_ABSPATH' ) ) {
		require_once WC_ABSPATH . 'includes/emails/class-wc-email.php';
	}
}

/**
 * Pickup Reminder email: "your rental starts tomorrow, here is what you are
 * collecting and where".
 *
 * Deliberately the same shape as Reminder -- same constructor, same
 * settings fields, same trigger() signature -- so the three are one family and a
 * shop configures them the same way. Templates live in templates/emails/pickup.php
 * and templates/emails/plain/pickup.php and a theme overrides them the standard
 * WooCommerce way at yourtheme/woocommerce/emails/pickup.php.
 *
 * The wording is editable: subject, heading and body come from
 * woocommerce_sibooking_pickup_settings, which Rentals > Settings > Emails and
 * WooCommerce > Settings > Emails both edit. See Includes\Emails\ReminderBody.
 *
 * @extends \WC_Email
 */
class Pickup extends \WC_Email {

	use CustomerLocale;
	use ReminderBody;

	/** @var array[] the booking rows this reminder is about */
	public $pickupItems;

	public function __construct() {
		$this->id             = 'sibooking_pickup';
		$this->title          = __( 'Pickup reminder', 'sales-igniter-rentals-bookings-lite' );
		$this->description    = __( 'Sent before the rental starts.', 'sales-igniter-rentals-bookings-lite' );
		$this->template_html  = 'emails/pickup.php';
		$this->template_plain = 'emails/plain/pickup.php';
		$this->template_base  = SIBOOKING_PLUGIN_ROOT . 'templates/';
		$this->placeholders   = [
			'{order_date}'   => '',
			'{order_number}' => '',
		];
		$this->customer_email = true;
		$this->pickupItems    = [];
		$this->email_type     = 'html';

		parent::__construct();
	}

	/**
	 * Trigger the sending of this email.
	 *
	 * @param int             $order_id    The order ID.
	 * @param \WC_Order|false $order       Order object.
	 * @param array[]         $pickupItems The booking rows being collected.
	 */
	public function trigger( $order_id, $order = false, $pickupItems = [] ) {
		$this->pickupItems = is_array( $pickupItems ) ? $pickupItems : [];

		if ( $order_id && ! is_a( $order, 'WC_Order' ) ) {
			$order = wc_get_order( $order_id );
		}

		if ( is_a( $order, 'WC_Order' ) ) {
			$this->object                         = $order;
			$this->recipient                      = $this->object->get_billing_email();
			$this->placeholders['{order_date}']   = wc_format_datetime( $this->object->get_date_created() );
			$this->placeholders['{order_number}'] = $this->object->get_order_number();
		}

		// after $this->object is set: the locale is resolved from the order
		$this->setup_locale();

		try {
			if ( $this->is_enabled() && $this->get_recipient() ) {
				$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}
		} finally {
			// a mailer that throws must not leave the whole request in another language
			$this->restore_locale();
		}
	}

	/**
	 * WooCommerce's email preview (Includes\Emails\Preview): booking rows for its dummy order's
	 * lines, so the sample shows the dates and the items. On each email, not in ReminderBody: an
	 * older add-on's email using that trait may have no sibooking_set_rows().
	 */
	public function sibooking_preview() {
		$this->sibooking_set_rows( Preview::rows( $this->object instanceof \WC_Order ? $this->object : null ) );
	}

	/** The booking rows this email is about (WooCommerce's preview sets sample ones). */
	public function sibooking_set_rows( array $rows ) {
		$this->pickupItems = $rows;
	}

	public function get_content_html() {
		return wc_get_template_html(
			$this->template_html,
			$this->template_args( false ),
			'',
			$this->template_base
		);
	}

	public function get_content_plain() {
		return wc_get_template_html(
			$this->template_plain,
			$this->template_args( true ),
			'',
			$this->template_base
		);
	}

	private function template_args( $plain ) {
		// `pickupItems` is kept beside `items` because a theme may already override
		// this template and read it by that name.
		return $this->sibooking_template_args(
			(array) $this->pickupItems,
			$plain,
			[ 'pickupItems' => (array) $this->pickupItems ]
		);
	}

	/** Kept as public API: the address block was first written here. */
	public static function store_address() {
		return EmailSettings::storeAddress();
	}

	public function get_default_additional_content() {
		return '';
	}

	public function init_form_fields() {
		/* translators: %s: list of placeholders */
		$placeholder_text  = sprintf( __( 'Available placeholders: %s', 'sales-igniter-rentals-bookings-lite' ), '<code>' . implode( '</code>, <code>', array_keys( $this->placeholders ) ) . '</code>' );
		$this->form_fields = [
			'enabled'            => [
				'title'   => __( 'Enable/Disable', 'sales-igniter-rentals-bookings-lite' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable this email notification', 'sales-igniter-rentals-bookings-lite' ),
				'default' => 'yes',
			],
			'adminbcc'           => [
				'title'       => __( 'BCC Admin Recipient(s)', 'sales-igniter-rentals-bookings-lite' ),
				'type'        => 'text',
				'description' => __( 'Enter admin recipients (comma separated) for this email. ', 'sales-igniter-rentals-bookings-lite' ),
				'placeholder' => '',
				'default'     => '',
				'desc_tip'    => true,
			],
			'subject'            => [
				'title'       => __( 'Subject', 'sales-igniter-rentals-bookings-lite' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => $placeholder_text,
				'placeholder' => $this->get_default_subject(),
				'default'     => '',
			],
			'heading'            => [
				'title'       => __( 'Email heading', 'sales-igniter-rentals-bookings-lite' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => $placeholder_text,
				'placeholder' => $this->get_default_heading(),
				'default'     => '',
			],
			'body'               => $this->sibooking_body_form_field(),
			'additional_content' => [
				'title'       => __( 'Additional content', 'sales-igniter-rentals-bookings-lite' ),
				'description' => __( 'Text to appear below the main email content.', 'sales-igniter-rentals-bookings-lite' ) . ' ' . $placeholder_text,
				'css'         => 'width:400px; height: 75px;',
				'placeholder' => __( 'N/A', 'sales-igniter-rentals-bookings-lite' ),
				'type'        => 'textarea',
				'default'     => $this->get_default_additional_content(),
				'desc_tip'    => true,
			],
			'email_type'         => [
				'title'       => __( 'Email type', 'sales-igniter-rentals-bookings-lite' ),
				'type'        => 'select',
				'description' => __( 'Choose which format of email to send.', 'sales-igniter-rentals-bookings-lite' ),
				'default'     => 'html',
				'class'       => 'email_type wc-enhanced-select',
				'options'     => $this->get_email_type_options(),
				'desc_tip'    => true,
			],
		];
	}
}
