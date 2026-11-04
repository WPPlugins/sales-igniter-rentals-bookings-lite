<?php

namespace Sibooking\Admin\Nav;

/**
 * The line icons of the Rentals navigation (24 px grid, drawn with a 1.5 px stroke in the
 * current text colour): every menu, group, entry and tab names one of these. A plugin that
 * registers into the navigation picks a name from this list; an unknown name draws the
 * plain "list" icon.
 *
 * No init(): a static helper.
 */
final class Icons {

    /** @var array<string, string>|null name => SVG path data */
    private static $paths = null;

    /** A circle as path data. */
    private static function c( $x, $y, $r ) {
        return sprintf( 'M%1$s %2$sa%3$s %3$s 0 1 0 %4$s 0a%3$s %3$s 0 1 0 %5$s 0', $x - $r, $y, $r, 2 * $r, -2 * $r );
    }

    /** A rounded rectangle as path data. */
    private static function r( $x, $y, $w, $h, $r ) {
        return sprintf(
            'M%1$s %2$sh%3$sa%4$s %4$s 0 0 1 %4$s %4$sv%5$sa%4$s %4$s 0 0 1 %6$s %4$sh%7$sa%4$s %4$s 0 0 1 %6$s %6$sv%8$sa%4$s %4$s 0 0 1 %4$s %6$sz',
            $x + $r, $y, $w - 2 * $r, $r, $h - 2 * $r, -$r, -( $w - 2 * $r ), -( $h - 2 * $r )
        );
    }

    /** @return array<string, string> every icon, name => path data */
    public static function all() {
        if ( null !== self::$paths ) {
            return self::$paths;
        }
        $c = [ __CLASS__, 'c' ];
        $r = [ __CLASS__, 'r' ];
        self::$paths = [
            'rentals'   => $r( 3, 4, 18, 17, 2 ) . 'M16 2v4M8 2v4M3 10h18M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01',
            'dashboard' => $r( 3, 3, 7, 9, 1 ) . $r( 14, 3, 7, 5, 1 ) . $r( 14, 12, 7, 9, 1 ) . $r( 3, 16, 7, 5, 1 ),
            'sun'       => $c( 12, 12, 4 ) . 'M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41',
            'coins'     => $c( 8, 8, 6 ) . 'M18.09 10.37A6 6 0 1 1 10.34 18M7 6h1v4M16.71 13.88l.7.71-2.82 2.82',
            'sliders'   => 'M21 4h-7M10 4H3M21 12h-9M8 12H3M21 20h-5M12 20H3M14 2v4M8 10v4M16 18v4',
            'bookings'  => $r( 8, 2, 8, 4, 1 ) . 'M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2M12 11h4M12 16h4M8 11h.01M8 16h.01',
            'calendar'  => $r( 3, 4, 18, 18, 2 ) . 'M16 2v4M8 2v4M3 10h18',
            'swap'      => 'M8 3 4 7l4 4M4 7h16M16 21l4-4-4-4M20 17H4',
            'stock'     => 'M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16zM3.3 7 12 12l8.7-5M12 22V12M16.5 9.4 7.55 4.24',
            'wallet'    => 'M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4',
            'chart'     => 'M3 3v18h18M18 17V9M13 17V5M8 17v-3',
            'toolbox'   => $r( 2, 7, 20, 14, 2 ) . 'M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2M2 13h20',
            'pin'       => 'M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z' . $c( 12, 10, 3 ),
            // a ruled ledger
            'ledger'    => $r( 4, 2, 16, 20, 2 ) . 'M8 2v20M11.5 7H16M11.5 11H16M11.5 15H16M13.5 19H16',
            'file'      => 'M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7ZM14 2v4a2 2 0 0 0 2 2h4M10 9H8M16 13H8M16 17H8',
            'idcard'    => $r( 3, 4, 18, 16, 2 ) . $c( 9, 10, 2 ) . 'M15 8h2M15 12h2M6 16c.5-1.5 1.7-2 3-2s2.5.5 3 2',
            'bell'      => 'M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9M10.3 21a1.94 1.94 0 0 0 3.4 0',
            'flag'      => 'M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1zM4 22v-7',
            'clock'     => $c( 12, 12, 10 ) . 'M12 6v6l4 2',
            'users'     => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75' . $c( 9, 7, 4 ),
            'out'       => 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9',
            'in'        => 'M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3',
            'list'      => 'M3 17l2 2 4-4M3 7l2 2 4-4M13 6h8M13 12h8M13 18h8',
            'history'   => 'M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8M3 3v5h5M12 7v5l4 2',
            'truck'     => 'M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2M15 18H9M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.62L18.3 9.38a1 1 0 0 0-.78-.38H14' . $c( 17, 18, 2 ) . $c( 7, 18, 2 ),
            'route'     => $c( 6, 19, 3 ) . 'M9 19h8.5a3.5 3.5 0 0 0 0-7h-11a3.5 3.5 0 0 1 0-7H15' . $c( 18, 5, 3 ),
            'repeat'    => 'M17 2l4 4-4 4M3 11v-1a4 4 0 0 1 4-4h14M7 22l-4-4 4-4M21 13v1a4 4 0 0 1-4 4H3',
            'hash'      => 'M4 9h16M4 15h16M10 3 8 21M16 3l-2 18',
            'wrench'    => 'M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z',
            'check'     => $r( 8, 2, 8, 4, 1 ) . 'M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2M9 14l2 2 4-4',
            'receipt'   => 'M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1ZM16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8M12 17.5v-11',
            'timer'     => $c( 12, 13, 8 ) . 'M12 9v4l2 2M5 3 2 6M22 6l-3-3',
            'member'    => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M16 11l2 2 4-4' . $c( 9, 7, 4 ),
            'refresh'   => 'M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8M21 3v5h-5M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16M8 16H3v5',
            'activity'  => 'M22 12h-4l-3 9L9 3l-3 9H2',
            'tag'       => 'M12.59 2.59A2 2 0 0 0 11.17 2H4a2 2 0 0 0-2 2v7.17a2 2 0 0 0 .59 1.42l8.7 8.7a2.43 2.43 0 0 0 3.42 0l6.58-6.58a2.43 2.43 0 0 0 0-3.42z' . $c( 7.5, 7.5, 1 ),
            'layers'    => 'M12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83ZM22 17.65l-9.17 4.16a2 2 0 0 1-1.66 0L2 17.65M22 12.65l-9.17 4.16a2 2 0 0 1-1.66 0L2 12.65',
            'download'  => 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3',
            'updown'    => 'M12 3v18M8 7l4-4 4 4M8 17l4 4 4-4',
            'code'      => 'M16 18l6-6-6-6M8 6l-6 6 6 6',
            'store'     => 'M3 9 4.5 4h15L21 9M4 9v11h16V9M9 20v-6h6v6M3 9h18',
            'scale'     => 'M16 16l3-8 3 8c-.87.65-1.92 1-3 1s-2.13-.35-3-1ZM2 16l3-8 3 8c-.87.65-1.92 1-3 1s-2.13-.35-3-1ZM7 21h10M12 3v18M3 7h2c2 0 5-1 7-2 2 1 5 2 7 2h2',
            'eyeoff'    => 'M9.88 9.88a3 3 0 1 0 4.24 4.24M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68M6.61 6.61A13.53 13.53 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61M2 2l20 20',
            'gear'      => $c( 12, 12, 3 ) . 'M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z',
            'key'       => 'M2.59 18.4A2 2 0 0 0 2 19.82V21a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h1a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h.17a2 2 0 0 0 1.42-.59l.81-.81a6.5 6.5 0 1 0-4.24-4.24z' . $c( 16.5, 7.5, .5 ),
            'sparkles'  => 'M9.94 15.5A2 2 0 0 0 8.5 14.06l-6.13-1.58a.5.5 0 0 1 0-.96L8.5 9.94A2 2 0 0 0 9.94 8.5l1.58-6.13a.5.5 0 0 1 .96 0L14.06 8.5A2 2 0 0 0 15.5 9.94l6.13 1.58a.5.5 0 0 1 0 .96L15.5 14.06a2 2 0 0 0-1.44 1.44l-1.58 6.13a.5.5 0 0 1-.96 0zM20 3v4M22 5h-4',
            'plus'      => 'M5 12h14M12 5v14',
            'search'    => 'M3 11a8 8 0 1 0 16 0a8 8 0 1 0-16 0M21 21l-4.3-4.3',
            'chevron'   => 'm6 9 6 6 6-6',
            'next'      => 'm9 18 6-6-6-6',
            'external'  => 'M15 3h6v6M10 14 21 3M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6',
            'panelClose' => $r( 3, 3, 18, 18, 2 ) . 'M9 3v18M16 15l-3-3 3-3',
            'panelOpen'  => $r( 3, 3, 18, 18, 2 ) . 'M9 3v18M14 9l3 3-3 3',
            'layoutTop'  => $r( 3, 3, 18, 18, 2 ) . 'M3 9h18',
            'layoutSide' => $r( 3, 3, 18, 18, 2 ) . 'M9 3v18',
            'layoutBoth' => $r( 3, 3, 18, 18, 2 ) . 'M9 9h12M9 3v18',
        ];
        return self::$paths;
    }

    /** Whether $name is a known icon. */
    public static function has( $name ) {
        return isset( self::all()[ (string) $name ] );
    }

    /** The path data of an icon ("list" when the name is unknown). */
    public static function path( $name ) {
        $all = self::all();
        return $all[ (string) $name ] ?? $all['list'];
    }

    /**
     * What `wp_kses()` lets through of `svg()`'s markup: print an icon with
     * `wp_kses( Icons::svg( ... ), Icons::allowed_html() )` (escape at the echo).
     *
     * @return array<string, array<string, true>>
     */
    public static function allowed_html() {
        return [
            'svg'  => [
                'class'           => true,
                'width'           => true,
                'height'          => true,
                'viewbox'         => true,
                'fill'            => true,
                'stroke'          => true,
                'stroke-width'    => true,
                'stroke-linecap'  => true,
                'stroke-linejoin' => true,
                'aria-hidden'     => true,
                'focusable'       => true,
            ],
            'path' => [ 'd' => true ],
        ];
    }

    /**
     * An icon as inline SVG, hidden from screen readers (the label next to it says what it is).
     *
     * @param string $name  icon name
     * @param int    $size  width and height in px
     * @param string $class extra class
     */
    public static function svg( $name, $size = 16, $class = '' ) {
        return sprintf(
            '<svg class="sibnav-ic%1$s" width="%2$d" height="%2$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="%3$s"/></svg>',
            '' !== $class ? ' ' . esc_attr( $class ) : '',
            (int) $size,
            esc_attr( self::path( $name ) )
        );
    }
}
