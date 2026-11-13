<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kit markup as this site can show it.
 *
 * A kit's page sections may use a shortcode that comes with another plugin. On
 * a site without it WordPress would print the shortcode as text, so a shortcode
 * block whose shortcode this site does not have is taken out, and so is what
 * held only it:
 *
 *  - a group or column left with nothing in it goes too;
 *  - a column that held such a shortcode goes, and anything else it held (a
 *    note under it, say) moves to the end of the column beside it, so the row
 *    keeps no empty column and loses no words;
 *  - a row of columns left with none goes.
 *
 * Nothing is changed when every shortcode is available, so where the plugin that
 * brings it is active the markup is imported exactly as the kit has it.
 *
 * No init(): InitLoader skips it.
 */
class Markup {

	/** Blocks that only hold other blocks: removed once they hold nothing. */
	const CONTAINERS = [ 'core/group', 'core/column', 'core/columns', 'core/buttons', 'core/row', 'core/stack' ];

	/**
	 * The markup without the shortcode blocks this site cannot run.
	 *
	 * @param string     $markup  block markup (tokens already resolved)
	 * @param array|null $removed receives the tags of the shortcodes taken out
	 * @return string
	 */
	public static function without_missing_shortcodes( $markup, &$removed = null ) {
		return self::without_shortcode_blocks( $markup, static function ( $html, $tag ) {
			return '' !== $tag && ! shortcode_exists( $tag );
		}, $removed );
	}

	/**
	 * The markup without the shortcodes that hold $needle: a shortcode block that holds it
	 * goes the way a missing shortcode's does (what held only it goes too, a column's other
	 * blocks move beside it), a shortcode elsewhere that holds it is taken out of the text,
	 * and any other $needle left is deleted. The importer marks a product token it could not
	 * resolve this way, so a page never keeps `[product_page id=""]`.
	 *
	 * @param string     $markup  block markup (tokens already resolved)
	 * @param string     $needle  the marker to look for
	 * @param array|null $removed receives the tags of the shortcodes taken out
	 * @return string
	 */
	public static function without_shortcodes_holding( $markup, $needle, &$removed = null ) {
		$removed = [];
		$markup  = (string) $markup;
		$needle  = (string) $needle;
		if ( '' === $needle || false === strpos( $markup, $needle ) ) {
			return $markup;
		}
		$markup = self::without_shortcode_blocks( $markup, static function ( $html ) use ( $needle ) {
			return false !== strpos( (string) $html, $needle );
		}, $removed );
		// a shortcode outside a shortcode block (in a paragraph, say), then what is left of the marker
		$markup = (string) preg_replace_callback( '/\[([A-Za-z0-9_-]+)[^\[\]]*' . preg_quote( $needle, '/' ) . '[^\[\]]*\]/', static function ( $m ) use ( &$removed ) {
			$removed[] = $m[1];
			return '';
		}, $markup );
		return str_replace( $needle, '', $markup );
	}

	/**
	 * The markup without the shortcode blocks $drop picks.
	 *
	 * @param string     $markup
	 * @param callable   $drop    ( string $block_html, string $shortcode_tag ): bool
	 * @param mixed      $removed receives the tags of the shortcodes taken out
	 * @param-out array  $removed
	 * @return string
	 */
	private static function without_shortcode_blocks( $markup, callable $drop, &$removed ) {
		$removed = [];
		$markup  = (string) $markup;
		if ( false === strpos( $markup, '<!-- wp:shortcode' ) || ! function_exists( 'parse_blocks' ) ) {
			return $markup;
		}
		$out = [];
		foreach ( parse_blocks( $markup ) as $block ) {
			$res = self::walk( $block, $removed, $drop );
			if ( null !== $res[0] ) {
				$out[] = $res[0];
			}
		}
		if ( ! $removed ) {
			return $markup;
		}
		return serialize_blocks( self::tidy( $out ) );
	}

	/**
	 * A pattern title or description without the words for what was taken out
	 * ("Car hire: hero with search" becomes "Car hire: hero").
	 *
	 * @param string   $text
	 * @param string[] $removed shortcode tags taken out of the pattern
	 */
	public static function describe_without( $text, array $removed ) {
		$text = (string) $text;
		foreach ( array_unique( $removed ) as $tag ) {
			if ( false === strpos( (string) $tag, 'search' ) ) {
				continue;
			}
			$text = (string) preg_replace( '/,?\s+(?:and|with)\s+(?:the\s+)?(?:booking\s+)?search(?:\s+(?:form|widget))?(?:\s+in\s+a\s+card)?\b/i', '', $text );
		}
		return trim( $text );
	}

	/** The shortcode tag a shortcode block starts with, '' when it has none. */
	public static function shortcode_tag( $html ) {
		return preg_match( '/\[\s*([A-Za-z0-9_-]+)/', (string) $html, $m ) ? $m[1] : '';
	}

	/**
	 * @param array    $block   a parsed block
	 * @param array    $removed tags of the shortcodes taken out
	 * @param callable $drop    whether a shortcode block goes ( string $html, string $tag ): bool
	 * @return array{0:array|null,1:bool} the block (null: removed) and whether a shortcode was taken out of it
	 */
	private static function walk( array $block, array &$removed, callable $drop ) {
		$name = (string) ( $block['blockName'] ?? '' );
		if ( 'core/shortcode' === $name ) {
			$html = (string) ( $block['innerHTML'] ?? '' );
			$tag  = self::shortcode_tag( $html );
			if ( $drop( $html, $tag ) ) {
				$removed[] = $tag;
				return [ null, true ];
			}
			return [ $block, false ];
		}
		if ( empty( $block['innerBlocks'] ) ) {
			return [ $block, false ];
		}

		$kids = [];
		$lost = [];
		foreach ( array_values( $block['innerBlocks'] ) as $i => $child ) {
			$res        = self::walk( $child, $removed, $drop );
			$kids[ $i ] = $res[0];
			$lost[ $i ] = $res[1];
		}
		if ( ! in_array( true, $lost, true ) ) {
			return [ $block, false ];
		}

		if ( 'core/columns' === $name ) {
			$kids = self::close_columns( $kids, $lost );
		}
		$block = self::rebuild( $block, $kids );
		if ( ! $block['innerBlocks'] && in_array( $name, self::CONTAINERS, true ) && '' === self::own_text( $block ) ) {
			return [ null, true ];
		}
		return [ $block, true ];
	}

	/**
	 * A column that lost a shortcode goes; what else it held joins the column
	 * before it (or after it, for the first). The only column of a row stays.
	 *
	 * @param array<int,array|null> $cols
	 * @param array<int,bool>       $lost
	 * @return array<int,array|null>
	 */
	private static function close_columns( array $cols, array $lost ) {
		foreach ( $cols as $i => $col ) {
			if ( empty( $lost[ $i ] ) || null === $col ) {
				continue;
			}
			$target = null;
			for ( $j = $i - 1; $j >= 0; $j-- ) {
				if ( null !== $cols[ $j ] && empty( $lost[ $j ] ) ) {
					$target = $j;
					break;
				}
			}
			if ( null === $target ) {
				for ( $j = $i + 1, $n = count( $cols ); $j < $n; $j++ ) {
					if ( null !== $cols[ $j ] && empty( $lost[ $j ] ) ) {
						$target = $j;
						break;
					}
				}
			}
			if ( null === $target ) {
				continue; // the only column: keep what it still holds
			}
			if ( ! empty( $col['innerBlocks'] ) ) {
				$cols[ $target ] = self::append( $cols[ $target ], $col['innerBlocks'] );
			}
			$cols[ $i ] = null;
		}
		return $cols;
	}

	/** The block with its inner blocks replaced (null = gone), innerContent kept in step. */
	private static function rebuild( array $block, array $kids ) {
		$content = [];
		$inner   = [];
		$n       = 0;
		foreach ( (array) $block['innerContent'] as $piece ) {
			if ( null !== $piece ) {
				$content[] = $piece;
				continue;
			}
			$kid = $kids[ $n ] ?? null;
			++$n;
			if ( null === $kid ) {
				continue;
			}
			$content[] = null;
			$inner[]   = $kid;
		}
		$block['innerBlocks']  = $inner;
		$block['innerContent'] = $content;
		return $block;
	}

	/** Blocks added at the end of a container, before its closing tag. */
	private static function append( array $block, array $blocks ) {
		$content = (array) $block['innerContent'];
		$closing = [];
		if ( $content && null !== end( $content ) ) {
			$closing[] = array_pop( $content );
		}
		foreach ( $blocks as $b ) {
			$content[]              = "\n\n";
			$content[]              = null;
			$block['innerBlocks'][] = $b;
		}
		$block['innerContent'] = array_merge( $content, $closing );
		return $block;
	}

	/** The visible text a container block has of its own (not in its inner blocks). */
	private static function own_text( array $block ) {
		$html = implode( '', array_filter( (array) $block['innerContent'], 'is_string' ) );
		return trim( html_entity_decode( wp_strip_all_tags( $html ) ) );
	}

	/** No run of blank freeform blocks left where a block was taken out at the top level. */
	private static function tidy( array $blocks ) {
		$out   = [];
		$blank = false;
		foreach ( $blocks as $b ) {
			$is_blank = null === ( $b['blockName'] ?? null ) && '' === trim( (string) ( $b['innerHTML'] ?? '' ) );
			if ( $is_blank && ( $blank || ! $out ) ) {
				continue;
			}
			$out[] = $b;
			$blank = $is_blank;
		}
		while ( $out ) {
			$last = end( $out );
			if ( null === ( $last['blockName'] ?? null ) && '' === trim( (string) ( $last['innerHTML'] ?? '' ) ) ) {
				array_pop( $out );
				continue;
			}
			break;
		}
		return $out;
	}
}
