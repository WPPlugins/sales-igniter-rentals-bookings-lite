<?php

namespace Sibooking\Model;

/**
 * The plugin's settings, read without the custom-fields plugin on the request path
 * (review finding BOOT-04).
 *
 * Every setting is an ACF / Secure Custom Fields field, and every read used to be
 * get_field(): with SCF deactivated, mid-update or broken, no rental feature could run.
 * Config::field() / Config::option() are the reads the rest of the plugin uses instead.
 *
 * Stage 1 (now): while get_field() exists they ask it, so nothing reads differently on
 * a site with SCF; without it they read ACF's storage format directly (raw()):
 * - a field is found through its reference meta `_<name>` (`_options_<name>` for a
 *   setting); without one, get_field() answers the raw meta (null when there is none),
 *   and so does raw() -- which is why a product nobody saved reads null, not the default;
 * - a group reads `<name>_<sub>`, a repeater its row count `<name>` and `<name>_<i>_<sub>`;
 * - a null value takes the field's default_value, as acf_get_value() does;
 * - values are formatted like ACF's own format_value(): true_false as bool, an empty
 *   repeater as false, date / time pickers in their return_format, ids as ints.
 * The definitions come from this plugin's Model/ACF/*.json, plus any group an add-on
 * hands in on `sibooking_config_field_groups` (a field there whose `parent` is a field key is a
 * column that add-on adds to that repeater, addSubField()). ConfigTest compares raw() with get_field()
 * for every field of the product group, fresh and saved, and for the stored settings.
 *
 * Stage 2 (once ConfigTest has held for a release): raw() always, SCF only as the
 * editor, and `secure-custom-fields` dropped from Requires Plugins (Q4).
 * ConfigSourceGuardTest counts the get_field() calls left outside Admin/ and this class,
 * on a list that only shrinks.
 *
 * No init(): InitLoader skips it.
 */
final class Config {

    /** @var array{post: array<string, array>, option: array<string, array>}|null field name => definition, per kind of group */
    private static $defs = null;

    /** @var array<string, array> field key => definition */
    private static $byKey = [];

    /** @var bool whether this request loaded the settings' options in one query (prime()) */
    private static $primed = false;

    /** @var array<string, true>|null the setting rows prime() found stored (storedSettings()); null when it could not tell */
    private static $stored = null;

    /** @var array<string, string> "<post id>:<name>" => 'store' | 'nothing': how get_field() answered last (remember()) */
    private static $seen = [];

    /** @var array<string, true> the field names in $seen, for the write hooks */
    private static $seenNames = [];

    /** @var bool whether the write hooks that forget $seen are on */
    private static $watching = false;

    /**
     * A product (or post) field.
     *
     * @param string   $name
     * @param int|null $postId
     * @return mixed what get_field() returns
     */
    public static function field( $name, $postId = null ) {
        if ( function_exists( 'get_field' ) ) {
            $known = self::answered( $name, $postId );
            if ( $known ) {
                return $known[0];
            }
            $value = get_field( $name, $postId );
            self::remember( $name, $postId, $value );
            return $value;
        }
        return self::raw( $name, $postId );
    }

    /**
     * A setting (Rentals > Settings).
     *
     * @param string $name
     * @return mixed what get_field( $name, 'option' ) returns
     */
    public static function option( $name ) {
        self::prime();
        if ( function_exists( 'get_field' ) ) {
            $known = self::answered( $name, 'option' );
            if ( $known ) {
                return $known[0];
            }
            $value = get_field( $name, 'option' );
            self::remember( $name, 'option', $value );
            return $value;
        }
        return self::raw( $name, 'option' );
    }

    /**
     * get_field()'s answer when it would only repeat itself, without the lookup it starts with
     * on every call (speed audit 2026-11-12: a daily tour's page asked ~7,500 times for the same
     * few dozen fields while pricing ~730 departures, and the lookups were the biggest single
     * cost of the page). Two answers repeat until something changes:
     *
     * - 'store': get_field() found the field by its name and answered the formatted value it
     *   keeps in its own per-request 'values' store ("<post id>:<name>:formatted"); while that
     *   entry exists, acf_format_value() answers with it before formatting anything, so later
     *   calls answer it too. Whatever empties the store (acf_update_value(), acf_delete_value(),
     *   acf_flush_value_cache(), acf_get_store( 'values' )->reset()) sends this back to
     *   get_field(). Only Config's own get_field() call proves the name finds the field: a read
     *   by field key leaves a formatted entry too, while get_field() by name, without the
     *   field's reference row, answers the raw value.
     * - 'nothing': get_field() answered null. The store holds values with isset(), so a null
     *   was looked up and read again on every call (the legacy-pricing switch alone 3,661
     *   times on that page), yet only a write can change it; it is never used while the store
     *   holds a value under that name (a read by key leaves the field's default there, which
     *   get_field() then answers).
     *
     * Both are forgotten when a meta row or option named after the field or its reference is
     * written, for any post, term, user or the settings (remember()), on Config::reset() and on
     * switching sites. A plugin that answers 'acf/pre_format_value' keeps every call on
     * get_field(). The post id goes through acf_get_valid_post_id(), as get_field()'s does (the
     * options page's language suffix, a preview's revision).
     *
     * @param string          $name
     * @param int|string|null $postId
     * @return array|null [ the answer ] when get_field() would repeat it, else null
     */
    private static function answered( $name, $postId ) {
        if ( ! self::$seen || ! is_string( $name ) || ! isset( self::$seenNames[ $name ] ) || has_filter( 'acf/pre_format_value' ) ) {
            return null;
        }
        $key = self::storeKey( $name, $postId );
        if ( null === $key || ! isset( self::$seen[ $key ] ) ) {
            return null;
        }
        $store = acf_get_store( 'values' );
        if ( 'store' === self::$seen[ $key ] ) {
            return $store && $store->has( $key . ':formatted' ) ? [ $store->get( $key . ':formatted' ) ] : null;
        }
        return $store && ! $store->has( $key ) ? [ null ] : null;
    }

    /** "<post id>:<name>" as get_field() keys its store, or null when it cannot be worked out */
    private static function storeKey( $name, $postId ) {
        if ( ! function_exists( 'acf_get_valid_post_id' ) || ! function_exists( 'acf_get_store' ) ) {
            return null;
        }
        $id = acf_get_valid_post_id( $postId );
        return is_scalar( $id ) && '' !== (string) $id ? (string) $id . ':' . $name : null;
    }

    /**
     * After Config's own get_field() call: note whether the answer can be repeated (answered()).
     * get_field() reads the meta row (or option) named after the field and the field's reference
     * `_<name>`; a write to either forgets every note (writes are rare on the request paths that
     * read thousands of times). A direct database write that skips WordPress's meta and option
     * functions is seen neither here nor by get_field(), whose reads come from WordPress's caches.
     */
    private static function remember( $name, $postId, $value ) {
        if ( ! is_string( $name ) || '' === $name || has_filter( 'acf/pre_format_value' ) ) {
            return;
        }
        $key = self::storeKey( $name, $postId );
        if ( null === $key ) {
            return;
        }
        $store = acf_get_store( 'values' );
        if ( ! $store ) {
            return;
        }
        if ( null === $value ) {
            $how = 'nothing';
        } elseif ( $store->has( $key . ':formatted' ) && $store->get( $key . ':formatted' ) === $value ) {
            $how = 'store';
        } else {
            return;
        }
        if ( ! self::$watching ) {
            self::$watching = true;
            foreach ( [ 'post', 'term', 'user', 'comment' ] as $type ) {
                foreach ( [ 'added', 'updated', 'deleted' ] as $verb ) {
                    add_action( "{$verb}_{$type}_meta", [ self::class, 'metaWritten' ], 10, 3 );
                }
            }
            foreach ( [ 'added_option', 'updated_option', 'deleted_option' ] as $hook ) {
                add_action( $hook, [ self::class, 'optionWritten' ], 10, 1 );
            }
            add_action( 'switch_blog', [ self::class, 'forget' ], 10, 0 );
        }
        self::$seen[ $key ]       = $how;
        self::$seenNames[ $name ] = true;
    }

    /**
     * `{added,updated,deleted}_{type}_meta`: a row named after a remembered field, or its
     * reference, was written.
     *
     * @internal hooked by remember()
     */
    public static function metaWritten( $metaIds, $objectId, $metaKey ) {
        if ( self::$seen && is_string( $metaKey ) && isset( self::$seenNames[ ltrim( $metaKey, '_' ) ] ) ) {
            self::forget();
        }
    }

    /**
     * `{added,updated,deleted}_option`: a setting is stored as `options_<name>` and its
     * reference as `_options_<name>` (an options page in another language adds its own part
     * before the name), so any option ending in `_<name>` counts.
     *
     * @internal hooked by remember()
     */
    public static function optionWritten( $option ) {
        if ( ! self::$seen || ! is_string( $option ) ) {
            return;
        }
        foreach ( self::$seenNames as $name => $_ ) {
            $tail = '_' . $name;
            if ( substr( $option, -strlen( $tail ) ) === $tail ) {
                self::forget();
                return;
            }
        }
    }

    /** @internal forgets every answer remember() noted */
    public static function forget() {
        self::$seen      = [];
        self::$seenNames = [];
    }

    /**
     * Whether a product follows the store's setting behind one of its "Use the store's ..."
     * switches (`sibooking_use_default_*`, `use_default_store_closed_days__holidays`): yes
     * unless the switch was saved off. A product whose switch was never saved -- made by a
     * script, an import, the REST API or Theme Import / Export -- follows the store, as its
     * editor shows it (the switches default to on). Only an explicit off means the product's
     * own values (W-03: such products ignored the store's calendar limits). No product (a
     * catalogue-wide question) is the store's.
     *
     * @param string   $name   the switch's field name
     * @param int|null $postId the product whose fields hold the switch
     * @return bool
     */
    public static function useDefault( $name, $postId ) {
        if ( ! $postId ) {
            return true;
        }
        $value = self::field( $name, $postId );
        return null === $value || '' === $value || (bool) $value;
    }

    /**
     * PERF-06: the first setting read of a request loads every Rentals > Settings value and
     * its ACF field reference (`options_<name>`, `_options_<name>`, a group's sub fields) in
     * one query. ACF stores settings as options that are not autoloaded, so without an
     * object cache each first read was a query of its own -- dozens on a product page.
     * The values stay in WordPress's own option cache (update_option() keeps it current),
     * and get_field() still answers, filters included: only the queries change.
     *
     * Since 1.0.27 that one query loads every stored setting row, `options_sibooking_*` and
     * `_options_sibooking_*` (storedSettings()), not only the ones this plugin's JSON names:
     * the settings an add-on registers in code, the Calendar Styler's and the repeater rows
     * were still a query or two each (some forty on the calendar refresh of a store with the
     * add-on). The bootstrap calls it before the services start, so the reads made while they
     * boot are answered too. With a persistent object cache WordPress already keeps every
     * option it has read, so only the named ones are primed, as before.
     *
     * @internal the bootstrap calls it at plugins_loaded; everything else reads through option()
     */
    public static function prime() {
        if ( self::$primed ) {
            return;
        }
        self::$primed = true;
        if ( ! function_exists( 'wp_prime_option_caches' ) ) {
            return;
        }
        // the definitions loaded so far, or this plugin's own JSON: priming must not freeze the
        // definitions before an add-on hands in its groups (sibooking_config_field_groups)
        $fields = [];
        if ( null !== self::$defs ) {
            $fields = self::$defs['option'];
        } else {
            foreach ( (array) glob( SIBOOKING_PLUGIN_ROOT . 'Model/ACF/*.json' ) as $file ) {
                $group = wp_json_file_decode( $file, [ 'associative' => true ] );
                if ( is_array( $group ) && false !== strpos( wp_json_encode( $group['location'] ?? [] ), 'options_page' ) ) {
                    foreach ( (array) ( $group['fields'] ?? [] ) as $f ) {
                        if ( ! empty( $f['name'] ) ) {
                            $fields[ $f['name'] ] = $f;
                        }
                    }
                }
            }
        }
        $names = [];
        foreach ( $fields as $name => $def ) {
            self::optionNames( (array) $def, (string) $name, $names );
        }
        $names = array_keys( $names );
        if ( ! wp_using_ext_object_cache() ) {
            $names = self::storedSettings( $names );
        }
        if ( $names ) {
            wp_prime_option_caches( $names );
        }
        // the settings registered in code (the add-ons' settings tabs, the Calendar Styler) exist
        // once the custom-fields plugin has run acf/init
        if ( ! did_action( 'acf/init' ) || doing_action( 'acf/init' ) ) {
            add_action( 'acf/init', [ self::class, 'primeRegistered' ], PHP_INT_MAX, 0 );
        } else {
            self::primeRegistered();
        }
    }

    /**
     * The settings of every field group registered in code for an options page (an add-on's
     * settings tab, the Calendar Styler's), after acf/init: most of them were never saved on a
     * shop that has not opened that tab, and get_field() read each of them and its reference
     * row with a query of its own (some twenty on a product page with the add-ons). prime()'s
     * one query already read every stored `options_sibooking_*` row, so the names it did not
     * find are noted as missing and cost nothing. A name written since then (default values
     * saved on acf/init) is in the option cache and is left as it is. With a persistent object
     * cache, wp_prime_option_caches() loads them, once, as prime() does.
     *
     * @internal hooked by prime() on acf/init, last
     */
    public static function primeRegistered() {
        if ( ! function_exists( 'acf_get_local_field_groups' ) || ! function_exists( 'acf_get_local_fields' ) || ! function_exists( 'wp_prime_option_caches' ) ) {
            return;
        }
        $names = self::registeredSettingNames();
        if ( ! $names ) {
            return;
        }
        if ( null === self::$stored || wp_using_ext_object_cache() ) {
            wp_prime_option_caches( $names );
            return;
        }
        $autoloaded = wp_load_alloptions();
        $cached     = wp_cache_get_multiple( $names, 'options' );
        $missing    = wp_cache_get( 'notoptions', 'options' );
        $missing    = is_array( $missing ) ? $missing : [];
        $noted      = false;
        foreach ( $names as $name ) {
            if ( isset( self::$stored[ $name ] ) || isset( $missing[ $name ] ) || isset( $autoloaded[ $name ] ) || false !== ( $cached[ $name ] ?? false ) ) {
                continue;
            }
            $missing[ $name ] = true;
            $noted            = true;
        }
        if ( $noted ) {
            wp_cache_set( 'notoptions', $missing, 'options' );
        }
    }

    /**
     * The option rows (`options_<name>`, `_options_<name>`, a group's sub fields) of every field in
     * a field group registered in code for an options page, under this plugin's prefix. A
     * repeater's rows are left out: its row count (`options_<name>`) says whether there are any.
     *
     * @return string[]
     */
    private static function registeredSettingNames() {
        $groups = [];
        foreach ( (array) acf_get_local_field_groups() as $group ) {
            foreach ( (array) ( $group['location'] ?? [] ) as $all ) {
                foreach ( (array) $all as $rule ) {
                    if ( is_array( $rule ) && 'options_page' === ( $rule['param'] ?? '' ) && ! empty( $group['key'] ) ) {
                        $groups[ $group['key'] ] = true;
                        continue 3;
                    }
                }
            }
        }
        if ( ! $groups ) {
            return [];
        }
        // the local store keeps each field once, its sub fields as fields of their own under it
        $children = [];
        foreach ( (array) acf_get_local_fields() as $field ) {
            if ( is_array( $field ) && ! empty( $field['parent'] ) && ! empty( $field['name'] ) ) {
                $children[ $field['parent'] ][] = $field;
            }
        }
        $names = [];
        $walk  = static function ( $parent, $prefix ) use ( &$walk, &$names, $children ) {
            foreach ( $children[ $parent ] ?? [] as $field ) {
                $key = $prefix . $field['name'];
                if ( 0 !== strpos( 'options_' . $key, self::OPTION_PREFIX ) ) {
                    continue;
                }
                $names[ 'options_' . $key ]  = true;
                $names[ '_options_' . $key ] = true;
                if ( 'group' === ( $field['type'] ?? '' ) && ! empty( $field['key'] ) ) {
                    $walk( $field['key'], $key . '_' );
                }
            }
        };
        foreach ( $groups as $key => $_ ) {
            $walk( $key, '' );
        }
        return array_keys( $names );
    }

    /** The start of every setting's option row; its ACF field reference adds a leading `_`. */
    const OPTION_PREFIX = 'options_sibooking_';

    /**
     * prime(): every stored setting row, `options_sibooking_*` and `_options_sibooking_*`, in
     * one indexed query (a range on the option name), into WordPress's option cache, raw as
     * wp_prime_option_caches() keeps them (get_option() unserialises). A row already in the
     * cache or autoloaded is left as it is. A name asked for under that prefix that has no
     * row is noted as missing (`notoptions`), as wp_prime_option_caches() would after a
     * query of its own: the query just read every row the prefix has.
     *
     * @param string[] $names option names prime() wants loaded
     * @return string[] the ones this could not answer (outside the prefix, or the query failed)
     */
    private static function storedSettings( array $names ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::OPTION_PREFIX ) . '%', $wpdb->esc_like( '_' . self::OPTION_PREFIX ) . '%' ) );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
            return $names;
        }
        $autoloaded = wp_load_alloptions();
        $stored     = [];
        $values     = [];
        foreach ( $rows as $row ) {
            $stored[ $row->option_name ] = true;
            if ( ! isset( $autoloaded[ $row->option_name ] ) ) {
                $values[ $row->option_name ] = $row->option_value;
            }
        }
        if ( $values ) {
            wp_cache_add_multiple( $values, 'options' );
        }
        self::$stored = $stored;
        $missing = wp_cache_get( 'notoptions', 'options' );
        $missing = is_array( $missing ) ? $missing : [];
        $left    = [];
        $noted   = false;
        foreach ( $names as $name ) {
            if ( isset( $stored[ $name ] ) ) {
                continue;
            }
            if ( 0 !== strpos( $name, self::OPTION_PREFIX ) && 0 !== strpos( $name, '_' . self::OPTION_PREFIX ) ) {
                $left[] = $name;
            } elseif ( ! isset( $missing[ $name ] ) ) {
                $missing[ $name ] = true;
                $noted            = true;
            }
        }
        if ( $noted ) {
            wp_cache_set( 'notoptions', $missing, 'options' );
        }
        return $left;
    }

    /** @param array<string, true> $names option name => true, filled in */
    private static function optionNames( array $def, $key, array &$names ) {
        $names[ 'options_' . $key ]  = true;
        $names[ '_options_' . $key ] = true;
        if ( 'group' === ( $def['type'] ?? '' ) ) {
            foreach ( (array) ( $def['sub_fields'] ?? [] ) as $sub ) {
                if ( ! empty( $sub['name'] ) ) {
                    self::optionNames( $sub, $key . '_' . $sub['name'], $names );
                }
            }
        }
    }

    /**
     * The value from ACF's storage format, formatted like get_field(), without ACF.
     *
     * @param string          $name
     * @param int|string|null $postId a post id, or 'option' / 'options'
     * @return mixed
     */
    public static function raw( $name, $postId = null ) {
        $isOption = in_array( $postId, [ 'option', 'options' ], true );
        if ( ! $isOption && ! $postId ) {
            $postId = (int) get_the_ID();
        }
        if ( 0 === strpos( (string) $name, 'field_' ) ) {
            // by key, ACF finds the field whether or not a reference was ever stored
            $def = self::definitionByKey( $name );
            return $def ? self::format( $def, self::load( $def, $isOption, $postId, $def['name'] ) ) : null;
        }
        $ref = $isOption ? get_option( '_options_' . $name, null ) : self::stored( false, $postId, '_' . $name );
        $def = self::definition( $name, $isOption );
        if ( null === $ref || null === $def ) {
            // no reference: get_field() does not find the field and answers the raw value
            return self::stored( $isOption, $postId, $name );
        }
        return self::format( $def, self::load( $def, $isOption, $postId, $name ) );
    }

    /** @return mixed|null the stored value, null when there is none */
    private static function stored( $isOption, $postId, $key ) {
        if ( $isOption ) {
            $v = get_option( 'options_' . $key, null );
            return $v;
        }
        return metadata_exists( 'post', (int) $postId, $key ) ? get_post_meta( (int) $postId, $key, true ) : null;
    }

    /** The unformatted value of one field (a group's or repeater's value built from its sub fields). */
    private static function load( array $def, $isOption, $postId, $key ) {
        $type = $def['type'] ?? '';
        if ( 'group' === $type ) {
            $out = [];
            foreach ( (array) ( $def['sub_fields'] ?? [] ) as $sub ) {
                $out[ $sub['name'] ] = self::load( $sub, $isOption, $postId, $key . '_' . $sub['name'] );
            }
            return $out;
        }
        if ( 'repeater' === $type ) {
            $count = (int) self::stored( $isOption, $postId, $key );
            $rows  = [];
            for ( $i = 0; $i < $count; $i++ ) {
                $row = [];
                foreach ( (array) ( $def['sub_fields'] ?? [] ) as $sub ) {
                    $row[ $sub['name'] ] = self::load( $sub, $isOption, $postId, $key . '_' . $i . '_' . $sub['name'] );
                }
                $rows[] = $row;
            }
            return $rows;
        }
        $value = self::stored( $isOption, $postId, $key );
        if ( null === $value && array_key_exists( 'default_value', $def ) ) {
            $value = $def['default_value'];
        }
        return $value;
    }

    /** ACF's format_value() for the field types this plugin uses. */
    private static function format( array $def, $value ) {
        switch ( $def['type'] ?? '' ) {
            case 'true_false':
                return ! empty( $value );
            case 'group':
                $out = [];
                foreach ( (array) ( $def['sub_fields'] ?? [] ) as $sub ) {
                    $out[ $sub['name'] ] = self::format( $sub, $value[ $sub['name'] ] ?? null );
                }
                return $out;
            case 'repeater':
                if ( empty( $value ) || ! is_array( $value ) ) {
                    return false;
                }
                foreach ( $value as $i => $row ) {
                    foreach ( (array) ( $def['sub_fields'] ?? [] ) as $sub ) {
                        $value[ $i ][ $sub['name'] ] = self::format( $sub, $row[ $sub['name'] ] ?? null );
                    }
                }
                return $value;
            case 'date_picker':
                return self::date( $value, $def['return_format'] ?? 'd/m/Y', 'Ymd' );
            case 'date_time_picker':
                return self::date( $value, $def['return_format'] ?? 'd/m/Y g:i a', 'Y-m-d H:i:s' );
            case 'time_picker':
                return self::date( $value, $def['return_format'] ?? 'g:i a', 'H:i:s' );
            case 'post_object':
            case 'taxonomy':
                if ( '' === $value || null === $value || false === $value ) {
                    return $value;
                }
                $value = maybe_unserialize( $value );
                return is_array( $value ) ? array_map( 'intval', $value ) : ( is_numeric( $value ) ? (int) $value : $value );
            case 'select':
                return maybe_unserialize( $value );
            case 'checkbox':
                // ACF: an empty value (a group saved with nothing ticked is stored as '') is
                // an empty list, and a single stored choice is a list of one
                $value = maybe_unserialize( $value );
                if ( empty( $value ) && ! is_numeric( $value ) ) {
                    return [];
                }
                return is_array( $value ) ? $value : [ $value ];
            default:
                return $value;
        }
    }

    private static function date( $value, $format, $stored ) {
        if ( ! is_string( $value ) || '' === $value ) {
            return $value;
        }
        $d = \DateTime::createFromFormat( '!' . $stored, $value );
        if ( ! $d ) {
            $ts = strtotime( $value );
            return false === $ts ? $value : gmdate( $format, $ts );
        }
        return $d->format( $format );
    }

    /**
     * @param string $name
     * @param bool   $option a setting (the options-page groups) rather than a post field --
     *                       both have a `sibooking_fixed_rental_period`, with other keys
     * @return array|null the definition of a top-level field by name
     */
    public static function definition( $name, $option = false ) {
        self::load_definitions();
        $kind = $option ? 'option' : 'post';
        return isset( self::$defs[ $kind ][ $name ] ) ? self::$defs[ $kind ][ $name ] : null;
    }

    /** @return array|null the definition of a top-level field by key */
    public static function definitionByKey( $key ) {
        self::load_definitions();
        return isset( self::$byKey[ $key ] ) ? self::$byKey[ $key ] : null;
    }

    private static function load_definitions() {
        if ( null !== self::$defs ) {
            return;
        }
        self::$defs  = [ 'post' => [], 'option' => [] ];
        self::$byKey = [];
        $groups      = [];
        foreach ( (array) glob( SIBOOKING_PLUGIN_ROOT . 'Model/ACF/*.json' ) as $file ) {
            $groups[] = wp_json_file_decode( $file, [ 'associative' => true ] );
        }
        /**
         * Field groups (ACF's array shape: key, fields, location) an add-on registers in PHP
         * or its own JSON, so Config can read their settings without the custom-fields plugin.
         *
         * @since 1.0.9
         *
         * @param array[] $groups
         */
        $more = apply_filters( 'sibooking_config_field_groups', [] );
        if ( is_array( $more ) ) {
            $groups = array_merge( $groups, $more );
        }
        $subs = [];
        foreach ( $groups as $group ) {
            if ( ! is_array( $group ) ) {
                continue;
            }
            $kind = false !== strpos( wp_json_encode( $group['location'] ?? [] ), 'options_page' ) ? 'option' : 'post';
            foreach ( (array) ( $group['fields'] ?? [] ) as $f ) {
                if ( ! empty( $f['parent'] ) && 0 === strpos( (string) $f['parent'], 'field_' ) ) {
                    $subs[] = $f; // a column an add-on adds to one of these repeaters (below)
                    continue;
                }
                if ( ! empty( $f['key'] ) ) {
                    self::$byKey[ $f['key'] ] = $f;
                }
                if ( ! empty( $f['name'] ) && ! isset( self::$defs[ $kind ][ $f['name'] ] ) ) {
                    self::$defs[ $kind ][ $f['name'] ] = $f;
                }
            }
        }
        foreach ( $subs as $sub ) {
            self::addSubField( $sub );
        }
    }

    /**
     * A sub field an add-on registers into a repeater or group of these groups (`parent` =
     * that field's key, `_sib_after` = the key of the sub field it follows, the last place
     * without one), so raw() reads its column as get_field() does (since Lite 1.0.33; Regular's
     * "Charge for this day" on the closed-days rows). Top-level fields only.
     *
     * @param array $sub
     */
    private static function addSubField( array $sub ) {
        $parent = (string) $sub['parent'];
        if ( ! isset( self::$byKey[ $parent ] ) || empty( $sub['key'] ) || empty( $sub['name'] ) ) {
            return;
        }
        $def    = self::$byKey[ $parent ];
        $fields = [];
        $placed = false;
        foreach ( (array) ( $def['sub_fields'] ?? [] ) as $f ) {
            if ( ( $f['key'] ?? '' ) === $sub['key'] ) {
                return; // already there
            }
            $fields[] = $f;
            if ( ! $placed && isset( $sub['_sib_after'] ) && ( $f['key'] ?? '' ) === $sub['_sib_after'] ) {
                $fields[] = $sub;
                $placed   = true;
            }
        }
        if ( ! $placed ) {
            $fields[] = $sub;
        }
        $def['sub_fields']      = $fields;
        self::$byKey[ $parent ] = $def;
        foreach ( [ 'post', 'option' ] as $kind ) {
            if ( isset( self::$defs[ $kind ][ $def['name'] ] ) && ( self::$defs[ $kind ][ $def['name'] ]['key'] ?? '' ) === $parent ) {
                self::$defs[ $kind ][ $def['name'] ] = $def;
            }
        }
    }

    /** For tests. */
    public static function reset() {
        self::$defs   = null;
        self::$byKey  = [];
        self::$primed = false;
        self::$stored = null;
        self::forget();
    }
}
