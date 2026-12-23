<?php
namespace GemOffload\Api;

use GemOffload\Backups\Readiness;
use GemOffload\Contexts;
use GemOffload\Integrations\Integration;
use GemOffload\Integrations\Integrations;
use GemOffload\Jobs\Queue;
use GemOffload\Utils\Helper;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes behind the Cloud storage tab in a product's settings: what is
 * stored, moving the files already on the server, and retrying failed uploads.
 * Administrators only.
 */
final class IntegrationController {

	const NS = 'gemoffload/v1';

	public static function init(): void {
		add_action( 'rest_api_init', [ self::class, 'routes' ] );
	}

	public static function routes(): void {
		$routes = [
			'/integrations/files' => [ 'GET', 'files' ],
			'/integrations/move'  => [ 'POST', 'move' ],
			'/integrations/retry' => [ 'POST', 'retry' ],
		];
		foreach ( $routes as $route => $def ) {
			register_rest_route( self::NS, $route, [
				'methods'             => $def[0],
				'callback'            => [ self::class, $def[1] ],
				'permission_callback' => [ RestController::class, 'can_manage' ],
				'args'                => [
					'product' => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'key'     => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			] );
		}
	}

	/**
	 * The detected integrations whose files belong to a product, such as
	 * "Academy LMS".
	 *
	 * @return Integration[]
	 */
	private static function of_product( string $product ): array {
		return array_values( array_filter( Integrations::detected(), function ( Integration $integration ) use ( $product ) {
			foreach ( $integration->contexts() as $key ) {
				if ( ( Contexts::get( $key )['product'] ?? '' ) === $product ) {
					return true;
				}
			}
			return false;
		} ) );
	}

	/** @return array<string,mixed> */
	private static function payload( string $product ): array {
		$list = [];
		foreach ( self::of_product( $product ) as $integration ) {
			$counts = $integration->counts();
			$move   = $integration->move_state();
			$list[] = [
				'key'    => $integration->key(),
				'label'  => $integration->label(),
				'counts' => $counts + [ 'size' => Helper::format_bytes( $counts['bytes'] ) ],
				// The list of files still to move is long and not needed by a screen.
				'move'   => [
					'status' => $move['status'],
					'done'   => $move['done'],
					'total'  => $move['total'],
				],
			];
		}

		return [
			'integrations' => $list,
			'backup'       => Readiness::status(),
		];
	}

	public static function files( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( self::payload( (string) $request->get_param( 'product' ) ) );
	}

	/**
	 * Start moving the files already on the server. Like switching a file type
	 * on, it takes data off this server, so a recent backup comes first.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function move( WP_REST_Request $request ) {
		$product     = (string) $request->get_param( 'product' );
		$key         = (string) $request->get_param( 'key' );
		$integration = null;
		foreach ( self::of_product( $product ) as $candidate ) {
			if ( $candidate->key() === $key ) {
				$integration = $candidate;
			}
		}
		if ( ! $integration ) {
			return new \WP_Error( 'gemoffload_unknown_product', __( 'That product is not active.', 'gemoffload' ), [ 'status' => 404 ] );
		}

		$unsafe = Readiness::guard( (bool) $request->get_param( 'acknowledge_backup' ) );
		if ( $unsafe ) {
			return $unsafe;
		}

		$integration->start_move();
		return new WP_REST_Response( self::payload( $product ) );
	}

	public static function retry( WP_REST_Request $request ): WP_REST_Response {
		Queue::enqueue( Queue::REQUEUE, [ 'failed', 0 ] );
		return new WP_REST_Response( self::payload( (string) $request->get_param( 'product' ) ) );
	}
}
