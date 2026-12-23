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
		if ( ! self::closed() ) {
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

	/**
	 * Whether this request must be turned away. Only the restore's own token
	 * gets in: the address is never a reason, because a visitor can put any
	 * text in it, such as "?gemoffload/v1/restore/step", and so reach the site
	 * and write to it halfway through a restore.
	 */
	public static function closed(): bool {
		$state = Restore::state();
		if ( ! $state || 'running' !== $state['status'] || empty( $state['closed'] ) || time() - (int) $state['touched'] > self::IDLE_LIMIT ) {
			return false;
		}
		// The restore's own step and abort calls send the token in a header.
		$header = isset( $_SERVER['HTTP_X_GEMOFFLOAD_RESTORE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_GEMOFFLOAD_RESTORE'] ) ) : '';
		if ( Restore::check_token( $header ) ) {
			return false;
		}
		// The browser that started the restore may reload its screen.
		$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		return ! Restore::check_token( $cookie );
	}
}
