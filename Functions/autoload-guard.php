<?php
/**
 * This plugin's Composer autoloaders answer only for this plugin's own classes.
 *
 * Composer registers every plugin's class loader at the FRONT of PHP's autoloader queue
 * (prepend), so each class of WooCommerce, WordPress or another plugin was first looked
 * up, and missed, in each Sales Igniter plugin's loaders: a classmap check, then the
 * PSR-4 and PSR-0 searches, for every class a request loads (about 44,000 misses per
 * request with all the add-ons, 9 to 18 ms). guard_autoloaders() puts a small check in
 * front of each of this plugin's loaders, in the same place in the queue: a class goes
 * on to the loader only when its first namespace part is one the loader knows (from its
 * classmap and its PSR-4 / PSR-0 prefixes), or, for a class without a namespace, when it
 * is in the classmap or starts with one of its PSR-0 prefixes. Every class the loader
 * could load still reaches it, so what loads and from where stays the same; only the
 * misses get cheap.
 *
 * The check is built from the loader itself when the plugin loads, so a new class or a
 * rebuilt classmap never makes it stale, and the PSR-4 fallback for a class missing from
 * the classmap keeps working. A loader that can answer any class (fallback folders, the
 * include path) is left as it is.
 *
 * The guard never stops the plugin from loading. Putting a check in a loader's place takes
 * the queue off up to that loader and puts it back, and PHP checks each entry against the
 * caller's scope both ways: an autoloader another plugin registered from inside its own
 * class as a private or protected method ([ $this, 'load' ], 'Class::load') cannot be taken
 * off or put back from here. When such an entry sits in front of one of this plugin's
 * loaders, nothing is guarded and the queue stays exactly as it was; anything that still
 * throws during the swap puts the queue back as it was and the plugin loads unguarded.
 *
 * Each plugin carries its own copy in its own namespace, so plugins updated separately
 * never depend on each other's copy (the same file in every add-on, namespace changed).
 *
 * @package Sibookinglite
 */

namespace Sibooking\Functions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guard every Composer class loader whose files lie in this plugin's folder.
 *
 * @param string $root this plugin's folder
 * @return int how many loaders now have the check in front
 */
function guard_autoloaders( $root ) {
	$root  = rtrim( str_replace( '\\', '/', (string) $root ), '/' ) . '/';
	$queue = spl_autoload_functions();
	if ( '/' === $root || ! is_array( $queue ) ) {
		return 0;
	}
	$queue = array_values( $queue );
	$swap  = [];
	foreach ( $queue as $i => $fn ) {
		if ( is_array( $fn ) && isset( $fn[0], $fn[1] ) && is_object( $fn[0] ) && 'loadClass' === $fn[1] ) {
			$guard = composer_loader_guard( $fn[0], $root );
			if ( null !== $guard ) {
				$swap[ $i ] = $guard;
			}
		}
	}
	if ( ! $swap ) {
		return 0;
	}
	// the swap takes the queue off up to the last loader replaced and puts it back: when an entry
	// in that stretch cannot be moved from here, guard nothing and leave the queue as it is
	$last = max( array_keys( $swap ) );
	for ( $i = 0; $i <= $last; $i++ ) {
		if ( ! autoloader_movable( $queue[ $i ] ) ) {
			return 0;
		}
	}
	return swap_autoloaders( $queue, $swap ) ? count( $swap ) : 0;
}

/**
 * Put each check in its loader's place: take the queue off up to the last loader replaced and put
 * it back in the same order. When anything throws on the way, the queue goes back as it was.
 *
 * @param array      $queue spl_autoload_functions() as it was, as a list
 * @param \Closure[] $swap  position in $queue => the check that takes that loader's place
 * @return bool whether the checks are in place
 */
function swap_autoloaders( array $queue, array $swap ) {
	if ( ! $swap ) {
		return false;
	}
	$last = max( array_keys( $swap ) );
	try {
		for ( $i = 0; $i <= $last; $i++ ) {
			spl_autoload_unregister( $queue[ $i ] );
		}
		for ( $i = $last; $i >= 0; $i-- ) {
			spl_autoload_register( isset( $swap[ $i ] ) ? $swap[ $i ] : $queue[ $i ], true, true );
		}
	} catch ( \Throwable $e ) {
		restore_autoloaders( $queue, $swap );
		return false;
	}
	return true;
}

/**
 * After a swap that stopped half way: the checks come off and the entries the swap took off go back
 * in their places, in front of the ones it never reached (only entries up to the last loader to
 * replace were touched).
 *
 * @param array      $queue spl_autoload_functions() as it was, as a list
 * @param \Closure[] $swap  position in $queue => the check that was to take that loader's place
 */
function restore_autoloaders( array $queue, array $swap ) {
	foreach ( $swap as $guard ) {
		autoloader_queue( 'remove', $guard );
	}
	$now  = spl_autoload_functions();
	$now  = is_array( $now ) ? $now : [];
	$last = $swap ? max( array_keys( $swap ) ) : -1;
	$gone = -1;
	for ( $i = 0; $i <= $last; $i++ ) {
		if ( ! in_array( $queue[ $i ], $now, true ) ) {
			$gone = $i;
		}
	}
	// what is still in front of the last missing entry comes off too, so all of it goes back in order
	for ( $i = 0; $i <= $gone; $i++ ) {
		autoloader_queue( 'remove', $queue[ $i ] );
	}
	for ( $i = $gone; $i >= 0; $i-- ) {
		autoloader_queue( 'add', $queue[ $i ] );
	}
}

/**
 * Add one entry at the front of the autoloader queue, or remove it; false when PHP refuses.
 *
 * @param string $what add | remove
 * @param mixed  $fn   an entry of spl_autoload_functions()
 * @return bool
 */
function autoloader_queue( $what, $fn ) {
	try {
		return 'add' === $what ? spl_autoload_register( $fn, true, true ) : spl_autoload_unregister( $fn );
	} catch ( \Throwable $e ) {
		return false;
	}
}

/**
 * Whether these functions can take an autoloader entry off the queue and put it back unchanged.
 * PHP checks a callback against the caller's scope, so an entry registered from inside its class
 * as a private or protected method ([ $this, 'load' ], 'Class::load') cannot be removed or added
 * from here, and one PHP would reach through __call() from here would come back as another callback.
 *
 * @param mixed $fn an entry of spl_autoload_functions()
 * @return bool
 */
function autoloader_movable( $fn ) {
	if ( $fn instanceof \Closure ) {
		return true;
	}
	if ( is_string( $fn ) && false === strpos( $fn, '::' ) ) {
		return function_exists( $fn );
	}
	if ( is_string( $fn ) ) {
		$fn = explode( '::', $fn, 2 );
	} elseif ( is_object( $fn ) ) {
		$fn = [ $fn, '__invoke' ];
	}
	if ( ! is_array( $fn ) || 2 !== count( $fn ) || ! isset( $fn[0], $fn[1] ) || ! is_string( $fn[1] ) || false !== strpos( $fn[1], '::' ) ) {
		return false;
	}
	if ( ! is_object( $fn[0] ) && ! is_string( $fn[0] ) ) {
		return false;
	}
	if ( ! method_exists( $fn[0], $fn[1] ) ) {
		return is_callable( $fn ); // answered by __call() or __callStatic(), the same from any scope
	}
	try {
		$method = new \ReflectionMethod( $fn[0], $fn[1] );
	} catch ( \ReflectionException $e ) {
		return false;
	}
	return $method->isPublic() && ( is_object( $fn[0] ) || $method->isStatic() ) && is_callable( $fn );
}

/**
 * The check for one Composer class loader, or null when the loader is not this plugin's or
 * could answer any class name.
 *
 * @param object $loader a Composer\Autoload\ClassLoader (or a prefixed copy of the class)
 * @param string $root   this plugin's folder, with a trailing slash
 * @return \Closure|null
 */
function composer_loader_guard( $loader, $root ) {
	foreach ( [ 'loadClass', 'getClassMap', 'getPrefixesPsr4', 'getPrefixes', 'getFallbackDirs', 'getFallbackDirsPsr4', 'getUseIncludePath' ] as $method ) {
		if ( ! method_exists( $loader, $method ) ) {
			return null;
		}
	}
	if ( $loader->getFallbackDirs() || $loader->getFallbackDirsPsr4() || $loader->getUseIncludePath() ) {
		return null;
	}
	$map  = (array) $loader->getClassMap();
	$psr4 = (array) $loader->getPrefixesPsr4();
	$psr0 = (array) $loader->getPrefixes();
	// whose loader: its classmap's files, or its prefixes' folders, lie in this plugin
	$file = $map ? (string) reset( $map ) : '';
	if ( '' === $file ) {
		foreach ( array_merge( array_values( $psr4 ), array_values( $psr0 ) ) as $dirs ) {
			$file = (string) reset( $dirs );
			break;
		}
	}
	if ( '' === $file || 0 !== strpos( str_replace( '\\', '/', $file ), $root ) ) {
		return null;
	}
	$tops = [];
	$bare = [];
	foreach ( $map as $class => $path ) {
		$at = strpos( (string) $class, '\\' );
		if ( false !== $at ) {
			$tops[ substr( (string) $class, 0, $at ) ] = true;
		}
	}
	foreach ( array_keys( $psr4 ) as $prefix ) {
		$at = strpos( (string) $prefix, '\\' );
		$tops[ false === $at ? (string) $prefix : substr( (string) $prefix, 0, $at ) ] = true;
	}
	foreach ( array_keys( $psr0 ) as $prefix ) {
		$at = strpos( (string) $prefix, '\\' );
		if ( false === $at ) {
			$bare[] = (string) $prefix;
		} else {
			$tops[ substr( (string) $prefix, 0, $at ) ] = true;
		}
	}
	return static function ( $class ) use ( $loader, $tops, $map, $bare ) {
		$at = strpos( $class, '\\' );
		if ( false === $at ? isset( $map[ $class ] ) : isset( $tops[ substr( $class, 0, $at ) ] ) ) {
			return $loader->loadClass( $class );
		}
		foreach ( $bare as $prefix ) {
			if ( 0 === strncmp( $class, $prefix, strlen( $prefix ) ) ) {
				return $loader->loadClass( $class );
			}
		}
		return null;
	};
}
