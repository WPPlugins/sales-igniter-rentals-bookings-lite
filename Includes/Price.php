<?php

namespace Sibooking\Includes;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Vendor\Carbon\CarbonInterval;
use Sibooking\Vendor\Carbon\CarbonPeriod;
use Sibooking\Vendor\League\Period\Period;
use Sibooking\Model\Money;
use Sibooking\Model\PriceCalculation;
use Sibooking\Model\CalendarStyle;
use Sibooking\Includes\DatesCart;


class Price {

    private $priceCalculation;
    private $datesCart;

    public function __construct(){
        $this->priceCalculation = new PriceCalculation();
        $this->datesCart = new DatesCart();
    }


    public function init( ) {
        add_filter('woocommerce_product_get_price', [$this, 'set_rental_price_product'], 99, 3);
        add_filter('woocommerce_get_price_html', [$this, 'get_rental_html_price'], 10, 2 );
        add_filter('woocommerce_add_cart_item', [$this,  'set_rental_price_cart'], 10, 3);
        add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'woocommerce_get_cart_item_from_session' ), 99, 3 );
        // a line whose price could not be worked out while the cart was restored is taken out
        // once the whole cart is loaded, with a notice, instead of a fatal on every page (PRC-02)
        add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'remove_unpriceable_lines' ), 1 );
        // a line with a party is priced for its quantity (fees per stay spread over the
        // units), so a quantity change re-prices it in the same request -- the block
        // cart's update-item would otherwise total the old average x the new quantity
        add_action( 'woocommerce_after_cart_item_quantity_update', array( $this, 'reprice_after_quantity_update' ), 10, 4 );
        add_filter('sibooking_rental_price',[$this,'replace_price_html']);
        // Order editor > Add item(s): WooCommerce passes each new line item through this
        // *filter*. (Not wp_ajax_woocommerce_add_order_item: that action carries no item,
        // and WooCommerce's own handler on it answers and exits first.)
        add_filter('woocommerce_ajax_order_item', [$this, 'set_rental_price_admin_order'], 10, 1);

        // Modern pricing (Calendar Styler > Product page layout): the pricing card is printed as a
        // block right after the theme's <p class="price"> instead of inside it -- a <div>
        // / <table> inside a <p> is invalid and the browser closes the paragraph early.
        // Astra prints the price from its own structure loop (astra_woo_single_price_after);
        // any other theme gets the WooCommerce hook one priority after the price. The
        // callback prints once per product, so both hooks can be registered.
        add_action('astra_woo_single_price_after', [$this, 'print_pricing_card'], 5);
        add_action('woocommerce_single_product_summary', [$this, 'print_pricing_card'], 11);
        add_filter('body_class', [$this, 'body_class']);
        // Headline price: a product saved before the choice existed shows "Your own text"
        // when its custom price text is filled in, which is how it behaved then
        add_filter('acf/load_value/key=field_68d3c1a0b0010', [$this, 'price_display_value'], 10, 2);
        // ... and its "From the rates" choice says what this product's rates headline is
        add_filter('acf/prepare_field/key=field_68d3c1a0b0010', [$this, 'price_display_field']);

    }

    /** acf/load_value for "Headline price": nothing stored = what the product did before the field existed. */
    public function price_display_value($value, $postId) {
        if (!is_numeric($postId)) {
            return $value;
        }
        // ACF has already put the field's default in place of a missing value, so ask the
        // meta itself whether a choice was ever stored
        $stored = get_post_meta((int) $postId, 'sibooking_price_display', true);
        if ($stored === 'rates' || $stored === 'custom') {
            return $stored;
        }
        $text = get_post_meta((int) $postId, 'sibooking_custom_price_html_text', true);
        return (is_string($text) && trim($text) !== '') ? 'custom' : 'rates';
    }

    /**
     * acf/prepare_field for "Headline price": the "From the rates" choice shows the headline
     * this product's own rates give, "From the rates (From $18 / hour)", as the shop and the
     * product page print it. Until 1.0.17 it read "(From $50 / day)" on every product, a
     * fixed example that looked like a wrong price (filming triage W35). A product with no
     * rate yet keeps the plain "From the rates".
     *
     * @param array|false $field
     * @return array|false
     */
    public function price_display_field($field) {
        if (!is_array($field) || !isset($field['choices']['rates'])) {
            return $field;
        }
        $headline = self::headlineText(self::editedProductId());
        if ('' !== $headline) {
            /* translators: %s: the product's headline price, e.g. "From $18 / hour" */
            $field['choices']['rates'] = sprintf(__('From the rates (%s)', 'sales-igniter-rentals-bookings-lite'), $headline);
        }
        return $field;
    }

    /** The product being edited on its edit screen, or 0. */
    private static function editedProductId() {
        global $post;
        if ($post instanceof \WP_Post && 'product' === $post->post_type) {
            return (int) $post->ID;
        }
        return 0;
    }

    /**
     * A product's headline price as plain text, "From $18 / hour" or "$449 / week" (the card's
     * own head: amount, period and whether "From" goes in front); '' when it has no rental
     * price.
     *
     * @param int $productId
     * @return string
     */
    public static function headlineText($productId) {
        $product = $productId > 0 && function_exists('wc_get_product') ? wc_get_product((int) $productId) : null;
        if (!$product instanceof \WC_Product) {
            return '';
        }
        try {
            $card = (new self())->pricingCardData($product, true);
        } catch (\Throwable $e) {
            return '';
        }
        if (!is_array($card) || !isset($card['from']['amount']) || (float) $card['from']['amount'] <= 0) {
            return '';
        }
        $unit   = isset($card['from']['label']) ? $card['from']['label'] : (($card['from']['unit'] ?? 'day') === 'hour' ? __('hour', 'sales-igniter-rentals-bookings-lite') : __('day', 'sales-igniter-rentals-bookings-lite'));
        $amount = html_entity_decode(wp_strip_all_tags(self::priceShort($card['from']['amount'])), ENT_QUOTES, 'UTF-8');
        $from   = !isset($card['from']['prefix']) || $card['from']['prefix'];
        return $from
            /* translators: 1: price, 2: "day" or "hour" */
            ? sprintf(_x('From %1$s / %2$s', 'admin product list price', 'sales-igniter-rentals-bookings-lite'), $amount, $unit)
            /* translators: 1: price, 2: "day" or "hour" */
            : sprintf(_x('%1$s / %2$s', 'admin product list price', 'sales-igniter-rentals-bookings-lite'), $amount, $unit);
    }

    /** @var array<int,bool> product ids whose card was printed on this page */
    private static $cardPrinted = [];

    /** Forget which cards were printed (tests render several pages in one process). */
    public static function resetPrinted() {
        self::$cardPrinted = [];
    }

    /* ------------------------------------------------------------ price visible */

    /** Where a rental price shows, as `sibooking_price_visible` is told. */
    const SHOWN_HEADLINE    = 'headline';    // the pricing card, the "From" line, a layout's price html
    const SHOWN_BOOKING_BAR = 'booking_bar'; // the price for the picked dates (Ajax\Price::rental_price(), a grouped page's rows and total)
    const SHOWN_CALENDAR    = 'calendar';    // the date picker's price under each day
    const SHOWN_PURCHASE    = 'purchase';    // the Buy view's price of a rent-or-buy product

    /** The pricing card's rates table shows this many rows, then "Show all N prices": the default of the store's setting. */
    const FOLD_AFTER = 4;

    /** Store settings (Rentals > Settings > Pricing): fold long price tables, and after how many rows. */
    const FOLD_OPTION       = 'sibooking_price_table_fold';
    const FOLD_AFTER_OPTION = 'sibooking_price_table_fold_after';

    /**
     * How many rows a long rates table shows before "Show all N prices": the store's number
     * (1 to 20; FOLD_AFTER when never saved), or 0 when the store turned the fold off.
     *
     * @return int
     */
    public static function foldAfter() {
        $on = \Sibooking\Model\Config::option(self::FOLD_OPTION);
        if (null !== $on && '' !== $on && !$on) {
            return 0;
        }
        $n = (int) \Sibooking\Model\Config::option(self::FOLD_AFTER_OPTION);
        return $n >= 1 ? min(20, $n) : self::FOLD_AFTER;
    }

    /**
     * Whether a rental product's price may be shown in one place on the storefront. True
     * unless a plugin answers false; then that output shows no amount (an empty headline,
     * no total for the picked dates, no price under the calendar's days), and the rest of
     * the page works as before. The admin screens are not asked.
     *
     * @param int    $productId a product or variation id
     * @param string $context   headline | booking_bar | calendar | purchase (the SHOWN_* constants)
     * @return bool
     */
    public static function visible( $productId, $context = self::SHOWN_HEADLINE ) {
        /**
         * Whether a rental product's price may be shown in one place on the storefront.
         * Nothing in this plugin listens; with no listener every price shows.
         *
         * @since 1.0.26
         *
         * @param bool   $visible   true
         * @param int    $productId the product or variation the price is for
         * @param string $context   headline | booking_bar | calendar | purchase
         */
        return false !== apply_filters('sibooking_price_visible', true, (int) $productId, (string) $context);
    }

    /* ------------------------------------------------------------ headline price */

    /** The periods a product's headline price can be quoted per (sibooking_price_period). */
    const PERIODS = ['hour', 'day', 'night', 'week', 'month', 'event'];

    /**
     * day | night: how the store words a daily rate of a product that is not booked by
     * Nights. Since 1.0.15 the word follows "Booked by" (Model\Stay: Nights says night, both
     * Days choices say day) and the store setting "Daily rates are priced per" (Settings >
     * Date Formatting) is gone from the page; a store that saved Night keeps it, hidden but
     * honoured, and is told once (Includes\BookedBy). The arithmetic never changes: a day
     * rental worded per night is still charged by the day.
     */
    public static function defaultPeriod() {
        // the stored row itself: get_field() would answer the field's default ('day') for
        // a store that never saved it, and "never saved" is what the add-on needs to know
        $saved = get_option('options_sibooking_price_period_default', null);
        $value = in_array($saved, ['day', 'night'], true) ? $saved : 'day';
        /**
         * The store's wording for a daily rate.
         *
         * @param string $value day | night
         * @param bool   $saved false when the setting was never saved (the add-on then
         *                      answers from its older Maps setting)
         */
        $value = (string) apply_filters('sibooking_price_period_default', $value, in_array($saved, ['day', 'night'], true));
        return 'night' === $value ? 'night' : 'day';
    }

    /** The product's own "Price shown per" choice: one of PERIODS, or 'auto'. */
    public static function productPeriod($productId) {
        $id = \Sibooking\Model\Guests::fieldsId($productId);
        $v  = $id ? (string) \Sibooking\Model\Config::field('sibooking_price_period', $id) : '';
        return in_array($v, self::PERIODS, true) ? $v : 'auto';
    }

    /**
     * night | day: the noun a rental LENGTH is counted in ("3 nights") -- the
     * product's own day / night choice, else the store's. Week, month, hour and
     * event are headline wording only; lengths stay in days (or nights).
     */
    public static function lengthUnit($productId) {
        $own = self::productPeriod($productId);
        if (in_array($own, ['day', 'night'], true)) {
            return $own;
        }
        // a stay of nights is counted in nights (Model\Stay)
        if ($productId && \Sibooking\Model\Stay::nightly($productId)) {
            return 'night';
        }
        return self::defaultPeriod();
    }

    /**
     * The period a product's headline price is quoted per: hour | day | night |
     * week | month | event | person.
     *
     *   1. the product's own choice (Pricing > Price shown per), when not Automatic (Day and
     *      Night are no longer offered, 1.0.15; a product saved with one keeps it);
     *   2. person, for a product whose guests each take a place (Guests tab);
     *   3. hour, when the product's shortest rate is an hourly one;
     *   4. night for a product booked by Nights ("Booked by", Model\Stay);
     *   5. else day (or the old store wording, defaultPeriod()).
     *
     * @param int|string $productId
     * @param string     $rateUnit  hour | day: the unit of the product's shortest rate
     */
    public static function pricePeriod($productId, $rateUnit = 'day') {
        $own = self::productPeriod($productId);
        if ('auto' !== $own) {
            $period = $own;
        } elseif (\Sibooking\Model\Guests::MODE_PERSON === \Sibooking\Model\Guests::mode($productId)) {
            $period = 'person';
        } elseif ('hour' === $rateUnit) {
            $period = 'hour';
        } elseif ($productId && \Sibooking\Model\Stay::nightly($productId)) {
            $period = 'night'; // a stay of nights is priced per night
        } else {
            $period = self::defaultPeriod();
        }
        /**
         * The period a product's headline price is quoted per.
         *
         * @param string $period   hour|day|night|week|month|event|person
         * @param int    $productId
         * @param string $rateUnit hour|day
         */
        $period = (string) apply_filters('sibooking_price_period_for_product', $period, (int) $productId, $rateUnit);
        return in_array($period, array_merge(self::PERIODS, ['person']), true) ? $period : 'day';
    }

    /** "night", "week", "person": the headline period in lower case. */
    public static function periodName($period) {
        switch ($period) {
            case 'hour':   return __('hour', 'sales-igniter-rentals-bookings-lite');
            case 'night':  return __('night', 'sales-igniter-rentals-bookings-lite');
            case 'week':   return __('week', 'sales-igniter-rentals-bookings-lite');
            case 'month':  return __('month', 'sales-igniter-rentals-bookings-lite');
            case 'year':   return __('year', 'sales-igniter-rentals-bookings-lite');
            /* translators: the price covers one event (a party, a wedding) */
            case 'event':  return __('event', 'sales-igniter-rentals-bookings-lite');
            /* translators: the price is per guest */
            case 'person': return __('person', 'sales-igniter-rentals-bookings-lite');
        }
        return __('day', 'sales-igniter-rentals-bookings-lite');
    }

    /** Minutes in one headline period, for the ones whose AMOUNT differs from the daily rate. */
    public static function periodMinutes($period) {
        switch ($period) {
            case 'hour':  return 60;
            case 'week':  return 7 * 1440;
            case 'month': return 30 * 1440;
        }
        return 1440;
    }

    /** "3 nights" / "3 days". */
    public static function lengthText($days, $unit = 'day') {
        $days = (int) $days;
        return 'night' === $unit
            /* translators: %d: number of nights */
            ? sprintf(_n('%d night', '%d nights', $days, 'sales-igniter-rentals-bookings-lite'), $days)
            /* translators: %d: number of days */
            : sprintf(_n('%d day', '%d days', $days, 'sales-igniter-rentals-bookings-lite'), $days);
    }

    /**
     * What a rental of $minutes costs at the product's rates, date rules left out:
     * the headline's "$449 / week". The add-on answers for its price points
     * (sibooking_headline_amount); Lite runs the plain-rate arithmetic
     * PriceCalculation uses.
     *
     * @return float|null
     */
    public static function periodAmount($product, $minutes, array $rows = []) {
        /**
         * The price of a rental of $minutes for a product priced by an add-on.
         *
         * @param float|null  $amount null: price it on the plain rates
         * @param \WC_Product $product
         * @param int         $minutes
         * @param array       $rows    the pricing card's rows
         */
        $amount = apply_filters('sibooking_headline_amount', null, $product, (int) $minutes, $rows);
        if (null !== $amount) {
            return (float) $amount;
        }
        $rates = \Sibooking\Model\PriceTypes::rates($product->get_id());
        if (('' === (string) $rates['daily'] || null === $rates['daily']) && ('' === (string) $rates['hourly'] || null === $rates['hourly'])) {
            return null;
        }
        $start    = new Carbon('2000-01-03 00:00:00');
        $interval = $start->diffAsCarbonInterval($start->copy()->addMinutes((int) $minutes));
        $price    = (new PriceCalculation())->calculateRegularPriceRule($interval, ['daily_price' => $rates['daily'], 'hourly_price' => $rates['hourly']]);
        return $price > 0 ? (float) $price : null;
    }

    /**
     * The product's headline: the amount, the period it is quoted per, and whether
     * "From" goes in front. Built from the card's rows (pricingCardData()).
     *
     * "From" is dropped only when the product chose its period itself and has
     * exactly one rate, which is that period's own price ("$449 / week" for a skip
     * with a single one-week price) -- anywhere else the shop has other rates, rules
     * or longer tiers, and the figure really is a floor.
     *
     * A product sold only by lengths longer than a day (price points of a week, a month,
     * a year, and no day or hour one) is headlined by its shortest length, at that
     * length's price: "$16,800 / year", "From $300 / 2 weeks" (W-61). Until 1.0.16 its
     * Automatic period spread that price over the days ("$46.03 / night").
     *
     * @return array{amount:float,period:string,label:string,prefix:bool}
     */
    public function headline($product, array $rows, array $shortest, $fromAmount) {
        $id     = $product->get_id();
        $period = self::pricePeriod($id, $shortest['unit']);
        if (in_array($period, ['day', 'night'], true) && 'auto' === self::productPeriod($id)) {
            $sold = $this->soldBy($shortest);
            if ($sold) {
                return [
                    'amount' => round((float) $shortest['price'], 2),
                    'period' => $sold['period'],
                    'label'  => $sold['label'],
                    'prefix' => count($rows) > 1,
                ];
            }
        }
        $amount = (float) $fromAmount;
        if ('person' === $period) {
            // what one guest pays for the shortest block they can book: "From $89 / person" for a
            // four-hour tour, never that block spread over its hours ("$22.25", W07)
            return [
                'amount' => round((float) $shortest['price'], 2),
                'period' => $period,
                'label'  => self::periodName($period),
                'prefix' => !('auto' !== self::productPeriod($id) && count($rows) === 1),
            ];
        }
        if ('hour' === $period && 'hour' === $shortest['unit'] && (int) ($shortest['number'] ?? 1) > 1 && 'auto' === self::productPeriod($id)) {
            $hourly = false;
            foreach ($rows as $r) {
                if (($r['period'] ?? '') === 'h' && (int) ($r['number'] ?? 0) === 1) {
                    $hourly = true;
                    break;
                }
            }
            if (!$hourly) {
                // sold by blocks of hours and no hourly rate: the shortest block at its price,
                // "From $29 / 4 hours" -- the price a customer can book (W07); until 1.0.17 the
                // block was spread over its hours, "From $7.25 / hour", a rate nobody could get
                $label = (string) ($shortest['label'] ?? '');
                return [
                    'amount' => round((float) $shortest['price'], 2),
                    'period' => 'length',
                    'label'  => '' !== $label ? $label : $this->periodLabel((int) $shortest['number'], 'h'),
                    'prefix' => true,
                ];
            }
        }
        $exact  = null;
        $want   = ['hour' => ['h', 1], 'week' => ['w', 1], 'month' => ['m', 1]];
        if (isset($want[$period])) {
            foreach ($rows as $r) {
                if (($r['period'] ?? '') === $want[$period][0] && (int) ($r['number'] ?? 0) === $want[$period][1]) {
                    $exact = $r;
                    break;
                }
            }
            if ($exact) {
                $amount = (float) $exact['price'];
            } elseif (!('hour' === $period && 'hour' === $shortest['unit'])) {
                $computed = self::periodAmount($product, self::periodMinutes($period), $rows);
                if (null !== $computed) {
                    $amount = $computed;
                }
            }
        } elseif (in_array($period, ['day', 'night'], true) && 'hour' === $shortest['unit']) {
            // an hourly-only product the shop words per day: what a whole day costs
            $computed = self::periodAmount($product, 1440, $rows);
            if (null !== $computed) {
                $amount = $computed;
            }
        }
        $explicit = 'auto' !== self::productPeriod($id);
        $single   = count($rows) === 1 && ($exact || (isset($rows[0]['unit']) && ($rows[0]['unit'] === 'day') === !in_array($period, ['hour', 'week', 'month'], true)));
        return [
            'amount' => round(Money::settle($amount), 2),
            'period' => $period,
            'label'  => self::periodName($period),
            'prefix' => !($explicit && $single),
        ];
    }

    /**
     * The length a product is sold by, when its shortest price point is longer than a day:
     * period week | month | year for one of them, `length` for several ("2 weeks", "3
     * days"), and the words the headline prints after the "/". Null for a day, a night or
     * an hour (the headline then quotes its rate).
     *
     * @param array $row a pricing card row: {label, price, days, unit, number, period}
     * @return array{period:string,label:string}|null
     */
    public function soldBy(array $row) {
        if ('day' !== ($row['unit'] ?? '') || (float) ($row['days'] ?? 0) <= 1.0001) {
            return null;
        }
        $number = max(1, (int) ($row['number'] ?? 1));
        $words  = ['w' => 'week', 'm' => 'month', 'y' => 'year'];
        $code   = (string) ($row['period'] ?? '');
        if (1 === $number && isset($words[$code])) {
            return ['period' => $words[$code], 'label' => self::periodName($words[$code])];
        }
        $label = (string) ($row['label'] ?? '');
        if ('' === $label) {
            $label = $this->periodLabel($number, $code ?: 'd');
        }
        return ['period' => 'length', 'label' => $label];
    }

    /**
     * Does the product show its own price text instead of the rates? "Headline
     * price" = Your own text, or -- for a product saved before that choice existed --
     * a filled-in custom price text, which is how it worked until then.
     */
    public static function usesCustomText($productId) {
        $id = \Sibooking\Model\Guests::fieldsId($productId);
        if (!$id || !function_exists('get_field')) {
            return false;
        }
        $display = \Sibooking\Model\Config::field('sibooking_price_display', $id);
        if ('rates' === $display) {
            return false;
        }
        $text = \Sibooking\Model\Config::field('sibooking_custom_price_html_text', $id);
        $text = is_string($text) ? trim($text) : '';
        if ('custom' === $display) {
            return '' !== $text;
        }
        return '' !== $text;
    }

    /**
     * The product's own price text with {price} and {period} filled in, or '' when
     * the product shows its rates.
     *
     * @param \WC_Product $product
     * @param array|null  $card    pricingCardData(), when the caller has it
     */
    public function customText($product, $card = null) {
        if (!$product || !self::usesCustomText($product->get_id())) {
            return '';
        }
        $text = trim((string) \Sibooking\Model\Config::field('sibooking_custom_price_html_text', \Sibooking\Model\Guests::fieldsId($product->get_id())));
        if (false === strpos($text, '{')) {
            return $text;
        }
        $card = is_array($card) ? $card : $this->pricingCardData($product, true);
        $amount = $card ? self::priceShort($card['from']['amount']) : '';
        $period = $card ? (string) ($card['from']['label'] ?? '') : '';
        return strtr($text, ['{price}' => $amount, '{period}' => esc_html($period)]);
    }

    /** True when the Calendar Styler's product page layout shows the pricing card (the layout's `card`). */
    public function isModernLayout() {
        return (new CalendarStyle())->hasModernPricing();
    }

    /**
     * body.sib-pricing-modern on a booking product's page, and on a page that holds one's
     * booking form through `[product_page]` (LoadAssets::rentalProductPageIn()), so the
     * stylesheet can hide the theme's empty p.price.
     */
    public function body_class($classes) {
        if (function_exists('is_product') && is_product() && $this->isModernLayout()) {
            $product = wc_get_product();
            if ($product && sibooking_is_booking($product)) {
                $classes[] = 'sib-pricing-modern';
            }
        } elseif (is_singular() && $this->isModernLayout()) {
            $post = get_post();
            if ($post && LoadAssets::rentalProductPageIn((string) $post->post_content)) {
                $classes[] = 'sib-pricing-modern';
            }
        }
        return $classes;
    }

    /** True when $product is the product this single product page is about (the card is printed by print_pricing_card(), not inside p.price). */
    private function isMainProductOnItsPage($product) {
        return function_exists('is_product') && is_product() && (int) get_queried_object_id() === (int) $product->get_id();
    }

    /**
     * woocommerce_single_product_summary (priority 11) / astra_woo_single_price_after:
     * the pricing card under the title, modern pricing only.
     */
    public function print_pricing_card() {
        if (!function_exists('is_product') || !is_product() || !$this->isModernLayout()) {
            return;
        }
        $product = wc_get_product();
        if (!$product || !sibooking_is_booking($product) || !$this->isMainProductOnItsPage($product)) {
            return;
        }
        if (!empty(self::$cardPrinted[$product->get_id()])) {
            return;
        }
        // a rent-or-buy product shows its card in the Rent view (Includes\RentBuy)
        if (RentBuy::applies($product)) {
            return;
        }
        self::$cardPrinted[$product->get_id()] = true;
        echo wp_kses($this->pricingCardHtml($product), self::cardAllowedHtml());
    }

    /**
     * A real admin page render (not the front end, and not AJAX).
     *
     * `wp_doing_ajax()` is excluded deliberately: admin-ajax.php sets is_admin() true for
     * *front-end* requests too (cart fragments, composite and bundle refreshes), and those
     * must keep the storefront markup.
     */
    private function isAdminScreen() {
        return is_admin() && ! wp_doing_ajax();
    }

    /**
     * One line for an admin Price column: "$46.03 / day", or "From $46.03 / day (4 rates)"
     * for a product with a rate grid.
     *
     * Deliberately ignores the product's custom price html text and the sibooking_rental_price
     * filter: both are storefront display overrides and can be arbitrary markup, which is the
     * thing this method exists to keep out of the column. All rate rows are counted, not just
     * the ones the shop's "number of price points" setting would show.
     */
    public function adminPriceHtml($product) {
        $card = $this->pricingCardData($product, true);
        if (!$card) {
            return '';
        }
        $amount = wc_price($card['from']['amount']);
        $unit   = isset($card['from']['label']) ? $card['from']['label'] : ($card['from']['unit'] === 'hour' ? __('hour', 'sales-igniter-rentals-bookings-lite') : __('day', 'sales-igniter-rentals-bookings-lite'));
        if ($card['type'] !== 'tiers') {
            return sprintf(
                /* translators: 1: price, 2: "day" or "hour" */
                _x('%1$s / %2$s', 'admin product list price', 'sales-igniter-rentals-bookings-lite'), $amount, $unit);
        }
        $html = sprintf(
            /* translators: 1: price, 2: "day" or "hour" */
            _x('From %1$s / %2$s', 'admin product list price', 'sales-igniter-rentals-bookings-lite'), $amount, $unit);
        $rates = count($card['rows']);
        if ($rates > 1) {
            $html .= ' <small>' . sprintf(
                /* translators: %d: number of rental rate tiers */
                _n('(%d rate)', '(%d rates)', $rates, 'sales-igniter-rentals-bookings-lite'), $rates) . '</small>';
        }
        return $html;
    }

    public function get_rental_html_price($price_html, $product)
    {
        // the product WooCommerce passes (PERF-02): re-loading it with wc_get_product() on
        // every price shown cost a product load per loop item for nothing
        if (!$product instanceof \WC_Product) {
            return $price_html;
        }

        if (sibooking_is_booking($product) === true) {

            // a variation of a rental: its product's card or price line says what it costs;
            // WooCommerce's variation price (a purchase price) would only mislead
            if ($product->is_type('variation')) {
                return $this->isAdminScreen() ? $price_html : '';
            }

            // Admin list tables call get_price_html() for their Price column. The pricing
            // card does not belong in a narrow cell with none of the
            // front-end CSS loaded -- the card alone is ~1 KB ending in a <table>, which
            // renders as an unreadable run-on ("From$46.03/ dayRatesPeriodPricePer day...").
            if ($this->isAdminScreen()) {
                return $this->adminPriceHtml($product);
            }

            // a price a plugin keeps off the storefront: no card, no "From" line, no layout price
            if (!self::visible($product->get_id(), self::SHOWN_HEADLINE)) {
                return '';
            }

            if (!$this->isModernLayout()) {
                /**
                 * The price HTML of a rental product under a product page layout that does
                 * not show the pricing card: the plugin that registered that layout (see
                 * CalendarStyle::layouts()) returns it.
                 *
                 * @param string      $price_html what WooCommerce would print
                 * @param \WC_Product $product
                 */
                return (string) apply_filters('sibooking_layout_price_html', $price_html, $product);
            }
            // a theme's sticky add-to-cart bar (Storefront, under the footer): the lowest rate,
            // the card itself does not fit there
            if (doing_action('storefront_after_footer')) {
                return RentBuy::rentFromHtml($product);
            }
            // the page's own product gets its card printed after p.price (print_pricing_card);
            // variations, loops and everything else get the card inline
            return $this->isMainProductOnItsPage($product) ? '' : $this->pricingCardHtml($product);
        } else {
            return $price_html;
        }
    }

    /**
     * Convert price period to human readable format if $pricenumber is > 1 make it plural
     *
     * @param $pricenumber
     * @param $period
     * @return string
     */
    public function convertPricePeriod($pricenumber,$period){
        switch ($period) {
            case 'h':
                return _n('Hour', 'Hours', $pricenumber, 'sales-igniter-rentals-bookings-lite');
            case 'd':
                return _n('Day', 'Days', $pricenumber, 'sales-igniter-rentals-bookings-lite');
            case 'n':
                // a day, worded as a night (Price shown per: night)
                return _n('Night', 'Nights', $pricenumber, 'sales-igniter-rentals-bookings-lite');
            case 'w':
                return _n('Week', 'Weeks', $pricenumber, 'sales-igniter-rentals-bookings-lite');
            case 'm':
                return _n('Month', 'Months', $pricenumber, 'sales-igniter-rentals-bookings-lite');
            case 'y':
                return _n('Year', 'Years', $pricenumber, 'sales-igniter-rentals-bookings-lite');
            default:
                return '';
        }
    }

    /**
     * The default callback of `sibooking_rental_price`: the product's own price text
     * (Pricing > Headline price = Your own text) in place of the generated one.
     *
     * A product whose text field was never saved (made by a script, an import, the REST
     * API or Theme Import / Export: get_field() is null there) keeps the price it was
     * given (W-04). It returned null, which the Original layout printed as no price at all.
     */
    public function replace_price_html($price_html){
        $product = wc_get_product();
        if(is_object($product)){
            $raw = \Sibooking\Model\Config::field('sibooking_custom_price_html_text',$product->get_id());
            if (null === $raw) {
                return $price_html;
            }
            if (self::usesCustomText($product->get_id())) {
                $price_html = $this->customText($product);
            }
        }
        return $price_html;
    }

    // Seems most powerful

    /**
     * @param $price
     * @param \WC_Product $product
     * @return int|mixed|null
     */
    public function set_rental_price_product($price = null, $product = null) {
        // runs on every woocommerce_product_get_price call for every product: the cheap test
        // first -- only a product object carrying rental dates is priced here (PRC-20; the
        // `$product->get_meta['...']` purchase check that stood before it read an array offset of
        // a method and was always empty, so it is gone with no change in behaviour)
        if (!$product instanceof \WC_Product) {
            return $price;
        }
        $startDate = $product->get_meta('sibooking-from');
        if($startDate == '') {
            return $price;
        }
        if(!sibooking_is_booking($product)){
            return $price;
        }

        $endDate = $product->get_meta('sibooking-to');

        $dates = apply_filters('sibooking_adjustdates_beforeproductprice', ['start' => $startDate, 'end' => $endDate], $product);
        $startDate = $dates['start'];
        $endDate = $dates['end'];

        $price = $this->priceCalculation->linePrice($product->get_id(), $startDate, $endDate, 1, [], ['product' => $product])['total'];

        return $price;
    }


    /**
     * @param $cart_item
     * @return int|mixed
     */
    public function set_rental_price_cart($cart_item, $cart_item_key) {
        $product = wc_get_product($cart_item['product_id']);
        $isbooking = sibooking_is_booking($product);
        $isbookingpurchase = !empty($cart_item['_sibooking-isbookingpurchase']) ? true : false;
        if(!$isbooking){
            return $cart_item;
        }
        if($isbookingpurchase){
            return RentBuy::priceLine($cart_item); // a sale price alone is its price
        }

        $startDate = $cart_item['sibooking-from'];
        $endDate = $cart_item['sibooking-to'];

        $dates = apply_filters('sibooking_adjustdates_beforecartprice', ['start' => $startDate, 'end' => $endDate], $cart_item);

        $startDate = $dates['start'];
        $endDate = $dates['end'];

        // the line's price for its quantity and party, spread over the units: WooCommerce
        // prices a cart line as unit x quantity. A price that cannot be worked out refuses the
        // add with a notice a shopper can read (WooCommerce printed the exception's own text,
        // and did not catch a \TypeError at all: PRC-02).
        $line = $this->guardedLinePrice($product, $startDate, $endDate, $cart_item['quantity'] ?? 1, \Sibooking\Model\Guests::fromCartItem($cart_item), ['cart_item' => $cart_item], 'cart_add');
        if (null === $line) {
            // escaped like WooCommerce's own add-to-cart refusals (Plugin Check: ExceptionNotEscaped)
            throw self::refusal(esc_html(\Sibooking\Model\PricingGuard::shopperMessage($product->get_name())));
        }
        $price = PriceCalculation::averageUnit($line);
        // unified pricing: the engine's answer travels with the line to the order (Model\Pricing\Unified::SNAPSHOT_META)
        $cart_item = \Sibooking\Model\Pricing\Unified::withSnapshot($cart_item, $line);

        // the price goes on the line's own product: for a variation that is the variation, which
        // WooCommerce put in the line. Replacing it with the parent (as this did until 1.0.13) left
        // the parent in the line for the rest of the request -- the Store API's add-item response,
        // the mini-cart fragments and fee hooks saw the wrong product (PRC-19).
        if (isset($cart_item['data']) && $cart_item['data'] instanceof \WC_Product) {
            $cart_item['data']->set_price($price);
        } else {
            $product->set_price($price);
            $cart_item['data'] = $product;
        }

        return $cart_item;
    }

    /**
     * linePrice() for a cart path, behind the pricing guard: null when it cannot be worked out
     * (logged, counted for Diagnostics).
     *
     * @return array|null
     */
    private function guardedLinePrice($product, $start, $end, $qty, array $guests, array $context, $path) {
        $id = $product instanceof \WC_Product ? $product->get_id() : (int) $product;
        return \Sibooking\Model\PricingGuard::run(function () use ($id, $start, $end, $qty, $guests, $context) {
            return $this->priceCalculation->linePrice($id, $start, $end, $qty, $guests, $context);
        }, ['product_id' => $id, 'start' => $start, 'end' => $end, 'path' => $path]);
    }

    /**
     * The exception that refuses an add to cart: WooCommerce's cart catches an \Exception and
     * shows its message; the Store API answers a RouteException with that message and a 400
     * instead of a 500.
     *
     * @return \Exception
     */
    private static function refusal($message) {
        if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
            return new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('sibooking_rental_unpriceable', $message, 400);
        }
        return new \Exception($message);
    }

    /**
     * Re-price a line with a party after its quantity changed (woocommerce_after_cart_item_quantity_update).
     * Lines without a party keep their unit price, as before: it does not depend on the quantity.
     */
    public function reprice_after_quantity_update($cartItemKey, $quantity, $oldQuantity = 0, $cart = null) {
        $cart = $cart ?: (function_exists('WC') ? WC()->cart : null);
        if (!$cart || empty($cart->cart_contents[$cartItemKey]) || (int) $quantity <= 0) {
            return;
        }
        $item = $cart->cart_contents[$cartItemKey];
        if (empty($item['sibooking-from']) || !empty($item['_sibooking-isbookingpurchase']) || empty($item['data'])) {
            return;
        }
        // under unified pricing every line is re-priced, so the snapshot it carries to the order is for its quantity
        if (!\Sibooking\Model\Guests::fromCartItem($item) && !\Sibooking\Model\Pricing\Unified::enabled((int) $item['product_id'])) {
            return;
        }
        $dates = apply_filters('sibooking_adjustdates_beforecartprice', ['start' => $item['sibooking-from'], 'end' => $item['sibooking-to']], $item);
        // with the cart line as the price context, as the add and the restore pass it: a price that
        // depends on the line (Multi Location's location for it) was worked out without it here, so the
        // quantity change totalled the line at the wrong location's price until the next request (PRC-14)
        $line  = $this->guardedLinePrice((int) $item['product_id'], $dates['start'], $dates['end'], (int) $quantity, \Sibooking\Model\Guests::fromCartItem($item), ['cart_item' => $item], 'quantity');
        if (null === $line) {
            return; // logged; the line keeps the price it had, and the next restore takes it out if it still cannot be priced
        }
        $item['data']->set_price(PriceCalculation::averageUnit($line));
        $cart->cart_contents[$cartItemKey] = \Sibooking\Model\Pricing\Unified::withSnapshot($cart->cart_contents[$cartItemKey], $line);
    }

    /**
     * Set correct price for Booking.
     *
     * @param array  $session_data  The session data.
     * @param array  $cart_item     The cart item.
     * @param string $cart_item_key The cart item key.
     *
     * @return array
     */
    public function woocommerce_get_cart_item_from_session( $session_data, $cart_item, $cart_item_key ) {

        $product = wc_get_product($cart_item['product_id']);
        $isbooking = sibooking_is_booking($product);
        $isbookingpurchase = !empty($cart_item['_sibooking-isbookingpurchase']) ? true : false;
        if(!$isbooking){
            return $session_data;
        }
        if($isbookingpurchase){
            return RentBuy::priceLine($session_data); // a sale price alone is its price
        }

        $startDate = $cart_item['sibooking-from'];
        $endDate = $cart_item['sibooking-to'];

        $dates = apply_filters('sibooking_adjustdates_beforecartsession', ['start' => $startDate, 'end' => $endDate], $cart_item);

        $startDate = $dates['start'];
        $endDate = $dates['end'];

        // WooCommerce catches nothing while it restores a cart: a price that cannot be worked out
        // used to be a fatal error on every page for a shopper who had the product in the cart
        // (PRC-02). The line is marked and taken out once the cart is loaded.
        $line = $this->guardedLinePrice($product, $startDate, $endDate, $session_data['quantity'] ?? ($cart_item['quantity'] ?? 1), \Sibooking\Model\Guests::fromCartItem($cart_item), ['cart_item' => $cart_item], 'cart_restore');
        if (null === $line) {
            $session_data['_sibooking_unpriceable'] = true;
            return $session_data;
        }
        $price = PriceCalculation::averageUnit($line);
        $session_data = \Sibooking\Model\Pricing\Unified::withSnapshot($session_data, $line);

        $session_data['data']->set_price($price);

        return $session_data;
    }

    /**
     * woocommerce_cart_loaded_from_session: take out the lines whose price could not be worked
     * out while the cart was restored, and say so once per line.
     *
     * @param \WC_Cart $cart
     */
    public function remove_unpriceable_lines($cart) {
        if (!$cart instanceof \WC_Cart) {
            return;
        }
        foreach ($cart->get_cart() as $key => $item) {
            if (empty($item['_sibooking_unpriceable'])) {
                continue;
            }
            $name = isset($item['data']) && $item['data'] instanceof \WC_Product ? $item['data']->get_name() : '';
            $cart->remove_cart_item($key);
            if (function_exists('wc_add_notice') && !wp_doing_cron()) {
                /* translators: %s: product name */
                $message = '' !== $name ? sprintf(__('%s was removed from your cart because its price could not be worked out for those dates. Please add it again with other dates, or contact us.', 'sales-igniter-rentals-bookings-lite'), $name) : __('A rental was removed from your cart because its price could not be worked out for those dates. Please add it again with other dates, or contact us.', 'sales-igniter-rentals-bookings-lite');
                wc_add_notice(esc_html($message), 'notice');
            }
        }
    }

    /**
     * woocommerce_ajax_order_item filter: price a rental line item added in the order
     * editor for the dates posted with it (or the shop-wide dates), if there are any.
     * Always hands the item back -- WooCommerce passes the return value on to
     * woocommerce_ajax_add_order_item_meta and woocommerce_ajax_order_items_added.
     *
     * @param \WC_Order_Item_Product|mixed $item
     * @return \WC_Order_Item_Product|mixed
     */
    public function set_rental_price_admin_order($item) {
        if (!$item instanceof \WC_Order_Item_Product) {
            return $item;
        }
        $product = $item->get_product();
        if (!$product) {
            return $item;
        }

        $isbooking = sibooking_is_booking($product);
        $isbookingpurchase = !empty($item->get_meta('_sibooking-isbookingpurchase')) ? true : false;
        
        if (!$isbooking || $isbookingpurchase == true) {
            return $item;
        }

        $dates = $this->datesCart->getDatesPostorGlobal();
        $startDate = $dates[0] ?? '';
        $endDate = $dates[1] ?? '';

        if (empty($startDate) || empty($endDate)) {
            return $item;
        }

        $dates = apply_filters('sibooking_adjustdates_beforeadminorder', ['start' => $startDate, 'end' => $endDate], $item);

        $startDate = $dates['start'];
        $endDate = $dates['end'];

        // the whole line: its quantity and party (this set one unit's price as the line
        // total before, which under-charged a line of more than one)
        // a variation is priced by its product's rates, as the cart prices it
        $priceId = \Sibooking\Model\PricingSubject::of($product->get_id());
        $line = \Sibooking\Model\PricingGuard::run(function () use ($priceId, $startDate, $endDate, $item) {
            return $this->priceCalculation->linePrice($priceId, $startDate, $endDate, $item->get_quantity(), \Sibooking\Model\Guests::fromOrderItem($item), ['order_item' => $item]);
        }, ['product_id' => $priceId, 'start' => $startDate, 'end' => $endDate, 'path' => 'admin_add_item']);
        if (null === $line) {
            return $item; // logged: the line keeps WooCommerce's own price, to be set by hand
        }

        // stored excluding tax, as WooCommerce stores every line: on a store that enters prices
        // with tax the price as entered charged the tax a second time (PRC-09)
        \Sibooking\Model\OrderLinePrice::write($item, $line['total']);
        $item->save();
        return $item;
    }






    /* ------------------------------------------------------------------ modern layout: pricing card */

    /**
     * Days in one price period, for the per-day equivalent column. Months and
     * years are display approximations only; the cart prices with Carbon.
     */
    public static function periodDays($number, $period) {
        $n = (float) $number;
        switch ($period) {
            case 'h': return $n / 24;
            case 'd': return $n;
            case 'n': return $n;
            case 'w': return $n * 7;
            case 'm': return $n * 30;
            case 'y': return $n * 365;
        }
        return 0.0;
    }

    /** The translated period word in lower case: "day", "weeks". */
    public function periodWord($number, $period) {
        $word = $this->convertPricePeriod((int) $number, $period);
        return function_exists('mb_strtolower') ? mb_strtolower($word) : strtolower($word);
    }

    /** "1 day", "2 weeks", "3 hours" from the plugin's period notation. */
    public function periodLabel($number, $period) {
        return trim((int) $number . ' ' . $this->periodWord($number, $period));
    }

    /** Plain-text price for use inside a label: "$20.00" (entities decoded, no markup). */
    public static function priceText($amount) {
        return html_entity_decode(wp_strip_all_tags(wc_price(Money::settle($amount))), ENT_QUOTES, 'UTF-8');
    }

    /** wc_price() without the decimals when the amount is whole ("$50", "$12.50"). */
    public static function priceShort($amount) {
        $amount = Money::settle($amount);
        return wc_price($amount, ['decimals' => abs($amount - round($amount)) < 0.005 ? 0 : wc_get_price_decimals()]);
    }

    /**
     * The rows and headline of the pricing card for a product: a "Per day"
     * (and/or "Per hour") row from the plain rates, or whatever rows an add-on
     * supplies for a product it prices itself (sibooking_pricing_card_rows).
     *
     * @return array|null null when the product has no rental price at all
     */
    /**
     * @param \WC_Product $product
     * @param bool        $allRows true for the REST API: every rate row, never the
     *                             sibooking_pricepoints display cap
     */
    public function pricingCardData($product, $allRows = false) {
        $id        = $product->get_id();
        $rows      = [];
        // "on its own page" = this product (or a variation's parent) is the queried product;
        // is_product() alone is also true while the related-products loop renders
        $queried       = function_exists('is_product') && is_product() ? (int) get_queried_object_id() : 0;
        $isProductPage = $queried > 0 && ((int) $product->get_id() === $queried || (int) $product->get_parent_id() === $queried);
        /**
         * Lets an add-on supply the card's rows for a product it prices itself
         * (one row per price point, say). Each row is
         * {label, price, days, unit, number, period, addon|null}.
         *
         * @param array|null  $rows
         * @param \WC_Product $product
         * @param bool        $allRows       every row, never the display cap
         * @param bool        $isProductPage the product's own page
         */
        $addonRows = apply_filters('sibooking_pricing_card_rows', null, $product, $allRows, $isProductPage);
        $night     = self::lengthUnit($id) === 'night';
        if (is_array($addonRows)) {
            $rows = $addonRows;
            if ($night) {
                // "3 nights" rather than "3 days" for a shop that words its rates per night
                foreach ($rows as $i => $r) {
                    if (($r['period'] ?? '') === 'd' && ($r['label'] ?? '') === $this->periodLabel($r['number'] ?? 1, 'd')) {
                        $rows[$i]['label'] = $this->periodLabel($r['number'] ?? 1, 'n');
                    }
                }
            }
        } else {
            $rates  = \Sibooking\Model\PriceTypes::rates($id);
            $daily  = $rates['daily'];
            $hourly = $rates['hourly'];
            if ($hourly !== '' && $hourly !== null && $hourly !== false) {
                $rows[] = ['label' => __('Per hour', 'sales-igniter-rentals-bookings-lite'), 'price' => (float) $hourly, 'days' => 1 / 24, 'unit' => 'hour', 'number' => 1, 'period' => 'h', 'addon' => null];
            }
            if ($daily !== '' && $daily !== null && $daily !== false) {
                $rows[] = ['label' => $night ? __('Per night', 'sales-igniter-rentals-bookings-lite') : __('Per day', 'sales-igniter-rentals-bookings-lite'), 'price' => (float) $daily, 'days' => 1, 'unit' => 'day', 'number' => 1, 'period' => 'd', 'addon' => null];
            }
        }
        if (!$rows) {
            return null;
        }
        // headline: the shortest period's price in its own unit ("From $50 / day"); the
        // sub-line names the cheapest per-day equivalent when a longer tier beats it
        $shortest = null;
        foreach ($rows as $r) {
            if ($shortest === null || $r['days'] < $shortest['days']) {
                $shortest = $r;
            }
        }
        // daily headline when there is a daily row (regular pricing lists hour then day)
        foreach ($rows as $r) {
            if (!is_array($addonRows) && $r['unit'] === 'day') {
                $shortest = $r;
            }
        }
        $fromAmount = $shortest['unit'] === 'hour' ? $shortest['price'] / max(1, $shortest['number']) : $shortest['price'] / max(1, $shortest['days']);
        $best = null;
        foreach ($rows as $r) {
            if ($r['days'] >= 1) {
                $perDay = $r['price'] / $r['days'];
                if ($best === null || $perDay < $best['perDay'] - 0.005) {
                    $best = ['perDay' => $perDay, 'row' => $r];
                }
            }
        }
        $headline = $this->headline($product, $rows, $shortest, $fromAmount);
        $sub = '';
        // "as low as" only against a daily headline: a week's or an event's price is not a per-day figure
        if ($best && $shortest['unit'] === 'day' && in_array($headline['period'], ['day', 'night', 'person'], true) && $best['perDay'] < $fromAmount - 0.005) {
            $sub = $night
                ? sprintf(/* translators: 1: price per night, 2: period label */ __('As low as %1$s / night on %2$s', 'sales-igniter-rentals-bookings-lite'), wc_price(Money::settle($best['perDay'])), $best['row']['label'])
                : sprintf(/* translators: 1: price per day, 2: period label */ __('As low as %1$s / day on %2$s', 'sales-igniter-rentals-bookings-lite'), wc_price(Money::settle($best['perDay'])), $best['row']['label']);
        }
        $units = null;
        if ((new CalendarStyle())->showUnitsLeft() && $product->managing_stock()) {
            $units = (int) $product->get_stock_quantity();
        }
        return [
            // tiers: rows another plugin supplied (sibooking_pricing_card_rows); regular: the day / hour rates
            'type'   => is_array($addonRows) ? 'tiers' : 'regular',
            // amount / period / label / prefix: the headline the card prints (per night, week,
            // event ...); rate / unit: the product's shortest rate and its unit, which is what
            // amount used to be (the REST API's `from` reads rate / unit)
            'from'   => ['amount' => $headline['amount'], 'unit' => $shortest['unit'], 'rate' => $fromAmount, 'period' => $headline['period'], 'label' => $headline['label'], 'prefix' => $headline['prefix']],
            'sub'    => $sub,
            'rows'   => $rows,
            'units'  => $units,
            'style'  => (new CalendarStyle())->getCalendarStyle(),
            'open'   => $isProductPage ? 'auto' : 'false',
            'loop'   => !$isProductPage,
            'custom' => '',
            'length_unit' => $night ? 'night' : 'day',
            // the price for the visitor's dates, when something fills it in (sibooking_pricing_card)
            'total'  => null,
        ];
    }

    /**
     * The modern pricing card for a product, or '' when it has no rental price (or a
     * plugin keeps it off the storefront, see visible()).
     * Honours the product's "custom price html text" and the sibooking_rental_price
     * filter (whose default callback, replace_price_html(), returns null for a
     * product where that text field was never saved -- such a reply is ignored).
     */
    public function pricingCardHtml($product) {
        if (!self::visible($product->get_id(), self::SHOWN_HEADLINE)) {
            return '';
        }
        $card = $this->pricingCardData($product);
        if ($card === null) {
            return '';
        }
        // a card on the storefront needs its stylesheet and Rates toggle, wherever it renders
        if (!is_admin() || wp_doing_ajax()) {
            LoadAssets::ensure_pricing_card_assets();
        }
        $custom = $this->customText($product, $card);
        $card['custom'] = $custom;
        /**
         * Change the card's rows / headline before it is rendered.
         *
         * @param array       $card    see pricingCardData()
         * @param \WC_Product $product
         */
        $card = apply_filters('sibooking_pricing_card', $card, $product);
        $html = self::renderCard($card);
        $filtered = apply_filters('sibooking_rental_price', $html);
        if (is_string($filtered) && $filtered !== '' && $filtered !== $html && $filtered !== $custom) {
            $html = $filtered;
        }
        return $html;
    }

    /** Sample card for the Calendar Styler's preview frame: an hourly and a daily rate. */
    public static function sampleCard(CalendarStyle $style) {
        return [
            'type'   => 'regular',
            'from'   => ['amount' => 50, 'unit' => 'day'],
            'sub'    => '',
            'rows'   => [
                ['label' => __('Per hour', 'sales-igniter-rentals-bookings-lite'), 'price' => 8, 'days' => 1 / 24, 'unit' => 'hour', 'number' => 1, 'period' => 'h', 'addon' => null],
                ['label' => __('Per day', 'sales-igniter-rentals-bookings-lite'), 'price' => 50, 'days' => 1, 'unit' => 'day', 'number' => 1, 'period' => 'd', 'addon' => null],
            ],
            'units'  => $style->showUnitsLeft() ? 3 : null,
            'style'  => $style->getCalendarStyle(),
            'open'   => 'auto',
            'loop'   => false,
            'custom' => '',
        ];
    }

    /**
     * The tags the pricing card may contain when it is printed: WordPress's post tags
     * (the shop's own custom price HTML is already limited to those), plus the Rates
     * toggle with its chevron icon, the "Show all N prices" button under a long table
     * and <bdi>, which wc_price() wraps every amount in.
     *
     * @return array<string, array<string, bool>>
     */
    public static function cardAllowedHtml() {
        $tags = wp_kses_allowed_html('post');
        $tags['bdi'] = [];
        $tags['button'] = array_merge(isset($tags['button']) ? $tags['button'] : [], ['type' => true, 'class' => true, 'aria-expanded' => true, 'aria-controls' => true, 'data-more' => true, 'data-less' => true]);
        $tags['table'] = array_merge(isset($tags['table']) ? $tags['table'] : [], ['id' => true, 'class' => true]);
        $tags['svg'] = ['viewbox' => true, 'width' => true, 'height' => true, 'class' => true, 'aria-hidden' => true, 'focusable' => true, 'fill' => true, 'stroke' => true];
        $tags['path'] = ['d' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true];
        return $tags;
    }

    /**
     * Markup of the pricing card:
     *
     *   <div class="sib-pricing sib-style-airy" data-open="auto">
     *     <div class="sib-pricing-head">From <b>$50</b> / day · [n available] · [sub-line] · [Rates ▾]</div>
     *     <table class="sib-rates">period | price | per-day equivalent or "then $20 / extra day"</table>
     *     [<button class="sib-rates-more">Show all 7 prices</button>]
     *   </div>
     *
     * data-open: "auto" = the product page's card: the table shows on every width, with no
     * Rates toggle; "false" / "true" = a card that starts folded / open behind the Rates
     * toggle (the loop cards of the shop grids start folded).
     * A table of more than foldAfter() rows (the store's setting, 4 by default; $card['fold_after']
     * overrides it, 0 = never fold) shows its first rows, then a "Show all N prices" button
     * (aria-expanded, aria-controls) that shows the rest and folds them back (2026-12-10;
     * sibooking-pricing-card.js). It replaces the old fold of the whole table on phones.
     */
    public static function renderCard(array $card) {
        $cls = 'sib-pricing sib-style-' . sanitize_html_class($card['style'] ?? 'airy') . (!empty($card['loop']) ? ' sib-pricing--loop' : '');
        if (!empty($card['total']) && is_array($card['total'])) {
            $cls .= ' has-total';
        }
        if (!empty($card['custom'])) {
            return '<div class="' . esc_attr($cls) . ' sib-pricing--custom"><div class="sib-pricing-head"><span class="sib-pricing-custom">' . wp_kses_post($card['custom']) . '</span></div></div>';
        }
        $unitLabel = isset($card['from']['label']) ? $card['from']['label'] : (($card['from']['unit'] ?? 'day') === 'hour' ? __('hour', 'sales-igniter-rentals-bookings-lite') : __('day', 'sales-igniter-rentals-bookings-lite'));
        $night     = ($card['length_unit'] ?? 'day') === 'night';
        $h  = '<div class="' . esc_attr($cls) . '" data-open="' . esc_attr($card['open'] ?? 'auto') . '" data-period="' . esc_attr($card['from']['period'] ?? (($card['from']['unit'] ?? 'day') === 'hour' ? 'hour' : 'day')) . '" data-length-unit="' . esc_attr($night ? 'night' : 'day') . '">';
        $h .= '<div class="sib-pricing-head">';
        $pre = !isset($card['from']['prefix']) || $card['from']['prefix'] ? '<span class="sib-pricing-pre">' . esc_html__('From', 'sales-igniter-rentals-bookings-lite') . '</span>' : '';
        $h .= '<span class="sib-pricing-from">' . $pre . '<b class="sib-pricing-amt">' . self::priceShort($card['from']['amount']) . '</b><span class="sib-pricing-unit">/ ' . esc_html($unitLabel) . '</span></span>';
        // the price for the visitor's dates: filled in for a loop by whatever knows the
        // dates (sibooking_pricing_card), and on the product page by the picker's quote
        if (!empty($card['total']) && is_array($card['total'])) {
            $h .= '<span class="sib-pricing-total"><b class="sib-pricing-amt">' . self::priceShort($card['total']['amount']) . '</b> <span class="sib-pricing-total-label">' . esc_html($card['total']['label'] ?? '') . '</span></span>';
        }
        if (isset($card['units']) && $card['units'] !== null) {
            $n = (int) $card['units'];
            $availCls = $n <= 0 ? ' out' : ($n <= 2 ? ' low' : '');
            $availTxt = $n <= 0 ? __('Booked out', 'sales-igniter-rentals-bookings-lite') : sprintf(/* translators: %d: units available */ _n('%d unit available', '%d units available', $n, 'sales-igniter-rentals-bookings-lite'), $n);
            $h .= '<span class="sib-pricing-avail' . $availCls . '"><i></i>' . esc_html($availTxt) . '</span>';
        }
        if (!empty($card['sub'])) {
            $h .= '<span class="sib-pricing-sub">' . wp_kses_post($card['sub']) . '</span>';
        }
        // what the price covers, from whatever knows (the add-on: "Price for up to 2
        // guests · $25 per extra guest per night")
        if (!empty($card['notes']) && is_array($card['notes'])) {
            foreach ($card['notes'] as $note) {
                $h .= '<span class="sib-pricing-sub sib-pricing-note">' . wp_kses_post($note) . '</span>';
            }
        }
        // the Rates toggle only on a card that can start folded: the product page's card always
        // shows its table (its long tables fold after the store's foldAfter() rows instead)
        if (($card['open'] ?? 'auto') !== 'auto') {
            $h .= '<button type="button" class="sib-pricing-toggle" aria-expanded="' . (($card['open'] ?? '') === 'false' ? 'false' : 'true') . '">' . esc_html__('Rates', 'sales-igniter-rentals-bookings-lite') . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"></path></svg></button>';
        }
        $h .= '</div>';
        $hasAddon = false;
        foreach ($card['rows'] as $r) {
            if (!empty($r['addon'])) {
                $hasAddon = true;
            }
        }
        if ($night) {
            $perHead = $hasAddon ? __('Per night / extra', 'sales-igniter-rentals-bookings-lite') : __('Per night', 'sales-igniter-rentals-bookings-lite');
        } else {
            $perHead = $hasAddon ? __('Per day / extra', 'sales-igniter-rentals-bookings-lite') : __('Per day', 'sales-igniter-rentals-bookings-lite');
        }
        // the third column (the per-day equivalent, "then $20 / extra day") only when a row has one
        // a product priced per guest: its prices are each person's, and an hourly figure of
        // a tour's price means nothing to anyone (W07)
        $person = ($card['from']['period'] ?? '') === 'person';
        $pers   = [];
        $hourly = 0;
        foreach ($card['rows'] as $i => $r) {
            $per = '';
            if (!empty($r['addon'])) {
                // "then $20 / extra day" -- the add-on period in the singular
                $addonPeriod = ($night && $r['addon']['period'] === 'd') ? 'n' : $r['addon']['period'];
                $addonUnit = (new self())->periodWord(1, $addonPeriod);
                $per = sprintf(/* translators: 1: add-on price, 2: add-on period */ __('then %1$s / extra %2$s', 'sales-igniter-rentals-bookings-lite'), wc_price($r['addon']['price']), ($r['addon']['number'] > 1 ? $r['addon']['number'] . ' ' : '') . $addonUnit);
            } elseif ($r['unit'] === 'hour') {
                $per = $r['number'] > 1 && !$person ? sprintf(/* translators: %s: price */ __('%s / hour', 'sales-igniter-rentals-bookings-lite'), wc_price(Money::settle($r['price'] / max(1, $r['number'])))) : '';
                $hourly += '' !== $per ? 1 : 0;
            } elseif ($r['days'] > 1) {
                $per = $night
                    ? sprintf(/* translators: %s: price */ __('%s / night', 'sales-igniter-rentals-bookings-lite'), wc_price(Money::settle($r['price'] / $r['days'])))
                    : sprintf(/* translators: %s: price */ __('%s / day', 'sales-igniter-rentals-bookings-lite'), wc_price(Money::settle($r['price'] / $r['days'])));
            }
            $pers[$i] = $per;
        }
        $showPer = '' !== implode('', $pers);
        if ($showPer && $hourly === count(array_filter($pers, 'strlen'))) {
            // every figure in the column is an hourly one ("$12 / hour" beside "2 hours"): it is
            // not a per-day column (W07)
            $perHead = __('Per hour', 'sales-igniter-rentals-bookings-lite');
        }
        $priceHead = $person ? __('Per person', 'sales-igniter-rentals-bookings-lite') : __('Price', 'sales-igniter-rentals-bookings-lite');
        // the fold: rows after the first foldAt (rates, then the fees) wait behind "Show all N prices";
        // the best-value rate always stays in view (as Shopify keeps the length the dates fall in)
        $extraRows = (!empty($card['extra_rows']) && is_array($card['extra_rows'])) ? $card['extra_rows'] : [];
        $rowCount  = count($card['rows']) + count($extraRows);
        $foldAt    = isset($card['fold_after']) ? max(0, (int) $card['fold_after']) : self::foldAfter();
        $bestLate  = 0;
        foreach (array_values($card['rows']) as $pos => $r) {
            if ($pos >= $foldAt && !empty($r['best'])) {
                $bestLate++;
            }
        }
        $folded    = $foldAt > 0 && $rowCount - $foldAt - $bestLate > 0;
        $tableId   = $folded ? wp_unique_id('sib-rates-') : '';
        $rowIndex  = 0;
        $h .= '<table class="sib-rates' . ($showPer ? '' : ' sib-rates--two') . ($folded ? ' sib-rates--folded' : '') . '"' . ($folded ? ' id="' . esc_attr($tableId) . '"' : '') . '><thead><tr><th>' . esc_html__('Period', 'sales-igniter-rentals-bookings-lite') . '</th><th>' . esc_html($priceHead) . '</th>' . ($showPer ? '<th>' . esc_html($perHead) . '</th>' : '') . '</tr></thead><tbody>';
        foreach ($card['rows'] as $i => $r) {
            $pos    = $rowIndex++;
            $rowCls = trim((!empty($r['best']) ? 'best' : '') . ($folded && $pos >= $foldAt && empty($r['best']) ? ' sib-more' : ''));
            $h .= '<tr' . ('' !== $rowCls ? ' class="' . esc_attr($rowCls) . '"' : '') . '><td>' . esc_html($r['label']) . '</td><td>' . wc_price($r['price']) . '</td>' . ($showPer ? '<td class="per">' . wp_kses_post($pers[$i]) . '</td>' : '') . '</tr>';
        }
        // fees on top of the rates (the add-on's extra guest, pet, child price): label | price | how it is charged
        if ($extraRows) {
            foreach ($extraRows as $r) {
                $price = (isset($r['price']) && null !== $r['price'] && '' !== $r['price']) ? wc_price($r['price']) : '';
                // "per night" / "per stay" with the price: the third column is the rates' per-day figure
                $per   = (string) ($r['per'] ?? '');
                $pos = $rowIndex++;
                $h .= '<tr class="sib-rates-extra' . ($folded && $pos >= $foldAt ? ' sib-more' : '') . '"><td>' . esc_html((string) ($r['label'] ?? '')) . '</td><td>' . $price . ('' !== $per ? ' <span class="sib-rates-per">' . esc_html($per) . '</span>' : '') . '</td>' . ($showPer ? '<td class="per"></td>' : '') . '</tr>';
            }
        }
        $h .= '</tbody></table>';
        if ($folded) {
            /* translators: %d: how many prices the rates table lists (more than the store shows before the button) */
            $more = sprintf(_n('Show all %d price', 'Show all %d prices', $rowCount, 'sales-igniter-rentals-bookings-lite'), $rowCount);
            $less = __('Show fewer prices', 'sales-igniter-rentals-bookings-lite');
            $h .= '<button type="button" class="sib-rates-more" aria-expanded="false" aria-controls="' . esc_attr($tableId) . '" data-more="' . esc_attr($more) . '" data-less="' . esc_attr($less) . '">' . esc_html($more) . '</button>';
        }
        $h .= '</div>';
        return $h;
    }

}
