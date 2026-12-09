<?php
namespace GemOffload\Backups;

use GemOffload\Backups\Destinations\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The OAuth 2.0 authorization code flow with PKCE. The return visit must carry
 * the one-time state and a cookie set in the browser that started it, so
 * nobody can connect their own account to this site by sending a link.
 */
final class OAuth {

	const COOKIE = 'gemoffload_oauth';

	public static function redirect_uri(): string {
		return rest_url( 'gemoffload/v1/oauth' );
	}

	private static function base64url( string $data ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE requires base64url.
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * The address to send the administrator to.
	 *
	 * @throws BackupException
	 */
	public static function start( string $id ): string {
		$row   = Config::destination( $id );
		$class = $row ? Registry::class_for( $row['type'] ) : null;
		if ( ! $class || ! $class::uses_oauth() ) {
			throw new BackupException( __( 'Save the destination first.', 'gemoffload' ) );
		}
		if ( empty( $row['settings']['client_id'] ) || empty( $row['settings']['client_secret'] ) ) {
			throw new BackupException( __( 'Enter the app client ID and secret, then save.', 'gemoffload' ) );
		}
		$service  = $class::oauth();
		$state    = bin2hex( random_bytes( 24 ) );
		$verifier = self::base64url( random_bytes( 48 ) );
		$cookie   = bin2hex( random_bytes( 24 ) );

		set_site_transient( 'gemoffload_oauth_' . $state, [
			'id'       => $id,
			'verifier' => $verifier,
			'cookie'   => hash( 'sha256', $cookie ),
		], 10 * MINUTE_IN_SECONDS );

		if ( ! headers_sent() ) {
			setcookie( self::COOKIE, $cookie, [
				'expires'  => time() + 10 * MINUTE_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			] );
		}
		$_COOKIE[ self::COOKIE ] = $cookie;

		return $class::endpoint( $service['auth'] ) . '?' . http_build_query( array_merge( [
			'client_id'             => $row['settings']['client_id'],
			'redirect_uri'          => self::redirect_uri(),
			'response_type'         => 'code',
			'scope'                 => $service['scope'],
			'state'                 => $state,
			'code_challenge'        => self::base64url( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
		], $service['extra'] ), '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Finish the flow and store the refresh token.
	 *
	 * @throws BackupException
	 */
	public static function complete( string $state, string $code ): void {
		$key     = 'gemoffload_oauth_' . preg_replace( '/[^a-f0-9]/', '', $state );
		$pending = get_site_transient( $key );
		$cookie  = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		if ( ! is_array( $pending ) || '' === $cookie || ! hash_equals( $pending['cookie'], hash( 'sha256', $cookie ) ) ) {
			throw new BackupException( __( 'This connection request is not valid or has expired. Press "Connect" again.', 'gemoffload' ) );
		}
		delete_site_transient( $key );
		if ( '' === $code ) {
			throw new BackupException( __( 'Access was not granted.', 'gemoffload' ) );
		}
		$row   = Config::destination( $pending['id'] );
		$class = $row ? Registry::class_for( $row['type'] ) : null;
		if ( ! $class ) {
			throw new BackupException( __( 'That destination no longer exists.', 'gemoffload' ) );
		}
		$response = wp_remote_post( $class::endpoint( $class::oauth()['token'] ), [
			'timeout'     => 30,
			'redirection' => 0,
			'body'        => [
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'client_id'     => $row['settings']['client_id'],
				'client_secret' => $row['settings']['client_secret'],
				'redirect_uri'  => self::redirect_uri(),
				'code_verifier' => $pending['verifier'],
			],
		] );
		$data     = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $data['refresh_token'] ) ) {
			throw new BackupException( __( 'The service did not grant lasting access. Check the app\'s client secret and redirect address.', 'gemoffload' ) );
		}
		Config::set_secret( $pending['id'], 'refresh_token', (string) $data['refresh_token'] );
	}
}
