<?php

namespace Sibooking\Admin;

use Sibooking\Model\Emails\Defaults;
use Sibooking\Model\Emails\MergeTags;
use Sibooking\Model\Emails\Settings;
use Sibooking\Model\Reminders\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Emails section of Rentals > Settings, wired to WooCommerce's own storage.
 *
 * WHY THIS IS A BRIDGE AND NOT A COPY. Every value on this screen already has a
 * home: WooCommerce keeps each email's settings in `woocommerce_{id}_settings` and
 * WooCommerce > Settings > Emails still reads and writes it. If our screen kept its
 * own ACF options rows the two would disagree the first time somebody used the other
 * one, and a shop that had already customised a subject would open our screen and
 * see it blank. So the ACF fields store NOTHING. They are intercepted at ACF's
 * metadata layer -- `acf/pre_load_metadata`, `acf/pre_update_metadata`,
 * `acf/pre_delete_metadata`, which are keyed by field NAME and sit under every field
 * type including the repeater -- and read and write the WooCommerce option instead.
 *
 * The metadata layer is the right seam, not `acf/load_value`: the repeater's
 * render_field() reads its row count straight out of `acf_get_metadata_by_field()`
 * and never calls `acf_get_value()`, so a value-layer bridge renders an empty
 * repeater no matter what it returns.
 *
 * THE TRANSLATION RULE. The boxes are pre-filled with the real shipped wording so an
 * owner can see and edit what we send, rather than guessing at an empty box. But
 * these emails render in the CUSTOMER's locale (Includes\Emails\CustomerLocale), and
 * the shipped wording is a `__()` call evaluated at send time -- so storing a literal
 * default would hand every French customer English. A submitted value that is still
 * one of ours is therefore stored as empty (Defaults::isShipped()), and an empty
 * value falls back through `__()`. An owner who really does edit the wording is told,
 * in place, that their text goes to every customer unless they add a row for that
 * language.
 */
class EmailSettings {

	/** Every bridged ACF field name starts with this. */
	const PREFIX = 'sibooking_email_';

	/** ACF field name suffix => the key inside woocommerce_{id}_settings. */
	const SLOTS = [
		'enabled'    => 'enabled',
		'subject'    => 'subject',
		'heading'    => 'heading',
		'body'       => 'body',
		'bodies'     => 'bodies',
		'additional' => 'additional_content',
		'bcc'        => 'adminbcc',
		'type'       => 'email_type',
	];

	/** Sub-field names inside the "Other languages" repeater. */
	const ROW_LOCALE = 'sibooking_email_locale';
	const ROW_BODY   = 'sibooking_email_body';

	public function init() {
		add_filter( 'acf/pre_load_metadata', [ $this, 'load_metadata' ], 10, 4 );
		add_filter( 'acf/pre_update_metadata', [ $this, 'update_metadata' ], 10, 5 );
		add_filter( 'acf/pre_delete_metadata', [ $this, 'delete_metadata' ], 10, 4 );

		// every reminder kind's fields (field_sibmail_<kind>_intro / _body / _tags / _loc),
		// including the kinds another plugin adds
		add_filter( 'acf/load_field', [ $this, 'kind_field' ] );
		add_filter( 'acf/load_field/key=field_sibmail_intro', [ $this, 'section_intro_field' ] );
		add_filter( 'acf/load_field/key=field_sibmail_wc_link', [ $this, 'wc_link_field' ] );

		// once every plugin has registered its kinds
		add_action( 'init', [ $this, 'hook_wc_settings' ], 20 );
	}

	/**
	 * The two keys this bridge adds live in the same option as the rest, so they must
	 * survive a save on WooCommerce's own screen -- and a default posted back unedited
	 * there must not be stored either.
	 */
	public function hook_wc_settings() {
		foreach ( Defaults::emailIds() as $kind => $emailId ) {
			add_filter( 'woocommerce_settings_api_sanitized_fields_' . $emailId, [ $this, 'sanitize_wc_fields' ], 10, 1 );
		}
	}

	/** `acf/load_field`: the per-kind fields of the Emails section. */
	public function kind_field( $field ) {
		if ( ! is_array( $field ) || empty( $field['key'] ) || 0 !== strpos( (string) $field['key'], 'field_sibmail_' ) ) {
			return $field;
		}
		$kinds = implode( '|', array_map( 'preg_quote', Defaults::kinds() ) );
		if ( ! preg_match( '/^field_sibmail_(' . $kinds . ')_(intro|body|tags|loc)$/', (string) $field['key'], $m ) ) {
			return $field;
		}
		switch ( $m[2] ) {
			case 'intro':
				return $this->intro_field( $field );
			case 'body':
				return $this->body_field( $field );
			case 'tags':
				return $this->tags_field( $field );
		}
		return $this->locale_choices( $field );
	}

	/* ------------------------------------------------------- the ACF bridge */

	/**
	 * `acf/pre_load_metadata`. Returning anything but null short-circuits ACF's own
	 * read; the sentinel '__return_null' is ACF's way of saying "handled, no value".
	 *
	 * @param null|mixed   $null
	 * @param int|string   $post_id
	 * @param string       $name
	 * @param bool         $hidden
	 * @return mixed
	 */
	public function load_metadata( $null, $post_id, $name, $hidden = false ) {
		$slot = $this->resolve( $post_id, $name );
		if ( ! $slot ) {
			return $null;
		}
		// The reference keys ACF stores beside a value ('_name' => field key) have no
		// home in the WooCommerce option and the options store does not check them.
		if ( $hidden ) {
			return '__return_null';
		}

		$value = $this->read( $slot );

		return null === $value ? '__return_null' : $value;
	}

	/** `acf/pre_update_metadata`. Returning non-null means "written, do not store". */
	public function update_metadata( $null, $post_id, $name, $value, $hidden = false ) {
		$slot = $this->resolve( $post_id, $name );
		if ( ! $slot ) {
			return $null;
		}
		if ( $hidden ) {
			return true;
		}
		// ACF hands this filter the value as it came in $_POST, still slashed by
		// wp_magic_quotes(), and unslashes it itself only on its own way to
		// update_option() / update_metadata(). Writing it as given stored a backslash
		// before every quote, one more layer on every Save of the settings page -- the
		// shipped body's <a href="{map_link}"> then lost its address.
		$this->write( $slot, wp_unslash( $value ) );
		return true;
	}

	/** `acf/pre_delete_metadata`. */
	public function delete_metadata( $null, $post_id, $name, $hidden = false ) {
		$slot = $this->resolve( $post_id, $name );
		if ( ! $slot ) {
			return $null;
		}
		if ( $hidden ) {
			return true;
		}
		$this->erase( $slot );
		return true;
	}

	/**
	 * Which email setting, if any, an ACF metadata name is standing in for.
	 *
	 * @return array{kind:string,email:string,slot:string,row:int|null,cell:string}|null
	 */
	private function resolve( $post_id, $name ) {
		$name = (string) $name;
		if ( 0 !== strpos( $name, self::PREFIX ) ) {
			return null;
		}
		if ( ! $this->is_options( $post_id ) ) {
			return null;
		}

		$kinds = implode( '|', Defaults::kinds() );

		// a cell of the "Other languages" repeater
		if ( preg_match( '/^' . self::PREFIX . '(' . $kinds . ')_bodies_(\d+)_(' . self::ROW_LOCALE . '|' . self::ROW_BODY . ')$/', $name, $m ) ) {
			return [
				'kind'  => $m[1],
				'email' => Defaults::emailId( $m[1] ),
				'slot'  => 'bodies',
				'row'   => (int) $m[2],
				'cell'  => self::ROW_LOCALE === $m[3] ? 'locale' : 'body',
			];
		}

		if ( ! preg_match( '/^' . self::PREFIX . '(' . $kinds . ')_([a-z_]+)$/', $name, $m ) ) {
			return null;
		}
		if ( ! isset( self::SLOTS[ $m[2] ] ) ) {
			return null;
		}

		return [
			'kind'  => $m[1],
			'email' => Defaults::emailId( $m[1] ),
			'slot'  => $m[2],
			'row'   => null,
			'cell'  => '',
		];
	}

	/** ACF's options store, i.e. the settings page -- not a post or a user. */
	private function is_options( $post_id ) {
		if ( 'options' === $post_id || 'option' === $post_id ) {
			return true;
		}
		if ( ! function_exists( 'acf_decode_post_id' ) ) {
			return false;
		}
		$decoded = acf_decode_post_id( $post_id );
		return isset( $decoded['type'] ) && 'option' === $decoded['type'];
	}

	/** @return mixed null when there is nothing to show */
	private function read( array $slot ) {
		$emailId = $slot['email'];

		if ( 'bodies' === $slot['slot'] ) {
			$rows = Settings::bodies( $emailId );
			if ( null === $slot['row'] ) {
				// the repeater's row count; ACF stores '' for none
				return $rows ? count( $rows ) : '';
			}
			return isset( $rows[ $slot['row'] ][ $slot['cell'] ] ) ? $rows[ $slot['row'] ][ $slot['cell'] ] : null;
		}

		$key    = self::SLOTS[ $slot['slot'] ];
		$stored = Settings::get( $emailId, $key, null );

		switch ( $slot['slot'] ) {
			case 'enabled':
				// a reminder email that was never configured is on, exactly as WC_Email has it
				return ( null === $stored || 'yes' === $stored ) ? 1 : 0;

			case 'subject':
			case 'heading':
			case 'body':
				$value = trim( (string) $stored );
				// nothing stored: show the real wording, not a grey hint
				return '' === $value ? Defaults::slot( $slot['kind'], $slot['slot'] ) : $value;

			case 'type':
				return '' === (string) $stored ? 'html' : (string) $stored;
		}

		return null === $stored ? '' : (string) $stored;
	}

	private function write( array $slot, $value ) {
		$emailId = $slot['email'];

		if ( 'bodies' === $slot['slot'] ) {
			$rows = Settings::bodies( $emailId );
			if ( null === $slot['row'] ) {
				$count = '' === $value ? 0 : (int) $value;
				$rows  = array_slice( $rows, 0, max( 0, $count ) );
				Settings::set( $emailId, 'bodies', array_values( $rows ) );
				return;
			}
			$row = isset( $rows[ $slot['row'] ] ) ? $rows[ $slot['row'] ] : [ 'locale' => '', 'body' => '' ];
			$row[ $slot['cell'] ] = 'body' === $slot['cell'] ? Defaults::normaliseText( $value ) : (string) $value;
			$rows[ $slot['row'] ] = $row;
			ksort( $rows );
			Settings::set( $emailId, 'bodies', array_values( $rows ) );
			return;
		}

		$key = self::SLOTS[ $slot['slot'] ];

		switch ( $slot['slot'] ) {
			case 'enabled':
				Settings::set( $emailId, $key, $value ? 'yes' : 'no' );
				return;

			case 'subject':
			case 'heading':
			case 'body':
				Settings::set( $emailId, $key, self::normalise( $slot['kind'], $slot['slot'], $value ) );
				return;
		}

		Settings::set( $emailId, $key, (string) $value );
	}

	private function erase( array $slot ) {
		if ( 'bodies' === $slot['slot'] ) {
			if ( null === $slot['row'] ) {
				Settings::set( $slot['email'], 'bodies', [] );
				return;
			}
			$rows = Settings::bodies( $slot['email'] );
			unset( $rows[ $slot['row'] ] );
			Settings::set( $slot['email'], 'bodies', array_values( $rows ) );
			return;
		}
		Settings::set( $slot['email'], self::SLOTS[ $slot['slot'] ], '' );
	}

	/**
	 * A wording that is still ours is stored as empty, so the translated default keeps
	 * answering for every customer's own language. What IS stored is normalised first
	 * (LF line breaks, no trailing whitespace) -- a <textarea> comes back from the
	 * browser with CRLF whatever it was rendered with, and storing that would make the
	 * option differ from the same text saved through the REST API or WP-CLI, and make
	 * the shipped-default comparison miss on the next save.
	 */
	public static function normalise( $kind, $slot, $value ) {
		$value = Defaults::normaliseText( $value );
		return Defaults::isShipped( $kind, $slot, $value ) ? '' : $value;
	}

	/* ------------------------------------------- WooCommerce's own screen */

	/**
	 * `woocommerce_settings_api_sanitized_fields_{id}`: the same normalisation, on
	 * the WooCommerce side, so the two screens cannot disagree about what "unchanged"
	 * means. `bodies` is not a form field there and survives untouched, because
	 * WC_Settings_API::process_admin_options() merges the sanitized fields over the
	 * stored array rather than replacing it.
	 */
	public function sanitize_wc_fields( $fields ) {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		$emailId = str_replace( 'woocommerce_settings_api_sanitized_fields_', '', (string) current_filter() );
		$kind    = Defaults::kindForEmailId( $emailId );
		if ( '' === $kind ) {
			return $fields;
		}
		foreach ( [ 'body', 'subject', 'heading' ] as $slot ) {
			if ( isset( $fields[ $slot ] ) ) {
				$fields[ $slot ] = self::normalise( $kind, $slot, $fields[ $slot ] );
			}
		}
		return $fields;
	}

	/* ------------------------------------------------------ field decoration */

	/** What this part of the section is, said once, above the reminder emails. */
	public function section_intro_field( $field ) {
		if ( ! is_array( $field ) ) {
			return $field;
		}
		$field['message'] = '<h3 class="sib-email-head">' . esc_html__( 'What the reminder emails say', 'sales-igniter-rentals-bookings-lite' ) . '</h3>'
			. '<p class="description">'
			. esc_html__( 'Each reminder is a normal WooCommerce email and is stored with the rest of them, so anything you change here shows up in WooCommerce → Settings → Emails as well, and anything you changed there is already filled in below.', 'sales-igniter-rentals-bookings-lite' )
			. '</p>';
		$field['esc_html'] = 0;
		return self::wide( $field );
	}

	/**
	 * W-51: a heading or a note without a label spans the row. In the settings grid
	 * (label | input) it otherwise sits in the input column, so each email's title read as
	 * if the page jumped to a right-hand column.
	 */
	private static function wide( array $field ) {
		$wrapper          = isset( $field['wrapper'] ) && is_array( $field['wrapper'] ) ? $field['wrapper'] : [];
		$class            = trim( (string) ( $wrapper['class'] ?? '' ) );
		$wrapper['class'] = false === strpos( ' ' . $class . ' ', ' sib-wide ' ) ? trim( $class . ' sib-wide' ) : $class;
		$field['wrapper'] = $wrapper;
		return $field;
	}

	/**
	 * W-51: the warning under an email's title when it is switched on but nothing sends it
	 * (no active timing of its kind, including timings a channel plugin adds on
	 * `sibooking_reminder_rules`), or '' when it is fine.
	 */
	public static function noTimingWarning( $kind ) {
		$emailId = Defaults::emailId( $kind );
		if ( '' === $emailId || 'no' === Settings::get( $emailId, 'enabled', 'yes' ) || self::isEvent( $kind ) ) {
			return '';
		}
		foreach ( Rules::all() as $rule ) {
			if ( $rule instanceof \Sibooking\Model\Reminders\Rule && $rule->kind === $kind ) {
				return '';
			}
		}
		return sprintf(
			/* translators: %s: the reminder's name, e.g. "Pickup reminder" */
			__( 'This email is on, but no timing for it is switched on above, so it is never sent. Add a row under "%s" above, or switch one on.', 'sales-igniter-rentals-bookings-lite' ),
			Defaults::label( $kind )
		);
	}

	/** An email its plugin sends when something happens (Rules::kinds()): no timing decides it. */
	private static function isEvent( $kind ) {
		$def = Rules::kind( $kind );
		return $def && ! empty( $def['event'] );
	}

	/** The per-email heading, with the deep link to that email in WooCommerce. */
	public function intro_field( $field ) {
		if ( ! is_array( $field ) ) {
			return $field;
		}
		$kind    = $this->kind_from_key( $field['key'] ?? '' );
		$emailId = Defaults::emailId( $kind );
		if ( '' === $emailId ) {
			return $field;
		}

		$field['message'] = '<h3 class="sib-email-head">' . esc_html( Defaults::label( $kind ) ) . '</h3>'
			. '<p class="description">' . esc_html( Defaults::blurb( $kind ) ) . ' '
			. ( self::isEvent( $kind ) ? '' : esc_html__( 'When it is sent is set with the reminder timings above; this is what it says.', 'sales-igniter-rentals-bookings-lite' ) . ' ' )
			. '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email&section=' . $emailId ) ) . '">'
			. esc_html__( 'Open this email in WooCommerce', 'sales-igniter-rentals-bookings-lite' ) . '</a></p>';
		$warning = self::noTimingWarning( $kind );
		if ( '' !== $warning ) {
			$field['message'] .= '<p class="sib-email-warning" role="note">' . esc_html( $warning ) . '</p>';
		}
		$field['esc_html'] = 0;

		return self::wide( $field );
	}

	/** The one-customer-one-language warning. Short: it becomes a hover tooltip. */
	public function body_field( $field ) {
		if ( ! is_array( $field ) ) {
			return $field;
		}
		$field['instructions'] =
			esc_html__( 'This is what we send. Edit it freely — but an edited wording goes to every customer unless you add a row for their language below. Leave the box empty to go back to the wording we ship, which is already translated.', 'sales-igniter-rentals-bookings-lite' )
			. '<br><br>' . esc_html__( 'This is the whole email. {items} lists every product with its own pickup and return date — one order can have lines running on different dates — while {pickup} and {return} are the earliest and latest across them.', 'sales-igniter-rentals-bookings-lite' );

		return $field;
	}

	/**
	 * The merge-tag palette, INLINE under the box rather than in the field's
	 * instructions.
	 *
	 * Instructions on this screen are turned into a hover tooltip (acf-tooltip.css),
	 * which is a 340px box that only appears while the pointer is on a small "?" --
	 * the wrong place for a twelve-item reference somebody reads while typing into
	 * the field below it. A `message` field renders in place and stays there.
	 */
	public function tags_field( $field ) {
		if ( ! is_array( $field ) ) {
			return $field;
		}
		// W-51: the list is the same for every email, so it is printed once, under the first
		// one; the others point to it
		$kinds = Defaults::kinds();
		$kind  = $this->kind_from_key( $field['key'] ?? '' );
		if ( '' !== $kind && $kinds && reset( $kinds ) !== $kind ) {
			$field['message']  = '<p class="description sib-tags-head"><strong>'
				. esc_html__( 'Merge tags', 'sales-igniter-rentals-bookings-lite' ) . '</strong> '
				. sprintf(
					/* translators: %s: the first email's name, e.g. "Pickup reminder" */
					esc_html__( 'are the same in every email: see the list under %s.', 'sales-igniter-rentals-bookings-lite' ),
					'<a href="#sib-merge-tags">' . esc_html( Defaults::label( (string) reset( $kinds ) ) ) . '</a>'
				) . '</p>';
			$field['esc_html'] = 0;
			return $field;
		}
		$tags = [];
		foreach ( MergeTags::palette() as $tag => $what ) {
			$tags[] = '<li><code>{' . esc_html( $tag ) . '}</code> <span>' . esc_html( $what ) . '</span></li>';
		}

		$field['message']  = '<p class="description sib-tags-head"><strong>'
			. esc_html__( 'Merge tags', 'sales-igniter-rentals-bookings-lite' ) . '</strong></p>'
			. '<ul class="sib-merge-tags" id="sib-merge-tags">' . implode( '', $tags ) . '</ul>';
		$field['esc_html'] = 0;

		return $field;
	}

	/** Every locale the site can actually render, plus the ones we ship wording for. */
	public function locale_choices( $field ) {
		if ( ! is_array( $field ) ) {
			return $field;
		}
		$locales = Defaults::LOCALES;
		if ( function_exists( 'get_available_languages' ) ) {
			$locales = array_merge( $locales, get_available_languages() );
		}
		$choices = [];
		foreach ( array_unique( $locales ) as $locale ) {
			$choices[ $locale ] = $locale;
		}
		ksort( $choices );
		$field['choices'] = $choices;
		return $field;
	}

	/**
	 * The one thing we deliberately do NOT duplicate: the look of the email around
	 * the wording. It is WooCommerce's, it is shared with every other email the shop
	 * sends, and a second copy of it here would be a second answer.
	 */
	public function wc_link_field( $field ) {
		if ( ! is_array( $field ) ) {
			return $field;
		}
		$field['message'] = '<p class="description">'
			. esc_html__( 'The header image, the base, background and body colors and the footer text are shared by every email your store sends, so they stay in WooCommerce.', 'sales-igniter-rentals-bookings-lite' )
			. ' <a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email' ) ) . '">'
			. esc_html__( 'Open WooCommerce → Settings → Emails', 'sales-igniter-rentals-bookings-lite' ) . '</a></p>';
		$field['esc_html'] = 0;
		return self::wide( $field );
	}

	private function kind_from_key( $key ) {
		$kinds = implode( '|', array_map( 'preg_quote', Defaults::kinds() ) );
		if ( preg_match( '/^field_sibmail_(' . $kinds . ')_/', (string) $key, $m ) ) {
			return $m[1];
		}
		return '';
	}
}
