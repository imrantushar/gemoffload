<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps visitors, cron and the admin out while a restore replaces data, so
 * nothing is written into tables or folders about to be swapped. The restore's
 * own requests and WP-CLI pass. A restore left idle for 30 minutes opens the
 * site again.
 */
final class Gate {

	const IDLE_LIMIT = 1800;
	const COOKIE     = 'gemoffload_restore';

	public static function check(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		$state = Restore::state();
		if ( ! $state || 'running' !== $state['status'] || empty( $state['closed'] ) || time() - (int) $state['touched'] > self::IDLE_LIMIT ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only; the restore token is checked by the route.
		$route = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : $uri;
		if ( preg_match( '#gemoffload/v1/restore/(step|abort)#', $route ) ) {
			return;
		}
		// The browser that started the restore may reload its screen.
		$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		if ( Restore::check_token( $cookie ) ) {
			return;
		}
		status_header( 503 );
		header( 'Retry-After: 120' );
		nocache_headers();
		wp_die(
			esc_html__( 'This site is being restored from a backup and will be back shortly.', 'gemoffload' ),
			esc_html__( 'Maintenance', 'gemoffload' ),
			[ 'response' => 503 ]
		);
	}
}
