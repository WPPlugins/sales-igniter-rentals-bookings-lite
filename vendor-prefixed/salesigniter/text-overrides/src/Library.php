<?php

namespace Sibooking\Vendor\SalesIgniter\TextOverrides;

/**
 * Copies, the picking rule and boot. Only the picked copy ever creates the services below.
 */
class Library {

	/** The library version. The picking rule compares it with version_compare(). */
	const VERSION = '1.0.1';

	/** Storage format number (README.md, "Format"). A newer copy reads every older format. */
	const FORMAT = 1;

	/** @var string the entry file of the copy that booted (this namespace's copy). */
	public static $file = '';

	/** @var Store|null */
	public static $store;

	/** @var Runtime|null */
	public static $runtime;

	/**
	 * Adds this copy to the list and queues the pick.
	 *
	 * @param string $file this copy's load.php.
	 */
	public static function register( $file ) {
		add_filter(
			'salesigniter_text_copies',
			static function ( $copies ) use ( $file ) {
				$copies   = is_array( $copies ) ? $copies : [];
				$copies[] = [
					'version' => self::VERSION,
					'file'    => $file,
					'boot'    => [ self::class, 'boot' ],
				];
				return $copies;
			}
		);
		add_action( 'plugins_loaded', [ self::class, 'pick' ], 1 );
	}

	/** Runs once per request whichever copy gets here first; boots the winner. */
	public static function pick() {
		if ( ! empty( $GLOBALS['salesigniter_text_picked'] ) ) {
			return;
		}
		$winner = self::pickWinner( (array) apply_filters( 'salesigniter_text_copies', [] ) );
		if ( ! $winner ) {
			return;
		}
		$GLOBALS['salesigniter_text_picked'] = $winner['version'] . ' ' . $winner['file'];
		call_user_func( $winner['boot'], $winner['file'] );
		/**
		 * Fires once the running copy of the Text library has booted.
		 *
		 * @param string $version the running copy's version.
		 * @param string $file    its load.php.
		 */
		do_action( 'salesigniter_text_booted', $winner['version'], $winner['file'] );
	}

	/**
	 * The frozen picking rule: the highest version; on a tie the entry file that sorts first.
	 *
	 * @param array<int, array{version: string, file: string, boot: callable}> $copies
	 * @return array|null
	 */
	public static function pickWinner( array $copies ) {
		$copies = array_values(
			array_filter(
				$copies,
				static function ( $c ) {
					return is_array( $c ) && isset( $c['version'], $c['file'], $c['boot'] ) && is_callable( $c['boot'] );
				}
			)
		);
		if ( ! $copies ) {
			return null;
		}
		usort(
			$copies,
			static function ( $a, $b ) {
				$v = version_compare( (string) $b['version'], (string) $a['version'] );
				return 0 !== $v ? $v : strcmp( (string) $a['file'], (string) $b['file'] );
			}
		);
		return $copies[0];
	}

	/**
	 * Starts the services of this copy.
	 *
	 * @param string $file
	 */
	public static function boot( $file ) {
		self::$file    = $file;
		self::$store   = new Store();
		self::$runtime = new Runtime( self::$store );
		self::$runtime->init();
		( new Rest( self::$store, self::$runtime ) )->init();
		( new Screen() )->init();
	}

	/** URL of this copy's folder (assets). */
	public static function url( $path = '' ) {
		return plugin_dir_url( self::$file ) . ltrim( $path, '/' );
	}
}
