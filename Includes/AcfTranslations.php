<?php

namespace Sibooking\Includes;

/**
 * Translates the texts of the field groups served from Model/ACF/group_*.json.
 *
 * The settings pages and the product "Rentals & Bookings" box are ACF / SCF field
 * groups loaded straight from JSON, so their labels, instructions, placeholders,
 * button labels and choice labels never pass through a gettext call and would stay
 * English whatever the site language. This class runs them through
 * __( $text, 'sales-igniter-rentals-bookings-lite' ) as ACF loads each field
 * (`acf/load_field`) and each
 * group (`acf/load_field_group`), for the plugin's own field keys only. Keys,
 * names, values and defaults are never touched.
 *
 * `wp i18n make-pot` cannot see those strings either, so tools/acf-strings.php
 * writes Languages/acf-strings.php -- a stub of
 * `__( "...", 'sales-igniter-rentals-bookings-lite' );`
 * lines generated from the JSON by stub() -- and AcfTranslationsTest fails when
 * the stub is out of date. Run the tool, then make-pot, whenever a group changes.
 *
 * The field-group editor (SCF > Field Groups) gets the source text: a translated
 * label shown there would be saved back into the group.
 */
class AcfTranslations {

	const DOMAIN = 'sales-igniter-rentals-bookings-lite';

	/** Field properties a person reads; choices are handled separately. */
	const PROPS = [ 'label', 'instructions', 'placeholder', 'message', 'button_label', 'prepend', 'append', 'ui_on_text', 'ui_off_text' ];

	/** @var array<string,true>|null field and group keys of the shipped groups */
	private static $keys = null;

	public function init() {
		add_filter( 'acf/load_field', [ $this, 'translate_field' ], 20 );
		add_filter( 'acf/load_field_group', [ $this, 'translate_group' ], 20 );
	}

	public static function json_dir() {
		return SIBOOKING_PLUGIN_ROOT . 'Model/ACF';
	}

	/** @return string[] the shipped group files, sorted */
	public static function json_files( $dir = null ) {
		$files = glob( ( $dir ?: self::json_dir() ) . '/group_*.json' );
		return $files ? $files : [];
	}

	/** @return array<string,true> every field key and group key in the shipped JSON */
	public static function keys() {
		if ( null === self::$keys ) {
			self::$keys = [];
			foreach ( self::json_files() as $file ) {
				$group = json_decode( (string) file_get_contents( $file ), true );
				if ( ! is_array( $group ) ) {
					continue;
				}
				if ( ! empty( $group['key'] ) ) {
					self::$keys[ $group['key'] ] = true;
				}
				self::collect_keys( isset( $group['fields'] ) && is_array( $group['fields'] ) ? $group['fields'] : [] );
			}
		}
		return self::$keys;
	}

	private static function collect_keys( array $fields ) {
		foreach ( $fields as $field ) {
			if ( ! empty( $field['key'] ) ) {
				self::$keys[ $field['key'] ] = true;
			}
			if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				self::collect_keys( $field['sub_fields'] );
			}
		}
	}

	public static function owns( $key ) {
		return is_string( $key ) && isset( self::keys()[ $key ] );
	}

	/** True in the field-group editor, where the source text must stay as it is. */
	private function editing_field_groups() {
		if ( ! is_admin() ) {
			return false;
		}
		if ( function_exists( 'acf_is_screen' ) && acf_is_screen( [ 'acf-field-group', 'edit-acf-field-group' ] ) ) {
			return true;
		}
		global $pagenow;
		// Read-only screen detection: ACF's field-group editor must show the untranslated texts; nothing is saved.
		if ( 'post.php' === $pagenow && isset( $_GET['post'] ) && 'acf-field-group' === get_post_type( absint( $_GET['post'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection: is this the field-group editor? Nothing is changed
			return true;
		}
		return false;
	}

	/** `acf/load_field` */
	public function translate_field( $field ) {
		if ( ! is_array( $field ) || empty( $field['key'] ) || ! self::owns( $field['key'] ) || $this->editing_field_groups() ) {
			return $field;
		}
		return self::translate( $field );
	}

	/** `acf/load_field_group`: the metabox / settings page title. */
	public function translate_group( $group ) {
		if ( ! is_array( $group ) || empty( $group['key'] ) || ! self::owns( $group['key'] ) || $this->editing_field_groups() ) {
			return $group;
		}
		if ( ! empty( $group['title'] ) && is_string( $group['title'] ) ) {
			$group['title'] = self::lookup( $group['title'] );
		}
		return $group;
	}

	/**
	 * The translation of one JSON field text, from the plugin's loaded domain.
	 *
	 * These texts come out of Model/ACF/*.json, not out of a gettext call, so the
	 * translatable string cannot be a literal here. Every one of them is listed as a
	 * literal in Languages/acf-strings.php (generated from the JSON by
	 * tools/acf-strings.php, checked by AcfTranslationsTest), which is what the
	 * translation tools read; this only asks the loaded catalogue for the entry
	 * that file put there. get_translations_for_domain() loads the domain
	 * just in time exactly as __() would.
	 *
	 * @param string $text the source text as the JSON has it
	 * @return string
	 */
	private static function lookup( $text ) {
		return get_translations_for_domain( self::DOMAIN )->translate( $text );
	}

	/** The translated copy of one field array (sub fields come through acf/load_field on their own). */
	public static function translate( array $field ) {
		foreach ( self::PROPS as $prop ) {
			if ( isset( $field[ $prop ] ) && is_string( $field[ $prop ] ) && '' !== trim( $field[ $prop ] ) ) {
				$field[ $prop ] = self::lookup( $field[ $prop ] );
			}
		}
		if ( isset( $field['choices'] ) && is_array( $field['choices'] ) ) {
			foreach ( $field['choices'] as $value => $label ) {
				if ( is_string( $label ) && '' !== trim( $label ) ) {
					$field['choices'][ $value ] = self::lookup( $label );
				}
			}
		}
		return $field;
	}

	/* ------------------------------------------------------------------ the stub */

	/**
	 * Every translatable string in the shipped JSON: group titles and, per field,
	 * PROPS and choice labels, sub fields included. Unique, in file order. Pure
	 * PHP -- tools/acf-strings.php calls it without WordPress.
	 *
	 * @return string[]
	 */
	public static function strings( $dir = null ) {
		$out = [];
		foreach ( self::json_files( $dir ) as $file ) {
			$group = json_decode( (string) file_get_contents( $file ), true );
			if ( ! is_array( $group ) ) {
				continue;
			}
			if ( ! empty( $group['title'] ) && is_string( $group['title'] ) ) {
				$out[ $group['title'] ] = true;
			}
			self::collect_strings( isset( $group['fields'] ) && is_array( $group['fields'] ) ? $group['fields'] : [], $out );
		}
		return array_keys( $out );
	}

	private static function collect_strings( array $fields, array &$out ) {
		foreach ( $fields as $field ) {
			foreach ( self::PROPS as $prop ) {
				if ( isset( $field[ $prop ] ) && is_string( $field[ $prop ] ) && '' !== trim( $field[ $prop ] ) ) {
					$out[ $field[ $prop ] ] = true;
				}
			}
			if ( isset( $field['choices'] ) && is_array( $field['choices'] ) ) {
				foreach ( $field['choices'] as $label ) {
					if ( is_string( $label ) && '' !== trim( $label ) ) {
						$out[ $label ] = true;
					}
				}
			}
			if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				self::collect_strings( $field['sub_fields'], $out );
			}
		}
	}

	/**
	 * A double-quoted PHP string literal for $s. Control characters are written as
	 * escapes (\r, \n, \t) so a line break inside a label survives the file: git's
	 * text=auto would otherwise turn a literal CRLF into LF and the msgid would no
	 * longer match what the JSON carries. The gettext scanner make-pot uses decodes
	 * these escapes.
	 */
	public static function php_string( $s ) {
		return '"' . strtr( $s, [ '\\' => '\\\\', '"' => '\\"', '$' => '\\$', "\r" => '\\r', "\n" => '\\n', "\t" => '\\t' ] ) . '"';
	}

	/** The contents of Languages/acf-strings.php. */
	public static function stub( $dir = null ) {
		$lines   = [];
		$lines[] = '<?php';
		$lines[] = '/**';
		$lines[] = ' * Generated by tools/acf-strings.php from Model/ACF/group_*.json -- do not edit.';
		$lines[] = ' *';
		$lines[] = ' * The field-group texts ACF serves from those JSON files (labels, instructions,';
		$lines[] = ' * placeholders, button and choice labels) never pass through a gettext call, so';
		$lines[] = ' * `wp i18n make-pot` would not see them. Includes\\AcfTranslations translates them';
		$lines[] = ' * at load time with __( $text, \'' . self::DOMAIN . '\' ); this file exists only so';
		$lines[] = ' * the strings land in Languages/' . self::DOMAIN . '.pot. AcfTranslationsTest fails';
		$lines[] = ' * when it is out of date: run `php tools/acf-strings.php`, then make-pot.';
		$lines[] = ' *';
		$lines[] = ' * @package Sibookinglite';
		$lines[] = ' */';
		$lines[] = '';
		$lines[] = '// phpcs:ignoreFile';
		$lines[] = 'if ( ! defined( \'ABSPATH\' ) ) {';
		$lines[] = '	exit;';
		$lines[] = '}';
		$lines[] = 'return; // reference only, never executed';
		$lines[] = '';
		foreach ( self::strings( $dir ) as $s ) {
			$lines[] = '__( ' . self::php_string( $s ) . ', \'' . self::DOMAIN . '\' );';
		}
		return implode( "\n", $lines ) . "\n";
	}
}
