<?php

namespace Sibooking\Vendor\SalesIgniter\TextOverrides;

/**
 * A small .pot reader: msgctxt, msgid, msgid_plural, "#:" references and "#." notes. Pure PHP.
 */
class Pot {

	/**
	 * @return array<int, array{text: string, plural: string, ctx: string, note: string, refs: string[]}>
	 */
	public static function parse( $contents ) {
		$entries = [];
		$cur     = self::blank();
		$field   = null;
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $contents ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				self::push( $entries, $cur );
				$cur   = self::blank();
				$field = null;
				continue;
			}
			if ( 0 === strpos( $line, '#:' ) ) {
				foreach ( preg_split( '/\s+/', trim( substr( $line, 2 ) ) ) as $ref ) {
					if ( '' !== $ref ) {
						$cur['refs'][] = preg_replace( '/:\d+$/', '', $ref );
					}
				}
				continue;
			}
			if ( 0 === strpos( $line, '#.' ) ) {
				$cur['note'] = trim( $cur['note'] . ' ' . trim( substr( $line, 2 ) ) );
				continue;
			}
			if ( '#' === $line[0] ) {
				continue;
			}
			if ( preg_match( '/^(msgctxt|msgid_plural|msgid|msgstr(?:\[\d+\])?)\s+(".*")$/', $line, $m ) ) {
				if ( 'msgctxt' === $m[1] && '' !== $cur['text'] ) {
					self::push( $entries, $cur );
					$cur = self::blank();
				}
				$field = $m[1];
				self::append( $cur, $field, $m[2] );
				continue;
			}
			if ( '"' === $line[0] && $field ) {
				self::append( $cur, $field, $line );
			}
		}
		self::push( $entries, $cur );
		return $entries;
	}

	private static function blank() {
		return [
			'text'   => '',
			'plural' => '',
			'ctx'    => '',
			'note'   => '',
			'refs'   => [],
			'_id'    => false,
		];
	}

	private static function append( array &$cur, $field, $quoted ) {
		$value = stripcslashes( substr( $quoted, 1, -1 ) );
		if ( 'msgctxt' === $field ) {
			$cur['ctx'] .= $value;
		} elseif ( 'msgid' === $field ) {
			$cur['text'] .= $value;
			$cur['_id']   = true;
		} elseif ( 'msgid_plural' === $field ) {
			$cur['plural'] .= $value;
		}
	}

	private static function push( array &$entries, array $cur ) {
		if ( ! $cur['_id'] || '' === $cur['text'] ) {
			return; // the header (empty msgid) or a comment block
		}
		unset( $cur['_id'] );
		$cur['refs'] = array_values( array_unique( $cur['refs'] ) );
		$entries[]   = $cur;
	}
}
