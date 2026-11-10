<?php

namespace Sibooking\Model\Mcp;

use Sibooking\Ajax\Price as PriceQuote;
use Sibooking\Includes\DatesCart;
use Sibooking\Includes\LinkDates;
use Sibooking\Includes\Price;
use Sibooking\Includes\Validation;
use Sibooking\Model\Availability as Rules;
use Sibooking\Model\CalendarConfig;
use Sibooking\Model\CalendarStyle;
use Sibooking\Model\Clock;
use Sibooking\Model\DailyAvailability;
use Sibooking\Model\DisabledDates;
use Sibooking\Model\Guests;
use Sibooking\Model\Pricing\ConfigFactory;
use Sibooking\Model\Money as Settle;
use Sibooking\Model\RentalTypes;
use Sibooking\Model\Stay;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Error\ErrorCode;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Error\ToolError;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront\CalendarQuery;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront\ProductQuery;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront\RentalQuery;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront\SearchQuery;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront\Storefront;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Time\LocalMoment;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Availability;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\BookingLink;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Calendar;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\CalendarDay;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Length;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\LocationRef;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Money;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Policies;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Quote;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\QuoteLine;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\RateCardEntry;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Reason;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\RentalProduct;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\RentalType;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\SearchHit;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\SearchResults;

/**
 * The storefront tools' answers for this shop (the rental-mcp package's Storefront port): what a
 * visitor could find out on the shop's own pages, from the same rules the product page and the cart
 * use (Model\Availability, Ajax\Price::quote(), the pricing card), never anything more.
 *
 * - Only published, visible rental products (simple and variable) are found; anything else is
 *   "not found", a product that is not a rental is "not rentable".
 * - Exact free units are never given: `few_left` is true at or under the Calendar Styler's
 *   low-stock threshold.
 * - Product text goes out as shop text (the package wraps it as untrusted, HTML removed).
 *
 * No init(): InitLoader skips it.
 */
final class StorefrontAdapter implements Storefront {

	/** Products kept per search page (the contract allows 20). */
	const SEARCH_TYPES = [ 'simple', 'variable' ];

	/** Days tried after a refused period for `next_available`. */
	const NEXT_TRIES = 14;

	/* ----------------------------------------------------------------- search */

	public function searchRentals( SearchQuery $query ): SearchResults {
		$offset = $query->offset();
		$text   = null !== $query->text ? trim( $query->text ) : '';
		$found  = wc_get_products(
			[
				'type'                => self::SEARCH_TYPES,
				'status'              => 'publish',
				'visibility'          => '' !== $text ? 'search' : 'catalog',
				'sibooking_isbooking' => '1',
				'sibooking_search'    => '' !== $text ? $text : null,
				'orderby'             => '' !== $text ? 'relevance' : 'menu_order',
				'order'               => 'ASC',
				'limit'               => $query->limit + 1,
				'offset'              => $offset,
				'return'              => 'objects',
			]
		);
		$found = is_array( $found ) ? array_values( $found ) : [];
		$more  = count( $found ) > $query->limit;
		$hits  = [];
		foreach ( array_slice( $found, 0, $query->limit ) as $product ) {
			if ( ! $product instanceof \WC_Product || ! $this->visible( $product ) ) {
				continue;
			}
			$runner = self::locationRunner( $query->location, $product );
			if ( false === $runner ) {
				continue; // not picked up at the location asked for
			}
			$hidden    = self::priceHidden( $product );
			$available = null;
			$fewLeft   = false;
			if ( $query->hasDates() && null !== $query->start && null !== $query->end ) {
				try {
					$start  = $query->start;
					$end    = $query->end;
					$answer = $this->atLocation( $runner, function () use ( $product, $start, $end, $query ) {
						return $this->availability( $product, $start, $end, $query->quantity );
					} );
					$available = $answer['available'];
					$fewLeft   = $answer['few_left'];
				} catch ( ToolError $e ) {
					$available = false; // times on a day rental, or the reverse: not bookable as asked
				}
			}
			$hits[] = new SearchHit(
				(string) $product->get_id(),
				$product->get_name(),
				(string) $product->get_permalink(),
				$this->rentalType( $product->get_id() ),
				$hidden ? null : $this->fromPrice( $product ),
				$hidden,
				$available,
				$fewLeft,
				$this->imageUrl( $product )
			);
		}
		return new SearchResults( $hits, $more ? SearchQuery::offsetCursor( $offset + $query->limit ) : null, $query->hasDates() );
	}

	/* ---------------------------------------------------------------- product */

	public function getRentalProduct( ProductQuery $query ): RentalProduct {
		$product  = $this->product( $query->productId );
		$id       = $product->get_id();
		$hidden   = self::priceHidden( $product );
		$currency = get_woocommerce_currency();
		$nightly  = Stay::nightly( $id );
		$config   = new CalendarConfig();
		$guests   = Guests::config( $id );
		$facts    = self::productFacts( $product );
		$text     = (string) $product->get_short_description();
		if ( '' === trim( wp_strip_all_tags( $text ) ) ) {
			$text = (string) $product->get_description();
		}
		$locations = [];
		foreach ( (array) ( $facts['locations'] ?? [] ) as $loc ) {
			if ( is_array( $loc ) && isset( $loc['id'], $loc['name'] ) ) {
				$locations[] = new LocationRef( (string) $loc['id'], (string) $loc['name'] );
			}
		}
		$deposit = isset( $facts['deposit'] ) && is_numeric( $facts['deposit'] ) && (float) $facts['deposit'] > 0
			? $this->money( (float) $facts['deposit'] ) : null;
		return new RentalProduct(
			(string) $id,
			$product->get_name(),
			'' !== trim( $text ) ? wp_strip_all_tags( strip_shortcodes( $text ) ) : null,
			(string) $product->get_permalink(),
			$this->rentalType( $id ),
			$hidden,
			$currency,
			$hidden ? [] : $this->rateCard( $product, $nightly ),
			self::length( (array) $config->getMinBookingLength( $id ), $nightly ),
			self::length( (array) $config->getMaxBookingLength( $id ), $nightly ),
			$deposit,
			Guests::MODE_OFF !== ( $guests['mode'] ?? Guests::MODE_OFF )
				// no maximum set: the most the stock can take (0 when that is not known either)
				? [ 'min' => max( 0, (int) $guests['min'] ), 'max' => max( 0, (int) ( $guests['max'] ?? $guests['capacity'] ?? 0 ) ) ]
				: null,
			$locations,
			$this->imageUrl( $product )
		);
	}

	/* ----------------------------------------------------------- availability */

	public function checkAvailability( RentalQuery $query ): Availability {
		$product          = $this->product( $query->productId );
		[ $answer, $next ] = $this->atLocation( self::locationRunner( $query->location, $product, true ), function () use ( $product, $query ) {
			$answer = $this->availability( $product, $query->start, $query->end, $query->quantity );
			$next   = null;
			if ( ! $answer['available'] && null !== $answer['reason'] && in_array( $answer['reason']->code, [ Reason::NOT_ENOUGH_STOCK, Reason::CLOSED_DAY, Reason::TOO_SOON ], true ) ) {
				$next = $this->nextAvailable( $product, $query );
			}
			return [ $answer, $next ];
		} );
		return new Availability(
			(string) $product->get_id(),
			$query->start->toString(),
			$query->end->toString(),
			$query->quantity,
			$answer['available'],
			$answer['few_left'],
			$answer['reason'],
			$next,
			$query->location
		);
	}

	public function getRentalCalendar( CalendarQuery $query ): Calendar {
		$product = $this->product( $query->productId );
		return $this->atLocation( self::locationRunner( $query->location, $product, true ), function () use ( $product, $query ) {
			return $this->calendar( $product, $query );
		} );
	}

	/** The calendar's days, for the location in scope (if any). */
	private function calendar( \WC_Product $product, CalendarQuery $query ) {
		$id       = $product->get_id();
		$dates    = $query->dates();
		$daily    = DailyAvailability::forProduct( $product, $dates );
		$closed   = (array) ( new DisabledDates() )->get_disabled_dates_by_product( $id, true, 'both' );
		$check    = new Validation();
		$config   = new CalendarConfig();
		$earliest = substr( (string) $config->getEarliestStart( $id ), 0, 10 );
		$latest   = substr( (string) $config->getMaxFutureDaysDate( $id ), 0, 10 );
		$low      = ( new CalendarStyle() )->getLowStock();
		$days     = [];
		foreach ( $dates as $i => $date ) {
			if ( $date < $earliest || ( '' !== $latest && $date > $latest ) || ( $closed && $check->validate_disabled_dates( [ $date, $date ], $id, $closed ) ) ) {
				$days[] = new CalendarDay( $date, CalendarDay::CLOSED );
				continue;
			}
			$free = $daily['days'][ $i ]['qty'] ?? null; // null: stock not managed
			if ( null !== $free && (int) $free < $query->quantity ) {
				$status = CalendarDay::BOOKED;
			} elseif ( null !== $free && (int) $free - $query->quantity < $low ) {
				$status = CalendarDay::FEW_LEFT;
			} else {
				$status = CalendarDay::FREE;
			}
			$days[] = new CalendarDay( $date, $status );
		}
		return new Calendar( (string) $id, $query->from, $query->to, $query->quantity, $days, $query->location );
	}

	/* ------------------------------------------------------------------ price */

	public function quoteRentalPrice( RentalQuery $query ): Quote {
		$product = $this->product( $query->productId );
		return $this->atLocation( self::locationRunner( $query->location, $product, true ), function () use ( $product, $query ) {
			return $this->quote( $product, $query );
		} );
	}

	/** The exact price, for the location in scope (if any). */
	private function quote( \WC_Product $product, RentalQuery $query ) {
		$id      = $product->get_id();
		if ( self::priceHidden( $product ) ) {
			self::refuse( ErrorCode::PriceHidden, esc_html__( 'This shop gives the price for this rental on request.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		[ $start, $end ] = $this->window( $id, $query->start, $query->end );
		// the rules the cart would refuse the period on (its stock is check_availability's)
		$reasons = Rules::check( $id, $start, $end, $query->quantity, [ 'source' => 'mcp', 'skip' => [ Rules::STOCK ] ] );
		if ( $reasons ) {
			$reason = $this->reason( $reasons );
			self::refuse( ErrorCode::RuleRefused, esc_html( $reason->message ), [ 'reason' => $reason->code ] );
		}
		if ( $query->start->daysUntil( $query->end ) > PriceQuote::maxDays() ) {
			self::refuse( ErrorCode::InvalidInput, esc_html__( 'That rental is too long to price here.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$guests = [];
		if ( null !== $query->guests && Guests::MODE_OFF !== Guests::config( $id )['mode'] ) {
			$guests = [ 'adults' => $query->guests ];
		}
		$q = PriceQuote::quote( $id, $query->start->date, $query->end->date, (string) $query->start->time, (string) $query->end->time, $query->quantity, $guests );
		if ( ! is_array( $q ) ) {
			self::refuse( ErrorCode::RuleRefused, esc_html__( 'These dates cannot be priced for this rental.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$qty   = max( 1, (int) $q['quantity'] );
		$lines = [];
		foreach ( (array) $q['lines'] as $line ) {
			$amount  = (float) ( $line['amount'] ?? 0 ) * $qty;
			$label   = wp_strip_all_tags( (string) ( $line['label'] ?? '' ) );
			$lines[] = new QuoteLine( in_array( $line['kind'] ?? 'rate', QuoteLine::KINDS, true ) ? $line['kind'] : 'rate', $qty > 1 ? $label . ' × ' . $qty : $label, $this->money( $amount ) );
		}
		foreach ( (array) $q['extra_lines'] as $line ) {
			$lines[] = new QuoteLine( 'discount' === ( $line['kind'] ?? '' ) ? 'discount' : 'fee', wp_strip_all_tags( (string) ( $line['label'] ?? '' ) ), $this->money( (float) ( $line['amount'] ?? 0 ) ) );
		}
		$facts   = self::productFacts( $product );
		$deposit = isset( $facts['deposit'] ) && is_numeric( $facts['deposit'] ) && (float) $facts['deposit'] > 0 ? $this->money( (float) $facts['deposit'] * $qty ) : null;
		return new Quote(
			(string) $id,
			$query->start->toString(),
			$query->end->toString(),
			$qty,
			$this->money( (float) $q['total'] ),
			$lines,
			$deposit,
			$this->billable( $id, $q, $query ),
			wc_prices_include_tax(),
			$query->location
		);
	}

	/* ---------------------------------------------------------------- booking */

	public function startBooking( RentalQuery $query ): BookingLink {
		$product = $this->product( $query->productId );
		$answer  = $this->atLocation( self::locationRunner( $query->location, $product, true ), function () use ( $product, $query ) {
			return $this->availability( $product, $query->start, $query->end, $query->quantity );
		} );
		if ( ! $answer['available'] && null !== $answer['reason'] ) {
			self::refuse( ErrorCode::NotAvailable, esc_html( $answer['reason']->message ), [ 'reason' => $answer['reason']->code ] );
		}
		$args = [
			LinkDates::ARG_FROM => $query->start->date,
			LinkDates::ARG_TO   => $query->end->date,
		];
		if ( $query->start->hasTime() ) {
			$args[ LinkDates::ARG_FROM_TIME ] = (string) $query->start->time;
			$args[ LinkDates::ARG_TO_TIME ]   = (string) $query->end->time;
		}
		if ( $query->quantity > 1 ) {
			$args[ LinkDates::ARG_QTY ] = $query->quantity;
		}
		$url = add_query_arg( $args, (string) $product->get_permalink() );
		/**
		 * The link an AI assistant hands the shopper to book a rental (start_booking): the product
		 * page with the dates and quantity filled in. Another plugin may send the shopper elsewhere,
		 * keeping the dates.
		 *
		 * @since 1.0.16
		 *
		 * @param string      $url
		 * @param \WC_Product $product
		 * @param string      $start    YYYY-MM-DD or YYYY-MM-DDTHH:MM, the shop's time
		 * @param string      $end      the same
		 * @param int         $quantity
		 * @param string|null $location the pick-up location id the assistant gave (list_rental_locations), if any
		 */
		$url = (string) apply_filters( 'sibooking_mcp_booking_url', $url, $product, $query->start->toString(), $query->end->toString(), $query->quantity, $query->location );
		return new BookingLink(
			(string) $product->get_id(),
			$query->start->toString(),
			$query->end->toString(),
			$query->quantity,
			esc_url_raw( $url ),
			false,
			null,
			'Open the link to see the rental with these dates filled in, add it to the cart and pay at checkout; nothing is booked or held until then.'
		);
	}

	/* --------------------------------------------------------------- policies */

	public function getRentalPolicies( ?string $productId ): Policies {
		$id = 0;
		if ( null !== $productId && '' !== $productId ) {
			$id = $this->product( $productId )->get_id();
		}
		$config  = new CalendarConfig();
		$now     = Clock::now();
		$minutes = (int) floor( max( 0, strtotime( (string) $config->getEarliestStart( $id ?: null ) ) - $now->getTimestamp() ) / 60 );
		$notice  = $minutes <= 0 ? null : ( 0 === $minutes % 1440 ? new Length( intdiv( $minutes, 1440 ), 'day' ) : ( 0 === $minutes % 60 ? new Length( intdiv( $minutes, 60 ), 'hour' ) : new Length( $minutes, 'minute' ) ) );
		$latest  = (string) $config->getMaxFutureDaysDate( $id ?: null );
		$ahead   = '' === $latest ? null : new Length( max( 0, (int) round( ( strtotime( substr( $latest, 0, 10 ) ) - strtotime( Clock::todayString() ) ) / DAY_IN_SECONDS ) ), 'day' );
		$links   = [];
		$terms   = function_exists( 'wc_terms_and_conditions_page_id' ) ? (int) wc_terms_and_conditions_page_id() : 0;
		if ( $terms > 0 && 'publish' === get_post_status( $terms ) ) {
			$links[] = [ 'label' => (string) get_post_field( 'post_title', $terms ), 'url' => (string) get_permalink( $terms ) ];
		}
		$privacy = (int) get_option( 'wp_page_for_privacy_policy' );
		if ( $privacy > 0 && 'publish' === get_post_status( $privacy ) ) {
			$links[] = [ 'label' => (string) get_post_field( 'post_title', $privacy ), 'url' => (string) get_permalink( $privacy ) ];
		}
		$facts = [
			'deposit'       => null,
			'damage_waiver' => null,
			'id_check'      => null,
			'cancellation'  => null,
			'pickup_return' => null,
			'links'         => $links,
		];
		/**
		 * The shop's rental policies an AI assistant may read (get_rental_policies), from settings,
		 * never from product text. A plugin that adds deposits, a damage waiver or an ID check fills
		 * its key: deposit {required: bool, text: ?string}, damage_waiver {offered: bool, text:
		 * ?string}, id_check {required: bool}; cancellation and pickup_return are short texts; links
		 * are {label, url} pairs.
		 *
		 * @since 1.0.16
		 *
		 * @param array    $facts
		 * @param int|null $productId the product asked about, null for the whole shop
		 */
		$facts = (array) apply_filters( 'sibooking_mcp_policies', $facts, $id ?: null );
		$links = [];
		foreach ( (array) ( $facts['links'] ?? [] ) as $link ) {
			if ( is_array( $link ) && ! empty( $link['label'] ) && ! empty( $link['url'] ) && wp_http_validate_url( (string) $link['url'] ) ) {
				$links[] = [ 'label' => (string) $link['label'], 'url' => esc_url_raw( (string) $link['url'] ) ];
			}
		}
		return new Policies(
			wp_timezone_string(),
			get_woocommerce_currency(),
			$notice,
			$ahead,
			self::fact( $facts['deposit'] ?? null, 'required' ),
			null, // a fee for a late return is not a rule this plugin has
			self::fact( $facts['damage_waiver'] ?? null, 'offered' ),
			is_array( $facts['id_check'] ?? null ) ? [ 'required' => ! empty( $facts['id_check']['required'] ) ] : null,
			is_string( $facts['cancellation'] ?? null ) && '' !== trim( $facts['cancellation'] ) ? wp_strip_all_tags( $facts['cancellation'] ) : null,
			is_string( $facts['pickup_return'] ?? null ) && '' !== trim( $facts['pickup_return'] ) ? wp_strip_all_tags( $facts['pickup_return'] ) : null,
			$links
		);
	}

	/* ---------------------------------------------------------------- helpers */

	/**
	 * Free or not for a period, by the cart's own rules (Model\Availability::check(), the
	 * window DatesCart stores), plus the picker's "how far ahead" limit.
	 *
	 * @return array{available: bool, few_left: bool, reason: ?Reason}
	 */
	private function availability( \WC_Product $product, LocalMoment $from, LocalMoment $to, int $qty ) {
		$id = $product->get_id();
		[ $start, $end ] = $this->window( $id, $from, $to );
		$latest = (string) ( new CalendarConfig() )->getMaxFutureDaysDate( $id );
		if ( '' !== $latest && $from->date > substr( $latest, 0, 10 ) ) {
			return [ 'available' => false, 'few_left' => false, 'reason' => new Reason( Reason::TOO_FAR_AHEAD, __( 'The start date is too far ahead to book.', 'sales-igniter-rentals-bookings-lite' ) ) ];
		}
		$pools = [ 0 ];
		if ( $product->is_type( 'variable' ) ) {
			// a variable rental is free when one of its variations is (each may hold its own stock)
			$pools = [];
			foreach ( $product->get_children() as $child ) {
				$pools[] = (int) $child;
			}
			$pools = $pools ?: [ 0 ];
		}
		$first = null;
		foreach ( $pools as $pool ) {
			$context = [ 'source' => 'mcp' ];
			if ( $pool > 0 ) {
				$context['stock_id'] = $pool;
			}
			$reasons = Rules::check( $id, $start, $end, $qty, $context );
			if ( ! $reasons ) {
				return [ 'available' => true, 'few_left' => $this->fewLeft( $id, $pool ?: $id, $start, $end, $qty, $context ), 'reason' => null ];
			}
			$first = $first ?? $reasons;
		}
		return [ 'available' => false, 'few_left' => false, 'reason' => $this->reason( (array) $first ) ];
	}

	/** At or under the shop's low-stock threshold once these units are taken (never for unmanaged stock). */
	private function fewLeft( $productId, $stockId, $start, $end, $qty, array $context ) {
		$capacity = \Sibooking\Api::capacity( $stockId );
		if ( \Sibooking\Api::isUnlimited( $capacity ) ) {
			return false;
		}
		$free = Rules::available( $productId, $start, $end, $context );
		return ( $free - $qty ) < ( new CalendarStyle() )->getLowStock();
	}

	/** The first refusal, in the contract's words. */
	private function reason( array $reasons ) {
		$map = [
			Rules::TOO_EARLY => Reason::TOO_SOON,
			Rules::CLOSED    => Reason::CLOSED_DAY,
			Rules::NO_NIGHT  => Reason::MIN_LENGTH,
			Rules::TOO_SHORT => Reason::MIN_LENGTH,
			Rules::TOO_LONG  => Reason::MAX_LENGTH,
			Rules::STOCK     => Reason::NOT_ENOUGH_STOCK,
		];
		foreach ( $reasons as $code => $message ) {
			// the stock message may name the shop's units; the contract's own words say enough
			$text = Rules::STOCK === $code ? __( 'Not enough are free for these dates.', 'sales-igniter-rentals-bookings-lite' ) : wp_strip_all_tags( (string) $message );
			return new Reason( $map[ $code ] ?? Reason::OTHER, $text );
		}
		return new Reason( Reason::OTHER, __( 'These dates cannot be booked.', 'sales-igniter-rentals-bookings-lite' ) );
	}

	/** The same length starting on each of the next days, until one is free. @return array{start: string, end: string}|null */
	private function nextAvailable( \WC_Product $product, RentalQuery $query ) {
		$length = $query->start->daysUntil( $query->end );
		$day    = new \DateTimeImmutable( $query->start->date, new \DateTimeZone( 'UTC' ) );
		for ( $i = 1; $i <= self::NEXT_TRIES; $i++ ) {
			$from  = $day->modify( '+' . $i . ' day' );
			$to    = $from->modify( '+' . $length . ' day' );
			$start = LocalMoment::parse( $from->format( 'Y-m-d' ) . ( $query->start->hasTime() ? 'T' . $query->start->time : '' ) );
			$end   = LocalMoment::parse( $to->format( 'Y-m-d' ) . ( $query->end->hasTime() ? 'T' . $query->end->time : '' ) );
			if ( null === $start || null === $end ) {
				return null;
			}
			if ( $this->availability( $product, $start, $end, $query->quantity )['available'] ) {
				return [ 'start' => $start->toString(), 'end' => $end->toString() ];
			}
		}
		return null;
	}

	/**
	 * The cart's window for a period (DatesCart::rentalWindow()), after checking that the period
	 * is asked the way the product is booked: with times exactly when it takes times.
	 *
	 * @return string[] [ start, end ]
	 */
	private function window( $productId, LocalMoment $from, LocalMoment $to ) {
		$timed = RentalTypes::usesTime( RentalTypes::of( $productId ) ) && ! Stay::nightly( $productId );
		if ( $timed && ! $from->hasTime() ) {
			self::refuse( ErrorCode::InvalidInput, 'This rental is booked by the hour: give start and end as YYYY-MM-DDTHH:MM.', [ 'field' => 'start' ] );
		}
		if ( ! $timed && $from->hasTime() ) {
			self::refuse( ErrorCode::InvalidInput, 'This rental is booked by the day: give start and end as YYYY-MM-DD, without times.', [ 'field' => 'start' ] );
		}
		return DatesCart::rentalWindow( $from->date, $to->date, (string) $from->time, (string) $to->time );
	}

	/** What was billed: nights for a stay, hours for a short timed rental, else days. */
	private function billable( $productId, array $q, RentalQuery $query ) {
		if ( null !== ( $q['nights'] ?? null ) ) {
			return new Length( max( 0, (int) $q['nights'] ), 'night' );
		}
		if ( $query->start->hasTime() && (float) $q['hours'] < 24 ) {
			return new Length( (int) ceil( (float) $q['hours'] ), 'hour' );
		}
		$days = (int) $q['days'];
		if ( ! $query->start->hasTime() && $query->end->date > $query->start->date && ! ConfigFactory::countsReturnDay( $productId ) ) {
			$days = $query->start->daysUntil( $query->end ); // the return day is not billed
		}
		return new Length( max( 1, $days ), 'day' );
	}

	/** A published, visible rental product, or the tool error that says why not. */
	private function product( $productId ) {
		$id      = ctype_digit( (string) $productId ) ? (int) $productId : 0;
		$product = $id > 0 ? wc_get_product( $id ) : null;
		if ( ! $product instanceof \WC_Product || ! $this->visible( $product ) ) {
			self::refuse( ErrorCode::NotFound, 'No product with that id. Use search_rentals to find one.' );
		}
		if ( ! sibooking_is_booking( $product ) || ! in_array( $product->get_type(), array_merge( self::SEARCH_TYPES, [ 'variation' ] ), true ) ) {
			self::refuse( ErrorCode::NotRentable, 'This product is not rented out by date; it is not one of the rentals these tools cover.' );
		}
		return $product;
	}

	/**
	 * Who runs a question for the pick-up location the assistant named: null when it named none,
	 * the runner of the plugin that runs locations, false when the product is not picked up there
	 * (refused when $strict). A location on a shop without separate locations is refused.
	 *
	 * @return callable|false|null
	 */
	private static function locationRunner( $location, \WC_Product $product, $strict = false ) {
		if ( null === $location || '' === $location ) {
			return null;
		}
		/**
		 * Runs an AI assistant's question (availability, calendar, price, booking link, a search
		 * with dates) for one pick-up location, an id from list_rental_locations. A plugin that runs
		 * pick-up locations returns a callable that takes the work (a callable) and returns its
		 * result with that location in scope; false when the product is not picked up there or
		 * there is no such location. Nobody answering (null): the shop has no separate locations,
		 * and the location is refused.
		 *
		 * @since 1.0.16
		 *
		 * @param callable|false|null $runner
		 * @param string              $location the location id the assistant gave
		 * @param \WC_Product         $product
		 */
		$runner = apply_filters( 'sibooking_mcp_location_scope', null, (string) $location, $product );
		if ( false === $runner ) {
			if ( $strict ) {
				self::refuse( ErrorCode::NotAvailable, 'This rental is not picked up at that location. get_rental_product lists where it is.' );
			}
			return false;
		}
		if ( ! is_callable( $runner ) ) {
			self::refuse( ErrorCode::InvalidInput, 'This shop has no separate pick-up locations: leave location out.' );
		}
		return $runner;
	}

	/** The work, run by the location's runner when there is one. */
	private function atLocation( $runner, callable $work ) {
		return is_callable( $runner ) ? $runner( $work ) : $work();
	}

	/**
	 * Refuse the call with a tool error. The error is made, then thrown: its message is plain text
	 * for an AI assistant (shop text in it is escaped where it is written), never page output.
	 *
	 * @param array<string, mixed> $details
	 */
	private static function refuse( ErrorCode $code, string $message, array $details = [] ): never {
		$error = new ToolError( $code, $message, $details );
		throw $error;
	}

	/** Published, not private or password-protected, and on the catalogue or in search (a variation: its product). */
	private function visible( \WC_Product $product ) {
		$parent = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
		if ( ! $parent instanceof \WC_Product || 'publish' !== $parent->get_status() || '' !== (string) $parent->get_post_password() ) {
			return false;
		}
		return 'hidden' !== $parent->get_catalog_visibility();
	}

	/** The contract's name for how the product is booked. */
	private function rentalType( $productId ) {
		$type = RentalTypes::of( $productId );
		if ( Stay::nightly( $productId ) ) {
			$mapped = RentalType::Nights->value;
		} elseif ( RentalTypes::usesTime( $type ) ) {
			$mapped = RentalType::DatesAndTimes->value;
		} else {
			$mapped = RentalType::Dates->value;
		}
		/**
		 * How an AI assistant is told a product is booked: dates, dates_and_times, nights,
		 * fixed_length or fixed_dates. A plugin that adds rental types names its own.
		 *
		 * @since 1.0.16
		 *
		 * @param string $mapped    the contract's rental type
		 * @param string $type      the product's rental type on this site (Model\RentalTypes)
		 * @param int    $productId
		 */
		$mapped = (string) apply_filters( 'sibooking_mcp_rental_type', $mapped, $type, (int) $productId );
		return RentalType::tryFrom( $mapped ) ?? RentalType::Dates;
	}

	/** The price list: the pricing card's rows, each a length and its price. @return RateCardEntry[] */
	private function rateCard( \WC_Product $product, $nightly ) {
		$card = ( new Price() )->pricingCardData( $product, true );
		$out  = [];
		foreach ( (array) ( $card['rows'] ?? [] ) as $row ) {
			$length = self::periodLength( (string) ( $row['period'] ?? '' ), (int) ( $row['number'] ?? 1 ), $nightly );
			if ( null === $length || ! is_numeric( $row['price'] ?? null ) ) {
				continue;
			}
			$out[] = new RateCardEntry( wp_strip_all_tags( (string) ( $row['label'] ?? '' ) ), $length, $this->money( (float) $row['price'] ) );
		}
		return $out;
	}

	/** The "from" price the shop's pricing card headlines. */
	private function fromPrice( \WC_Product $product ) {
		$card = ( new Price() )->pricingCardData( $product, true );
		$from = $card['from']['amount'] ?? null;
		return is_numeric( $from ) && (float) $from > 0 ? $this->money( (float) $from ) : null;
	}

	/** A pricing card row's period ("h", "d", "w", "m", "y") as a length. */
	private static function periodLength( $period, $number, $nightly ) {
		$number = max( 1, $number );
		switch ( $period ) {
			case 'h':
				return new Length( $number, 'hour' );
			case 'd':
			case 'n':
				return new Length( $number, $nightly ? 'night' : 'day' );
			case 'w':
				return new Length( $number, 'week' );
			case 'm':
				return new Length( $number, 'month' );
			case 'y':
				return new Length( 12 * $number, 'month' );
		}
		return null;
	}

	/** A minimum / maximum rental length setting ([] or [ quantity, type ]) as a length. */
	private static function length( array $setting, $nightly ) {
		if ( empty( $setting['quantity'] ) || ! is_numeric( $setting['quantity'] ) ) {
			return null;
		}
		$n    = max( 0, (int) $setting['quantity'] );
		$type = rtrim( strtolower( (string) ( $setting['type'] ?? 'days' ) ), 's' );
		if ( $nightly ) {
			return new Length( Stay::wholeDays( $n, (string) ( $setting['type'] ?? 'days' ) ), 'night' );
		}
		return in_array( $type, [ 'minute', 'hour', 'day', 'week', 'month' ], true ) ? new Length( $n, $type ) : null;
	}

	/** A settings fact with its flag and an optional text, or null when no plugin gave it. */
	private static function fact( $value, $flag ) {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$text = isset( $value['text'] ) && is_string( $value['text'] ) && '' !== trim( $value['text'] ) ? wp_strip_all_tags( $value['text'] ) : null;
		return [ $flag => ! empty( $value[ $flag ] ), 'text' => $text ];
	}

	/**
	 * Facts other plugins know about a product: its deposit (an amount per unit) and the
	 * locations it is picked up at ([ id, name ] pairs).
	 */
	private static function productFacts( \WC_Product $product ) {
		/**
		 * What an AI assistant is told about a rental product besides its rates and rules: the
		 * deposit per unit (a number, null for none) and the locations it is picked up at (a list
		 * of [ 'id' => string, 'name' => string ]).
		 *
		 * @since 1.0.16
		 *
		 * @param array       $facts   [ 'deposit' => null, 'locations' => [] ]
		 * @param \WC_Product $product
		 */
		return (array) apply_filters( 'sibooking_mcp_product_facts', [ 'deposit' => null, 'locations' => [] ], $product );
	}

	/**
	 * Whether the shop keeps a product's price to itself (a "price on request" product): its
	 * prices are then never given, a quote is refused.
	 */
	public static function priceHidden( \WC_Product $product ) {
		/**
		 * Whether an AI assistant may not be told a product's prices (a shop that gives prices on
		 * request). Rates and quotes are then withheld and quote_rental_price answers price_hidden.
		 *
		 * @since 1.0.16
		 *
		 * @param bool        $hidden
		 * @param \WC_Product $product
		 */
		return (bool) apply_filters( 'sibooking_mcp_price_hidden', false, $product );
	}

	private function imageUrl( \WC_Product $product ) {
		$image = (int) $product->get_image_id();
		$url   = $image > 0 ? wp_get_attachment_image_url( $image, 'woocommerce_thumbnail' ) : false;
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	private function money( $amount ) {
		$decimals = max( 0, min( 4, (int) wc_get_price_decimals() ) );
		return Money::fromDecimal( number_format( Settle::settle( (float) $amount ), $decimals, '.', '' ), get_woocommerce_currency(), $decimals );
	}
}
