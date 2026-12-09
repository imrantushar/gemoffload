<?php
namespace GemOffload\Backups\Destinations;

use GemOffload\Backups\BackupException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dropbox, best with an "App folder" app so only that folder is reachable.
 */
final class Dropbox extends Cloud {

	public static function type(): string {
		return 'dropbox';
	}

	public static function label(): string {
		return 'Dropbox';
	}

	public static function oauth(): array {
		return [
			'auth'  => 'https://www.dropbox.com/oauth2/authorize',
			'token' => 'https://api.dropboxapi.com/oauth2/token',
			'scope' => 'files.content.write files.content.read files.metadata.read',
			'extra' => [ 'token_access_type' => 'offline' ],
		];
	}

	private function path( string $name = '' ): string {
		$folder = $this->folder();
		return ( '' === $folder ? '' : '/' . $folder ) . ( '' === $name ? '' : '/' . $name );
	}

	private function rpc( string $call, array $body, array $accept = [ 200 ] ): array {
		return $this->api( 'POST', 'https://api.dropboxapi.com/2/' . $call, [
			'headers' => [ 'Content-Type' => 'application/json' ],
			'body'    => wp_json_encode( $body ),
		], $accept );
	}

	private function content( string $call, array $arg, string $data = '', array $accept = [ 200 ], array $headers = [] ): array {
		return $this->api( 'POST', 'https://content.dropboxapi.com/2/' . $call, [
			'headers' => $headers + [
				'Content-Type'    => 'application/octet-stream',
				'Dropbox-API-Arg' => wp_json_encode( $arg ),
			],
			'body'    => $data,
		], $accept );
	}

	public function files(): array {
		$response = $this->rpc( 'files/list_folder', [ 'path' => $this->path() ], [ 200, 409 ] );
		if ( 409 === $response['status'] ) {
			if ( false !== strpos( $response['body'], 'not_found' ) ) {
				return [];
			}
			throw new BackupException( 'Dropbox: ' . substr( $response['body'], 0, 200 ) );
		}
		$out  = [];
		$data = $this->json( $response );
		while ( true ) {
			foreach ( (array) ( $data['entries'] ?? [] ) as $entry ) {
				if ( 'file' === ( $entry['.tag'] ?? '' ) ) {
					$out[ $entry['name'] ] = (int) $entry['size'];
				}
			}
			if ( empty( $data['has_more'] ) ) {
				return $out;
			}
			$data = $this->json( $this->rpc( 'files/list_folder/continue', [ 'cursor' => $data['cursor'] ] ) );
		}
	}

	public function size( string $name ): ?int {
		$response = $this->rpc( 'files/get_metadata', [ 'path' => $this->path( $name ) ], [ 200, 409 ] );
		return 200 === $response['status'] ? (int) ( $this->json( $response )['size'] ?? 0 ) : null;
	}

	public function delete( array $names ): void {
		foreach ( $names as $name ) {
			$this->rpc( 'files/delete_v2', [ 'path' => $this->path( $name ) ], [ 200, 409 ] );
		}
	}

	protected function begin( string $name, int $total ): array {
		$data = $this->json( $this->content( 'files/upload_session/start', [ 'close' => false ] ) );
		if ( empty( $data['session_id'] ) ) {
			throw new BackupException( __( 'Dropbox did not open an upload.', 'gemoffload' ) );
		}
		return [ 'id' => $data['session_id'] ];
	}

	protected function put_chunk( string $name, string $data, int $offset, int $total, array &$session ): void {
		$response = $this->content( 'files/upload_session/append_v2', [
			'cursor' => [
				'session_id' => $session['id'],
				'offset'     => $offset,
			],
		], $data, [ 200, 409 ] );
		if ( 409 === $response['status'] ) {
			// Dropbox already has this chunk from an attempt whose answer was lost.
			$correct = $this->json( $response )['error']['correct_offset'] ?? null;
			if ( (int) $correct !== $offset + strlen( $data ) ) {
				throw new BackupException( 'Dropbox: ' . substr( $response['body'], 0, 200 ) );
			}
		}
	}

	protected function finish( string $name, int $total, array &$session ): void {
		$this->content( 'files/upload_session/finish', [
			'cursor' => [
				'session_id' => $session['id'],
				'offset'     => $total,
			],
			'commit' => [
				'path' => $this->path( $name ),
				'mode' => 'overwrite',
				'mute' => true,
			],
		] );
	}

	protected function read_range( string $name, int $from, int $to ): string {
		return $this->content( 'files/download', [ 'path' => $this->path( $name ) ], '', [ 200, 206 ], [
			'Range'        => "bytes={$from}-{$to}",
			'Content-Type' => 'text/plain; charset=utf-8',
		] )['body'];
	}
}
