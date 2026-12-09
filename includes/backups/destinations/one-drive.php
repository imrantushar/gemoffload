<?php
namespace GemOffload\Backups\Destinations;

use GemOffload\Backups\BackupException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OneDrive through Microsoft Graph, limited to the app's own folder.
 */
final class OneDrive extends Cloud {

	public static function type(): string {
		return 'onedrive';
	}

	public static function label(): string {
		return 'Microsoft OneDrive';
	}

	public static function oauth(): array {
		return [
			'auth'  => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
			'token' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
			'scope' => 'offline_access Files.ReadWrite.AppFolder',
			'extra' => [],
		];
	}

	private function item( string $name = '' ): string {
		$path = trim( $this->folder() . '/' . $name, '/' );
		return 'https://graph.microsoft.com/v1.0/me/drive/special/approot:/' . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) ) . ':';
	}

	public function files(): array {
		$out = [];
		$url = $this->item() . '/children?$select=name,size&$top=200';
		while ( $url ) {
			$response = $this->api( 'GET', $url, [], [ 200, 404 ] );
			if ( 404 === $response['status'] ) {
				break;
			}
			$data = $this->json( $response );
			foreach ( (array) ( $data['value'] ?? [] ) as $entry ) {
				$out[ $entry['name'] ] = (int) ( $entry['size'] ?? 0 );
			}
			$url = $data['@odata.nextLink'] ?? '';
			// The next page must be on Microsoft too: the token goes with it.
			if ( $url && 0 !== strpos( $url, 'https://graph.microsoft.com/' ) ) {
				break;
			}
		}
		return $out;
	}

	public function size( string $name ): ?int {
		$response = $this->api( 'GET', $this->item( $name ), [], [ 200, 404 ] );
		return 200 === $response['status'] ? (int) ( $this->json( $response )['size'] ?? 0 ) : null;
	}

	public function delete( array $names ): void {
		foreach ( $names as $name ) {
			$this->api( 'DELETE', rtrim( $this->item( $name ), ':' ), [], [ 200, 204, 404 ] );
		}
	}

	protected function chunk_size( int $total ): int {
		return 30 * 327680; // A multiple of 320 KB, as Graph requires.
	}

	protected function begin( string $name, int $total ): array {
		$data = $this->json( $this->api( 'POST', $this->item( $name ) . '/createUploadSession', [
			'headers' => [ 'Content-Type' => 'application/json' ],
			'body'    => wp_json_encode( [ 'item' => [ '@microsoft.graph.conflictBehavior' => 'replace' ] ] ),
		] ) );
		if ( empty( $data['uploadUrl'] ) ) {
			throw new BackupException( __( 'OneDrive did not open an upload.', 'gemoffload' ) );
		}
		return [ 'url' => $data['uploadUrl'] ];
	}

	/** The upload address is pre-authorised: no token is sent to it. */
	protected function put_chunk( string $name, string $data, int $offset, int $total, array &$session ): void {
		$this->http( 'PUT', static::endpoint( $session['url'] ), [
			'headers' => [ 'Content-Range' => sprintf( 'bytes %d-%d/%d', $offset, $offset + strlen( $data ) - 1, $total ) ],
			'body'    => $data,
		] );
	}

	protected function resume_offset( string $name, int $offset, int $total, array &$session ): int {
		$response = $this->http( 'GET', static::endpoint( $session['url'] ), [], [ 200, 404 ] );
		if ( 404 === $response['status'] ) {
			return $offset;
		}
		$next = $this->json( $response )['nextExpectedRanges'][0] ?? '';
		return '' === $next ? $offset : (int) $next;
	}

	protected function read_range( string $name, int $from, int $to ): string {
		$range    = [ 'Range' => "bytes={$from}-{$to}" ];
		$response = $this->api( 'GET', $this->item( $name ) . '/content', [ 'headers' => $range ], [ 200, 206, 302 ] );
		if ( 302 === $response['status'] ) {
			// Fetched without the token: it is a different host.
			$response = $this->http( 'GET', self::require_https( (string) $response['headers']['location'] ), [ 'headers' => $range ], [ 200, 206 ] );
		}
		return 200 === $response['status'] ? substr( $response['body'], $from, $to - $from + 1 ) : $response['body'];
	}
}
