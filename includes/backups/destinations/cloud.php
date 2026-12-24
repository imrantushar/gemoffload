<?php
namespace GemOffload\Backups\Destinations;

use GemOffload\Backups\BackupException;
use GemOffload\Backups\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A service connected through OAuth 2.0 with the site owner's own app. Only a
 * refresh token is stored, sealed; access tokens live for one request.
 *
 * phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
 */
abstract class Cloud extends Destination {

	/** @var array<string,string> */
	private static array $tokens = [];

	/**
	 * @return array{auth:string,token:string,scope:string,extra:array}
	 */
	abstract public static function oauth(): array;

	public static function uses_oauth(): bool {
		return true;
	}

	public static function fields(): array {
		return [
			[
				'key'   => 'client_id',
				'label' => __( 'App client ID', 'gemoffload' ),
				'type'  => 'text',
				'help'  => __( 'From the app you register with the service. Add the redirect address shown below to it.', 'gemoffload' ),
			],
			[
				'key'    => 'client_secret',
				'label'  => __( 'App client secret', 'gemoffload' ),
				'type'   => 'password',
				'secret' => true,
			],
			[
				'key'     => 'folder',
				'label'   => __( 'Folder', 'gemoffload' ),
				'type'    => 'text',
				'default' => 'GemOffload Backups',
			],
		];
	}

	protected static function address_fields(): array {
		return [ 'client_id' ];
	}

	/** Lets tests and proxies point an API address elsewhere. */
	public static function endpoint( string $url ): string {
		/**
		 * Filters an address of a cloud service API.
		 *
		 * @param string $url  Address.
		 * @param string $type Destination type.
		 */
		return (string) apply_filters( 'gemoffload/backups/endpoint', $url, static::type() );
	}

	protected function folder(): string {
		return trim( $this->setting( 'folder', 'GemOffload Backups' ), '/' );
	}

	protected function token(): string {
		if ( isset( self::$tokens[ $this->id ] ) ) {
			return self::$tokens[ $this->id ];
		}
		$refresh = $this->setting( 'refresh_token' );
		if ( '' === $refresh ) {
			throw new BackupException( sprintf( /* translators: %s: service */ __( '%s is not connected. Press "Connect" in the destination.', 'gemoffload' ), static::label() ) );
		}
		$response = $this->http( 'POST', static::endpoint( static::oauth()['token'] ), [
			'body' => [
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh,
				'client_id'     => $this->setting( 'client_id' ),
				'client_secret' => $this->setting( 'client_secret' ),
			],
		] );
		$data     = json_decode( $response['body'], true );
		if ( empty( $data['access_token'] ) ) {
			throw new BackupException( sprintf( /* translators: %s: service */ __( '%s refused to renew access. Connect it again.', 'gemoffload' ), static::label() ) );
		}
		// Microsoft replaces the refresh token as it is used.
		if ( ! empty( $data['refresh_token'] ) && $data['refresh_token'] !== $refresh ) {
			$this->settings['refresh_token'] = (string) $data['refresh_token'];
			Config::set_secret( $this->id, 'refresh_token', (string) $data['refresh_token'] );
		}
		self::$tokens[ $this->id ] = (string) $data['access_token'];
		return self::$tokens[ $this->id ];
	}

	protected function api( string $method, string $url, array $args = [], array $accept = [ 200, 201, 202, 204, 206 ] ): array {
		$args['headers'] = array_merge( [ 'Authorization' => 'Bearer ' . $this->token() ], (array) ( $args['headers'] ?? [] ) );
		return $this->http( $method, static::endpoint( $url ), $args, $accept );
	}

	protected function json( array $response ): array {
		$data = json_decode( $response['body'], true );
		return is_array( $data ) ? $data : [];
	}
}
