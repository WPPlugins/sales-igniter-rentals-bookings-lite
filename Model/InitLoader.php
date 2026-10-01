<?php

namespace Sibooking\Model;

class InitLoader {

    /**
     * List of class to initialize.
     *
     * @var array
     */
    public $classes = array();

    /**
     * Composer autoload file list.
     *
     * @var \Composer\Autoload\ClassLoader
     */
    private $composer;

    public $version;

    public $plugin_name;


    public function __construct(\Composer\Autoload\ClassLoader $composer) {
        $this->composer = $composer;
        $this->version = SIBOOKING_VERSION;
        $this->plugin_name = 'sibookinglite';
        $this->get_classes();
        $this->init_classes();
    }

    // Translations: Includes\Translations registers Languages/ for the sibookinglite
    // domain on init (a WordPress.org language pack still wins), hands the JavaScript
    // strings their JSON files, and merges a customer's pre-split sibooking-<locale>.mo.

    /**
     * The services of this request, from the explicit manifest (Model\Services, review
     * ARCH-03) rather than the whole classmap. A service whose file a build left out is
     * skipped.
     */
    private function get_classes() {
        $classmap = $this->composer->getClassMap();
        foreach ( Services::forRequest() as $class ) {
            if ( isset( $classmap[ $class ] ) && ! is_file( $classmap[ $class ] ) ) {
                continue;
            }
            if ( ! class_exists( $class ) ) {
                continue;
            }
            $this->classes[] = $class;
        }
        return $this->classes;
    }

    /**
     * A feature whose init() threw is switched off for this request. That used to be
     * silent in production (review finding ARCH-03): it is logged with the class and
     * the trace, and the admin is told which feature did not start.
     *
     * @param string     $class
     * @param \Throwable $err
     */
    public static function report_failure( $class, $err ) {
        $trace = array_slice( explode( "\n", $err->getTraceAsString() ), 0, 8 );
        \Sibooking\Model\Log::error( 'A feature failed to start and is switched off', [
            'class' => (string) $class,
            'error' => $err->getMessage(),
            'at'    => $err->getFile() . ':' . $err->getLine(),
            'trace' => implode( ' | ', $trace ),
        ] );
        \Sibooking\Model\AdminAlerts::raise( 'init-' . md5( (string) $class ), sprintf(
            /* translators: 1: a PHP class name, 2: the error message */
            __( 'Part of the rentals plugin (%1$s) failed to start and is switched off: %2$s', 'sales-igniter-rentals-bookings-lite' ),
            (string) $class,
            $err->getMessage()
        ) );
    }

    private function init_classes() {
        foreach ( $this->classes as $class ) {
            try {
                // an optimised classmap lists every class in the plugin, including traits,
                // abstract classes and plain helpers -- only wire up what can be built and
                // actually exposes init()
                $reflection = new \ReflectionClass( $class );
                if ( ! $reflection->isInstantiable() || ! $reflection->hasMethod( 'init' ) ) {
                    continue;
                }
                $temp = new $class;
                $temp->init();
            } catch ( \Throwable $err ) {
                self::report_failure( $class, $err );
                \do_action( 'sibooking_initialize_failed', $err, $class );
                if ( WP_DEBUG ) {
                    throw new \Exception( esc_html( $err->getMessage() ) );
                }
            }
        }
    }
}

