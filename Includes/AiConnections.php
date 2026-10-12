<?php

namespace Sibooking\Includes;

use Sibooking\Model\Mcp\Tools;
use Sibooking\Model\RateLimit;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Http\Request as McpRequest;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Server\ProtocolError;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AI connections: the rental tools (Model\Mcp\Tools) offered to AI assistants.
 *
 * - **The public door**, `POST /wp-json/sibooking/mcp-public`: an MCP server (Streamable HTTP, no
 *   sessions; protocol 2026-07-28 and the 2025 handshake) for any assistant a shopper uses. It exists
 *   only while the shop owner has switched it on (Rentals > Settings > AI connections) and answers only
 *   what a visitor of the shop could see: rentals, prices, free dates, a link to book. Rate limited per
 *   address and per shop. The package writes the JSON-RPC answer; it is sent as it is.
 * - **Abilities** (WordPress 6.9+): every tool is also registered as `sibooking/<tool-name>` in the
 *   category "rentals", so WordPress's own AI and MCP tooling and other plugins can run it in process.
 *   They are marked public (`meta.public`, `meta.mcp.public`) while the door is on, never shown in the
 *   REST API, and run with the same checks and limits.
 */
class AiConnections {

	/** The REST namespace and route of the public door. */
	const REST_NAMESPACE = 'sibooking';
	const REST_ROUTE     = '/mcp-public';

	/** @var string|null the raw body of the answer being served */
	private static $raw;

	public function init() {
		add_action( 'rest_api_init', [ $this, 'route' ] );
		add_filter( 'rest_pre_serve_request', [ $this, 'serve_raw' ], 10, 4 );
		add_action( 'wp_abilities_api_categories_init', [ $this, 'category' ] );
		add_action( 'wp_abilities_api_init', [ $this, 'abilities' ] );
		add_action( 'update_option_' . Tools::OPTION, [ Tools::class, 'reset' ] );
	}

	/** The public door's address. */
	public static function url() {
		return rest_url( self::REST_NAMESPACE . self::REST_ROUTE );
	}

	/** Registers the door while the shop has it switched on. */
	public function route() {
		if ( ! Tools::publicEnabled() ) {
			return;
		}
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			[
				// every method reaches the server, which answers what MCP says: POST, or 405
				'methods'             => \WP_REST_Server::ALLMETHODS,
				'callback'            => [ $this, 'serve' ],
				// public on purpose: the tools answer only what any visitor of the shop may see
				'permission_callback' => '__return_true',
			]
		);
	}

	/** One MCP request at the public door. */
	public function serve( \WP_REST_Request $request ) {
		$headers = [];
		foreach ( (array) $request->get_headers() as $name => $values ) {
			$headers[ str_replace( '_', '-', (string) $name ) ] = implode( ', ', (array) $values );
		}
		$ip       = RateLimit::ip();
		$response = Tools::server()->handle(
			new McpRequest( (string) $request->get_method(), $headers, (string) $request->get_body(), '' !== $ip ? $ip : null ),
			Tools::shopperContext( '' !== $ip ? $ip : null )
		);
		self::$raw = $response->body;
		$out       = new \WP_REST_Response( null, $response->status );
		foreach ( $response->headers as $name => $value ) {
			$out->header( $name, $value );
		}
		$out->header( 'Cache-Control', 'no-store' );
		$out->header( 'X-Robots-Tag', 'noindex' );
		return $out;
	}

	/**
	 * Sends the door's answer exactly as the server wrote it (WordPress would decode nothing, but
	 * would encode the data again and turn an empty object into a list).
	 */
	public function serve_raw( $served, $result, $request, $server ) {
		if ( $served || null === self::$raw || ! $request instanceof \WP_REST_Request
			|| '/' . self::REST_NAMESPACE . self::REST_ROUTE !== untrailingslashit( (string) $request->get_route() ) ) {
			return $served;
		}
		$raw       = self::$raw;
		self::$raw = null;
		if ( '' !== $raw ) {
			// The JSON-RPC answer the package wrote (Support\Json, UNESCAPED_SLASHES | UNESCAPED_UNICODE |
			// THROW_ON_ERROR) for an application/json response: data, not HTML, so nothing to escape.
			echo $raw; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON body of an application/json response, written by the bundled MCP server
		}
		return true;
	}

	/* ------------------------------------------------------------ abilities */

	public function category() {
		// both arrive with WordPress 6.9 (the plugin still runs on 6.6)
		if ( ! function_exists( 'wp_register_ability_category' ) || ! function_exists( 'wp_has_ability_category' ) || wp_has_ability_category( Tools::CATEGORY ) ) {
			return;
		}
		wp_register_ability_category(
			Tools::CATEGORY,
			[
				'label'       => __( 'Rentals', 'sales-igniter-rentals-bookings-lite' ),
				'description' => __( 'Find rentals, check free dates and prices, and get a link to book.', 'sales-igniter-rentals-bookings-lite' ),
			]
		);
	}

	public function abilities() {
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_has_ability' ) ) {
			return;
		}
		$public = Tools::publicEnabled();
		foreach ( Tools::storefrontTools() as $spec ) {
			$name = Tools::abilityName( $spec->name );
			if ( wp_has_ability( $name ) ) {
				continue;
			}
			$input = $spec->inputSchema;
			// no input at all reads as "no arguments"
			$input['default'] = (object) [];
			wp_register_ability(
				$name,
				[
					'label'               => $spec->title,
					'description'         => $spec->description,
					'category'            => Tools::CATEGORY,
					'input_schema'        => $input,
					'output_schema'       => $spec->outputSchema,
					'execute_callback'    => static function ( $input = null ) use ( $spec ) {
						return self::run( $spec->name, $input );
					},
					// the storefront tools give what any visitor may see; the door's limits still apply
					'permission_callback' => '__return_true',
					'meta'                => [
						'annotations'  => [
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						],
						'show_in_rest' => false,
						'public'       => $public,
						'mcp'          => [
							'public' => $public,
							'type'   => 'tool',
						],
					],
				]
			);
		}
	}

	/**
	 * Runs a tool for an ability: its structured result, or a WP_Error carrying the tool error's code
	 * (invalid_input, not_found, not_rentable, not_available, rule_refused, price_hidden, rate_limited, ...).
	 *
	 * @return array|\WP_Error
	 */
	public static function run( $tool, $input = null ) {
		$arguments = is_array( $input ) ? $input : ( is_object( $input ) ? (array) $input : [] );
		$ip        = RateLimit::ip();
		try {
			$result = Tools::call( $tool, $arguments, Tools::shopperContext( '' !== $ip ? $ip : null ) );
		} catch ( ProtocolError $e ) {
			return new \WP_Error( 'sibooking_mcp_internal', $e->getMessage(), [ 'status' => 500 ] );
		}
		if ( $result->isError && null !== $result->error ) {
			$error = $result->error;
			return new \WP_Error(
				$error->errorCode->value,
				$error->getMessage(),
				[
					'status'      => 'rate_limited' === $error->errorCode->value ? 429 : 400,
					'details'     => $error->details,
					'retry_after' => $error->retryAfter,
				]
			);
		}
		$data = $result->structured;
		return $data;
	}
}
