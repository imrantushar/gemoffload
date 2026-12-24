<?php
namespace GemOffload\Backups\Destinations;

use GemOffload\Backups\BackupException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WebDAV: Nextcloud, ownCloud and many NAS and hosting services.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- streaming uploads need cURL.
 */
final class WebDav extends Destination {

	public static function type(): string {
		return 'webdav';
	}

	public static function label(): string {
		return __( 'WebDAV (Nextcloud, ownCloud)', 'gemoffload' );
	}

	public static function unavailable(): string {
		return function_exists( 'curl_init' ) ? '' : __( 'This server\'s PHP has no cURL extension.', 'gemoffload' );
	}

	public static function fields(): array {
		return [
			[
				'key'   => 'url',
				'label' => __( 'Folder address', 'gemoffload' ),
				'type'  => 'text',
				'help'  => __( 'For Nextcloud: https://cloud.example.com/remote.php/dav/files/USER/backups', 'gemoffload' ),
			],
			[
				'key'   => 'username',
				'label' => __( 'Username', 'gemoffload' ),
				'type'  => 'text',
			],
			[
				'key'    => 'password',
				'label'  => __( 'Password or app password', 'gemoffload' ),
				'type'   => 'password',
				'secret' => true,
			],
		];
	}

	protected static function address_fields(): array {
		return [ 'url' ];
	}

	private function url( string $name = '' ): string {
		return self::require_https( untrailingslashit( $this->required( 'url', __( 'Folder address', 'gemoffload' ) ) ) ) . '/' . rawurlencode( $name );
	}

	private function headers( array $extra = [] ): array {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
		return [ 'Authorization' => 'Basic ' . base64_encode( $this->setting( 'username' ) . ':' . $this->setting( 'password' ) ) ] + $extra;
	}

	/** A file goes up in one request, streamed from disk. */
	public function upload_step( string $local, string $name, array &$state, float $deadline ): bool {
		$this->http( 'MKCOL', $this->url(), [ 'headers' => $this->headers() ], [ 200, 201, 301, 405, 409 ] );
		$total  = (int) filesize( $local );
		$in     = fopen( $local, 'rb' );
		$handle = curl_init( $this->url( $name ) );
		curl_setopt_array( $handle, [
			CURLOPT_UPLOAD         => true,
			CURLOPT_INFILE         => $in,
			CURLOPT_INFILESIZE     => $total,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 30,
			CURLOPT_TIMEOUT        => 3600,
			CURLOPT_HTTPHEADER     => [ 'Authorization: ' . $this->headers()['Authorization'], 'Content-Type: application/octet-stream', 'Expect:' ],
		] );
		curl_exec( $handle );
		$error  = curl_error( $handle );
		$status = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
		curl_close( $handle );
		fclose( $in );
		if ( '' !== $error || $status >= 300 || $status < 200 ) {
			throw new BackupException( sprintf( '%s upload failed (HTTP %d) %s', static::label(), $status, $error ) );
		}
		if ( $this->size( $name ) !== $total ) {
			throw new BackupException( sprintf( /* translators: %s: file */ __( '%s did not arrive intact.', 'gemoffload' ), $name ) );
		}
		return true;
	}

	protected function put_chunk( string $name, string $data, int $offset, int $total, array &$session ): void {}

	public function files(): array {
		$response = $this->http( 'PROPFIND', $this->url(), [
			'headers' => $this->headers( [
				'Depth'        => '1',
				'Content-Type' => 'application/xml',
			] ),
			'body'    => '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getcontentlength/></d:prop></d:propfind>',
		], [ 207, 404 ] );
		if ( 404 === $response['status'] ) {
			return [];
		}
		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $response['body'] );
		libxml_use_internal_errors( $previous );
		if ( false === $xml ) {
			throw new BackupException( __( 'The WebDAV server sent an unreadable file list.', 'gemoffload' ) );
		}
		$out = [];
		foreach ( $xml->children( 'DAV:' )->response as $entry ) {
			$name = rawurldecode( basename( (string) $entry->children( 'DAV:' )->href ) );
			$size = $entry->xpath( './/*[local-name()="getcontentlength"]' );
			if ( false !== strpos( $name, '--' ) && $size ) {
				$out[ $name ] = (int) $size[0];
			}
		}
		return $out;
	}

	public function delete( array $names ): void {
		foreach ( $names as $name ) {
			$this->http( 'DELETE', $this->url( $name ), [ 'headers' => $this->headers() ], [ 200, 202, 204, 404 ] );
		}
	}

	protected function read_range( string $name, int $from, int $to ): string {
		$response = $this->http( 'GET', $this->url( $name ), [ 'headers' => $this->headers( [ 'Range' => "bytes={$from}-{$to}" ] ) ], [ 200, 206 ] );
		// A server that ignores Range sends the whole file.
		return 200 === $response['status'] ? substr( $response['body'], $from, $to - $from + 1 ) : $response['body'];
	}
}
