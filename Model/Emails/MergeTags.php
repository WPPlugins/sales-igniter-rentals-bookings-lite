<?php

namespace Sibooking\Model\Emails;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The vocabulary a shop owner writes a reminder email in.
 *
 * It is DELIBERATELY THE SAME LIST the Text messages tab uses, tag for tag and
 * meaning for meaning, so that a shop that runs both channels learns one set of
 * words. The two renderers are separate on purpose -- an email is a document with a
 * header and a table, an SMS is 160 characters on a lock screen -- but the tags are
 * not.
 *
 *   {pickup}               3 Oct 2026 9:00 am   when the rental starts, one value
 *   {return}               6 Oct 2026 5:00 pm   when it is due back, one value
 *   {customer_first_name}  Jane                 billing first name, else "there"
 *   {shop_name}            Bay Area Rentals     WooCommerce store name
 *   {shop_phone}           +1 415 555 0134      Store phone (WooCommerce > Settings > General, Admin\StorePhone)
 *   {order_number}         18421                WooCommerce order number
 *   {pickup_date}          3 October 2026       when the rental starts
 *   {pickup_time}          9:00 am              in the site's time format
 *   {return_date}          6 October 2026       when it is due back
 *   {return_time}          5:00 pm
 *   {items}                a list                every product with its own dates
 *   {store_address}        12 Bay St, …          the shop's address, as WooCommerce formats it
 *   {map_link}             https://…maps…        a Google Maps URL for that address
 *   {link}                 https://…/view-order the customer's order page
 *
 * Nothing else is a tag. AN UNKNOWN TAG RENDERS AS EMPTY, never as the literal
 * "{pickup_time}": a customer must never receive an email with a curly brace in it,
 * and a test pins that.
 *
 * An order can carry lines with different dates. {pickup_date} is therefore the
 * EARLIEST start on the reminder and {return_date} the LATEST end -- the headline
 * dates -- and every line's own dates are in {items}.
 *
 * {items} AND {store_address} USED TO BE PRINTED BY THE TEMPLATES, after the body
 * and in wording nobody could change (1.0.5). A shop owner could see the address in
 * a rendered email and not find it anywhere in the settings box, and WooCommerce's
 * own email preview -- which builds a dummy order with no bookings on it -- rendered
 * no item list at all, so the box genuinely was not what sends. They are merge tags
 * now and the templates print the header, the body, the additional content and the
 * footer, nothing else.
 *
 * {map_link} IS A BARE URL, deliberately. The link text belongs in the body, where
 * the shop can reword it and where it is translated with the sentence around it:
 * the shipped wording is <a href="{map_link}">Map to the Store</a>.
 *
 * No init(): a plain service, so InitLoader skips it.
 */
class MergeTags {

	const TAGS = [
		'pickup',
		'return',
		'customer_first_name',
		'shop_name',
		'shop_phone',
		'order_number',
		'pickup_date',
		'pickup_time',
		'return_date',
		'return_time',
		'items',
		'store_address',
		'map_link',
		'link',
		'guests',
	];

	/**
	 * What the settings screen lists next to the body box.
	 *
	 * {pickup} and {return} are described as BOUNDS, in those words, because that is
	 * what they are: the earliest start and the latest end across the items on this
	 * reminder. A shop owner rewording the body is writing a summary line, not a
	 * statement about one item's slot -- the per-item truth is {items}.
	 */
	public static function palette() {
		/**
		 * The merge tags the Emails settings list next to the body box: tag => what it prints.
		 * An add-on that adds a tag on `sibooking_email_merge_tags` describes it here.
		 *
		 * @since 1.0.9
		 *
		 * @param array<string,string> $palette
		 */
		return (array) apply_filters( 'sibooking_email_merge_tag_palette', [
			'pickup'              => __( 'The earliest start on this reminder — date, and the time too if one is set', 'sales-igniter-rentals-bookings-lite' ),
			'return'              => __( 'The latest end on this reminder — date, and the time too if one is set', 'sales-igniter-rentals-bookings-lite' ),
			'customer_first_name' => __( "The customer's first name", 'sales-igniter-rentals-bookings-lite' ),
			'shop_name'           => __( 'Your store name', 'sales-igniter-rentals-bookings-lite' ),
			'shop_phone'          => __( 'Your store phone number', 'sales-igniter-rentals-bookings-lite' ),
			'order_number'        => __( 'The order number', 'sales-igniter-rentals-bookings-lite' ),
			'pickup_date'         => __( 'The earliest start date on this reminder', 'sales-igniter-rentals-bookings-lite' ),
			'pickup_time'         => __( 'The pickup time', 'sales-igniter-rentals-bookings-lite' ),
			'return_date'         => __( 'The latest end date on this reminder', 'sales-igniter-rentals-bookings-lite' ),
			'return_time'         => __( 'The return time', 'sales-igniter-rentals-bookings-lite' ),
			'items'               => __( 'Everything they booked, one product per line with its own pickup and return date', 'sales-igniter-rentals-bookings-lite' ),
			'store_address'       => __( 'Your store address, from WooCommerce', 'sales-igniter-rentals-bookings-lite' ),
			'map_link'            => __( 'A Google Maps address for your store — use it as the target of a link', 'sales-igniter-rentals-bookings-lite' ),
			'link'                => __( 'A link to their order', 'sales-igniter-rentals-bookings-lite' ),
			'guests'              => __( 'The party booked, for products that count guests ("2 adults, 1 child"); empty otherwise', 'sales-igniter-rentals-bookings-lite' ),
		] );
	}

	/**
	 * Build the variable map for one reminder.
	 *
	 * @param \WC_Order|null $order
	 * @param array[]        $items booking rows: product_id, quantity, start_datetime, end_datetime
	 * @param bool           $plain build the text/plain forms of the structural tags
	 * @return array<string,string>
	 */
	public static function forOrder( $order, array $items = [], $plain = false ) {
		$start = self::earliest( $items, 'start_datetime' );
		$end   = self::latest( $items, 'end_datetime' );

		$vars = [
			'pickup'              => self::moment( $start ),
			'return'              => self::moment( $end ),
			'customer_first_name' => self::firstName( $order ),
			'shop_name'           => self::shopName(),
			'shop_phone'          => self::shopPhone(),
			'order_number'        => $order instanceof \WC_Order ? (string) $order->get_order_number() : '',
			'pickup_date'         => self::date( $start ),
			'pickup_time'         => self::time( $start ),
			'return_date'         => self::date( $end ),
			'return_time'         => self::time( $end ),
			'items'               => self::items( $items, $plain ),
			'store_address'       => self::storeAddress( $plain ),
			'map_link'            => self::mapLink(),
			'link'                => $order instanceof \WC_Order ? (string) $order->get_view_order_url() : '',
			'guests'              => self::guests( $items ),
		];

		/**
		 * Add or override a merge tag available to the reminder emails.
		 *
		 * @since 1.0.5
		 *
		 * @param array          $vars
		 * @param \WC_Order|null $order
		 * @param array[]        $items
		 * @param bool           $plain whether these values are for the text/plain part
		 */
		return apply_filters( 'sibooking_email_merge_tags', $vars, $order, $items, $plain );
	}

	/** Believable values, for the settings screen and for tests. */
	public static function sample( $plain = false ) {
		$start = \Sibooking\Model\Clock::now()->addDay()->format( 'Y-m-d H:i:s' );
		$end   = \Sibooking\Model\Clock::now()->addDays( 4 )->format( 'Y-m-d H:i:s' );
		/**
		 * The believable values the Emails settings preview with; an add-on's own tags go here too.
		 *
		 * @since 1.0.9
		 *
		 * @param array<string,string> $vars
		 * @param bool                 $plain
		 */
		return (array) apply_filters( 'sibooking_email_merge_tags_sample', [
			'pickup'              => self::moment( $start ),
			'return'              => self::moment( $end ),
			'customer_first_name' => __( 'Jane', 'sales-igniter-rentals-bookings-lite' ),
			'shop_name'           => self::shopName(),
			'shop_phone'          => self::shopPhone(),
			'order_number'        => '18421',
			'pickup_date'         => self::date( $start ),
			'pickup_time'         => self::time( $start ),
			'return_date'         => self::date( $end ),
			'return_time'         => self::time( $end ),
			'items'               => self::itemLines(
				[ [
					'name'  => __( 'Sea Kayak', 'sales-igniter-rentals-bookings-lite' ),
					'qty'   => 2,
					'from'  => self::moment( $start ),
					'to'    => self::moment( $end ),
				] ],
				$plain
			),
			'store_address'       => self::storeAddress( $plain ),
			'map_link'            => self::mapLink(),
			'link'                => home_url( '/' ),
			'guests'              => __( '2 adults, 1 child', 'sales-igniter-rentals-bookings-lite' ),
		], $plain );
	}

	/**
	 * {guests}: the party on the reminder's lines, from their order meta. One party
	 * is that party; lines with different parties are listed "; "-separated; lines
	 * without guests leave it empty, so a paragraph around it drops (apply()).
	 *
	 * @param array[] $items booking rows (item_id)
	 */
	public static function guests( array $items ) {
		$seen = [];
		foreach ( $items as $item ) {
			$party = \Sibooking\Model\Guests::forItemId( (int) ( $item['item_id'] ?? 0 ) );
			if ( $party && ! \Sibooking\Model\Guests::isEmpty( $party ) ) {
				$seen[ \Sibooking\Model\Guests::summary( $party ) ] = true;
			}
		}
		return implode( '; ', array_keys( $seen ) );
	}

	/**
	 * Substitute {tags} in a body.
	 *
	 * Unknown tags become empty strings, so a typo is invisible to the customer
	 * rather than shipped to them in braces.
	 *
	 * A PARAGRAPH WHOSE TAGS ALL CAME BACK EMPTY IS DROPPED, label and all. The
	 * templates used to wrap the address in `if ( ! empty( $store_address ) )`, so a
	 * shop that never filled its address in printed nothing rather than an empty
	 * heading. Moving the wording into the body would have lost that: "Where to
	 * collect it:" is now typed by the shop owner, above {store_address} and
	 * {map_link}, and a shop with no address would be sending a customer a heading
	 * with nothing under it. So a block that is *only about* data we do not have says
	 * nothing at all.
	 *
	 * It fires only when EVERY tag in the block is empty, which is why it cannot eat
	 * a real sentence: "Your rental from {shop_name} is booked from {pickup} to
	 * {return}" keeps its shop name whatever the dates do. And if the rule would
	 * empty the whole body -- a one-paragraph wording made of tags that all came back
	 * empty -- the plain substitution is returned instead, because an empty email is
	 * worse than a gappy one.
	 */
	public static function apply( $body, array $vars ) {
		$body = str_replace( [ "\r\n", "\r" ], "\n", (string) $body );

		$substitute = static function ( $text, &$tags, &$filled ) use ( $vars ) {
			return (string) preg_replace_callback(
				'/\{([a-z0-9_]+)\}/i',
				static function ( $m ) use ( $vars, &$tags, &$filled ) {
					++$tags;
					$key   = strtolower( $m[1] );
					$value = isset( $vars[ $key ] ) ? (string) $vars[ $key ] : '';
					if ( '' !== trim( $value ) ) {
						++$filled;
					}
					return $value;
				},
				(string) $text
			);
		};

		$kept = [];
		foreach ( preg_split( '/\n[ \t]*\n/', $body ) as $block ) {
			$tags     = 0;
			$filled   = 0;
			$rendered = $substitute( $block, $tags, $filled );
			if ( $tags > 0 && 0 === $filled ) {
				continue;
			}
			if ( '' === trim( $rendered ) ) {
				continue;
			}
			$kept[] = rtrim( $rendered );
		}

		if ( ! $kept ) {
			$tags   = 0;
			$filled = 0;
			return trim( $substitute( $body, $tags, $filled ) );
		}

		return implode( "\n\n", $kept );
	}

	/**
	 * THE ONE DATE OUTPUT, and the one the shipped wording uses.
	 *
	 * A rental either has a time on it or it does not. Printing "{pickup_date} at
	 * {pickup_time}" gives "3 October 2026 at " for a date-only hire, so the two
	 * halves are joined here instead: the date always, the time only when the
	 * booking actually carries one. Same rule as UtilityDate::localizeDate(), which
	 * is what the rest of the plugin shows a rental date with, so an email and the
	 * bookings screen can never disagree.
	 *
	 * The date format is the shop's own -- Rentals > Settings > Date Formatting --
	 * not WordPress's, because that is the setting the shop chose for the dates its
	 * customers see. It falls back to WordPress's when the shop has not set one.
	 */
	public static function moment( $datetime ) {
		$ts = self::timestamp( $datetime );
		if ( ! $ts ) {
			return '';
		}
		$format = self::dateFormat();
		if ( self::hasTime( $datetime ) ) {
			$format .= ' ' . (string) get_option( 'time_format' );
		}
		return (string) date_i18n( $format, $ts );
	}

	/**
	 * Rentals > Settings > Date Formatting, the format the storefront pickers and the
	 * booking screens already use, falling back to WordPress's own setting.
	 */
	public static function dateFormat() {
		$format = \Sibooking\Model\Config::option( 'sibooking_customer_side_date_field_input' );
		$format = is_string( $format ) ? trim( $format ) : '';
		if ( '' === $format ) {
			$format = (string) get_option( 'date_format' );
		}
		/**
		 * The PHP date format of dates in emails (the store's customer date format, else the site's).
		 *
		 * @since 1.0.5
		 *
		 * @param string $format
		 */
		return (string) apply_filters( 'sibooking_email_date_format', $format );
	}

	/**
	 * Does this booking datetime carry a real time of day?
	 *
	 * Mirrors UtilityDate::localizeDate(): midnight is how a date-only rental is
	 * stored, and 11:59 / 23:59 are the end-of-day markers the inventory code writes,
	 * none of which is a time a customer should be told to turn up at.
	 */
	public static function hasTime( $datetime ) {
		$ts = self::timestamp( $datetime );
		if ( ! $ts ) {
			return false;
		}
		$hm = gmdate( 'H:i', $ts );
		return ! empty( date_parse( (string) $datetime )['hour'] ) && '11:59' !== $hm && '23:59' !== $hm;
	}

	/** The date half on its own, in the shop's chosen format. */
	public static function date( $datetime ) {
		$ts = self::timestamp( $datetime );
		return $ts ? (string) date_i18n( self::dateFormat(), $ts ) : '';
	}

	/** The time half on its own, or '' when the rental carries no time of day. */
	public static function time( $datetime ) {
		$ts = self::timestamp( $datetime );
		return $ts && self::hasTime( $datetime ) ? (string) date_i18n( (string) get_option( 'time_format' ), $ts ) : '';
	}

	/**
	 * EVERY PRODUCT ON THE REMINDER, EACH WITH ITS OWN PICKUP AND RETURN MOMENT.
	 *
	 * THE PER-ITEM DATES ARE PRINTED EVEN WHEN EVERY ITEM SHARES THEM. One order can
	 * carry lines that run on different dates -- a kayak out on Friday and a trailer
	 * out on Saturday is one booking to the customer -- and that is the whole reason
	 * this list exists. Collapsing it to a single header line "when they happen to
	 * match" would mean the one order where they do not match is the one nobody ever
	 * rendered. {pickup} and {return} are the BOUNDS across the reminder (earliest
	 * start, latest end); these are the facts.
	 *
	 * @param array[] $items booking rows
	 * @param bool    $plain text/plain, rather than the HTML list
	 */
	public static function items( array $items, $plain = false ) {
		$lines = [];
		foreach ( $items as $item ) {
			$name = self::productName( $item );
			if ( '' === $name ) {
				continue;
			}
			$party   = \Sibooking\Model\Guests::forItemId( (int) ( $item['item_id'] ?? 0 ) );
			$lines[] = [
				'name'   => $name,
				'qty'    => max( 1, (int) ( $item['quantity'] ?? 1 ) ),
				'from'   => self::moment( $item['start_datetime'] ?? '' ),
				'to'     => self::moment( $item['end_datetime'] ?? '' ),
				'guests' => $party && ! \Sibooking\Model\Guests::isEmpty( $party ) ? \Sibooking\Model\Guests::summary( $party ) : '',
				// the row's own stay-of-nights flag, for an add-on that words such a line differently
				'nightly' => ! empty( $item['nightly'] ),
				'row'     => $item,
			];
		}
		return self::itemLines( $lines, $plain );
	}

	/**
	 * Render prepared item lines, in the format the part being built needs.
	 *
	 * The plain form is built as text, not as HTML that is stripped afterwards: a
	 * stripped <ul> arrives as one run-on line with the product names and the dates
	 * mixed together, which is precisely where the pairing between an item and its
	 * dates gets lost.
	 *
	 * @param array[] $lines each: name, qty, from, to
	 * @param bool    $plain
	 */
	public static function itemLines( array $lines, $plain = false ) {
		if ( ! $lines ) {
			return '';
		}

		/* translators: %s: the date, and the time if the rental has one, that it is picked up */
		$pickup = __( 'Pickup: %s', 'sales-igniter-rentals-bookings-lite' );
		/* translators: %s: the date, and the time if the rental has one, that it is due back */
		$return = __( 'Return: %s', 'sales-igniter-rentals-bookings-lite' );

		$out = [];
		foreach ( $lines as $line ) {
			/**
			 * The two date labels of one item line in a reminder email, each with one %s
			 * for the moment. An add-on may word a line differently (a stay's "Check-in: %s").
			 *
			 * @since 1.0.9
			 *
			 * @param array{from:string,to:string} $labels
			 * @param array                        $line name, qty, from, to, guests, nightly, row
			 */
			$labels = (array) apply_filters( 'sibooking_email_item_labels', [ 'from' => $pickup, 'to' => $return ], $line );
			$dates  = [];
			if ( '' !== (string) $line['from'] ) {
				$dates[] = sprintf( (string) ( $labels['from'] ?? $pickup ), (string) $line['from'] );
			}
			if ( '' !== (string) $line['to'] ) {
				$dates[] = sprintf( (string) ( $labels['to'] ?? $return ), (string) $line['to'] );
			}
			if ( ! empty( $line['guests'] ) ) {
				/* translators: %s: the party, e.g. "2 adults, 1 child" */
				$dates[] = sprintf( __( 'Guests: %s', 'sales-igniter-rentals-bookings-lite' ), (string) $line['guests'] );
			}

			if ( $plain ) {
				$block = self::plain( $line['name'] ) . ' x ' . (int) $line['qty'];
				foreach ( $dates as $date ) {
					$block .= "\n" . self::plain( $date );
				}
				$out[] = $block;
				continue;
			}

			$block = '<li><strong>' . esc_html( $line['name'] ) . '</strong> &times; ' . (int) $line['qty'];
			if ( $dates ) {
				$block .= '<br/><small>' . implode( '<br/>', array_map( 'esc_html', $dates ) ) . '</small>';
			}
			$out[] = $block . '</li>';
		}

		return $plain
			? implode( "\n\n", $out )
			: '<ul class="sibooking-rental-items">' . implode( '', $out ) . '</ul>';
	}

	/**
	 * The shop's address, or '' when WooCommerce has none -- in which case
	 * {map_link} is empty too, and apply() drops the paragraph they are in.
	 */
	public static function storeAddress( $plain = false ) {
		$address = (string) Settings::storeAddress();
		if ( '' === trim( $address ) ) {
			return '';
		}
		return $plain ? self::plain( $address ) : $address;
	}

	/**
	 * A Google Maps URL for the shop's address -- A BARE URL, nothing around it.
	 *
	 * The link text lives in the body (`<a href="{map_link}">Map to the Store</a>`),
	 * so a shop can reword it and it is translated as part of the sentence it sits
	 * in rather than as a label of its own. The `search/?api=1` form is Google's
	 * documented, stable one for an address query.
	 */
	public static function mapLink() {
		$state   = '';
		$country = '';
		if ( function_exists( 'WC' ) && WC()->countries ) {
			$code    = (string) WC()->countries->get_base_country();
			$states  = (array) WC()->countries->get_states( $code );
			$state   = (string) ( $states[ WC()->countries->get_base_state() ] ?? WC()->countries->get_base_state() );
			$country = (string) ( WC()->countries->countries[ $code ] ?? $code );
		}

		$line1 = trim( (string) get_option( 'woocommerce_store_address', '' ) );
		$city  = trim( (string) get_option( 'woocommerce_store_city', '' ) );
		if ( '' === $line1 && '' === $city ) {
			return ''; // the same "no address at all" test storeAddress() applies
		}

		$parts = array_values( array_filter( array_map( 'trim', [
			$line1,
			(string) get_option( 'woocommerce_store_address_2', '' ),
			$city,
			$state,
			(string) get_option( 'woocommerce_store_postcode', '' ),
			$country,
		] ), 'strlen' ) );

		$url = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( implode( ', ', $parts ) );

		/**
		 * The map URL a reminder email links the store address to.
		 *
		 * @since 1.0.5
		 *
		 * @param string   $url
		 * @param string[] $parts the address lines it was built from
		 */
		return (string) apply_filters( 'sibooking_email_map_link', $url, $parts );
	}

	/**
	 * The product name for one booking row, or '' when the product is gone. A row that carries
	 * its own `name` (WooCommerce's email preview, whose dummy product is not saved) is named by it
	 * when there is no product.
	 */
	public static function productName( $item ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) ( $item['product_id'] ?? 0 ) ) : null;
		if ( $product ) {
			return (string) $product->get_name();
		}
		return isset( $item['name'] ) && is_string( $item['name'] ) ? $item['name'] : '';
	}

	/* ------------------------------------------------------------- internals */

	/**
	 * Booking datetimes are stored in the SITE's timezone -- they are what the shop
	 * typed into the calendar -- and the rest of the plugin reads them back with
	 * strtotime(), which is what UtilityDate::localizeDate() does. Do the same here
	 * so a date rendered by a merge tag and the same date rendered in the item list
	 * can never disagree.
	 */
	private static function timestamp( $datetime ) {
		$datetime = trim( (string) $datetime );
		if ( '' === $datetime || 0 === strpos( $datetime, '0000-00-00' ) ) {
			return 0;
		}
		$ts = strtotime( $datetime );
		return $ts ? (int) $ts : 0;
	}

	private static function earliest( array $items, $key ) {
		$best = '';
		foreach ( $items as $item ) {
			$value = trim( (string) ( $item[ $key ] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			if ( '' === $best || strtotime( $value ) < strtotime( $best ) ) {
				$best = $value;
			}
		}
		return $best;
	}

	private static function latest( array $items, $key ) {
		$best = '';
		foreach ( $items as $item ) {
			$value = trim( (string) ( $item[ $key ] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			if ( '' === $best || strtotime( $value ) > strtotime( $best ) ) {
				$best = $value;
			}
		}
		return $best;
	}

	private static function firstName( $order ) {
		$name = $order instanceof \WC_Order ? trim( (string) $order->get_billing_first_name() ) : '';
		if ( '' === $name ) {
			/* translators: stands in for a customer whose first name we do not have. */
			$name = __( 'there', 'sales-igniter-rentals-bookings-lite' );
		}
		return $name;
	}

	private static function shopName() {
		return (string) get_bloginfo( 'name' );
	}

	private static function shopPhone() {
		return (string) get_option( 'woocommerce_store_phone', '' );
	}

	/**
	 * Plain text, for the text/plain part of an email.
	 *
	 * A text/plain part is not HTML, so escaping it as HTML is not a safety measure,
	 * it is a defect: the customer reads "&amp;" and "&mdash;". Tags come out, then
	 * entities are turned back into the characters they stand for, then tags come out
	 * again -- because decoding "&lt;b&gt;" would otherwise put a tag back in.
	 *
	 * AN ANCHOR KEEPS ITS ADDRESS. Stripping <a href="https://…">Map to the Store</a>
	 * leaves "Map to the Store" and no URL at all, and because almost every mail
	 * client shows the HTML part, nobody would ever see that the plain part had
	 * quietly lost the link. It becomes "Map to the Store: https://…" instead. The
	 * shipped wording puts an anchor in the body, so this is not a hypothetical.
	 *
	 * BLOCK MARKUP BECOMES LINE BREAKS for the same reason: a stripped <ul> arrives
	 * as one run-on line. The structural tags build their own plain form (see
	 * itemLines()), so this is the safety net for markup a shop owner typed into the
	 * body themselves.
	 */
	public static function plain( $value ) {
		$value = (string) $value;

		$value = (string) preg_replace_callback(
			'#<a\b[^>]*href\s*=\s*("|\')(.*?)\1[^>]*>(.*?)</a>#is',
			static function ( $m ) {
				$url  = trim( html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				$text = trim( wp_strip_all_tags( $m[3] ) );
				if ( '' === $url ) {
					return $text;
				}
				if ( '' === $text || 0 === strcasecmp( $text, $url ) ) {
					return $url;
				}
				return $text . ': ' . $url;
			},
			$value
		);

		$value = (string) preg_replace( '#<br\s*/?>#i', "\n", $value );
		$value = (string) preg_replace( '#</(?:p|li|ul|ol|div|tr|h[1-6])\s*>#i', "\n", $value );
		$value = wp_strip_all_tags( $value );
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = wp_strip_all_tags( $value );
		$value = (string) preg_replace( '/[ \t]+\n/', "\n", $value );
		$value = (string) preg_replace( '/\n{3,}/', "\n\n", $value );

		return trim( $value );
	}
}
