<?php
namespace GemOffload\Backups\Destinations;

use GemOffload\Backups\BackupException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Google Drive, limited to the files this app creates (drive.file scope).
 */
final class GoogleDrive extends Cloud {

	private string $folder_id = '';

	public static function type(): string {
		return 'gdrive';
	}

	public static function label(): string {
		return 'Google Drive';
	}

	public static function oauth(): array {
		return [
			'auth'  => 'https://accounts.google.com/o/oauth2/v2/auth',
			'token' => 'https://oauth2.googleapis.com/token',
			'scope' => 'https://www.googleapis.com/auth/drive.file',
			'extra' => [
				'access_type' => 'offline',
				'prompt'      => 'consent',
			],
		];
	}

	private static function quote( string $value ): string {
		return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $value ) . "'";
	}

	private function search( string $query ): array {
		$files = [];
		$page  = '';
		do {
			$data  = $this->json( $this->api( 'GET', 'https://www.googleapis.com/drive/v3/files?' . http_build_query( array_filter( [
				'q'         => $query,
				'fields'    => 'nextPageToken,files(id,name,size)',
				'pageSize'  => 1000,
				'pageToken' => $page,
			] ) ) ) );
			$files = array_merge( $files, (array) ( $data['files'] ?? [] ) );
			$page  = (string) ( $data['nextPageToken'] ?? '' );
		} while ( '' !== $page );
		return $files;
	}

	private function folder_id(): string {
		if ( '' === $this->folder_id ) {
			$found = $this->search( 'name = ' . self::quote( $this->folder() ) . " and mimeType = 'application/vnd.google-apps.folder' and trashed = false" );
			if ( $found ) {
				$this->folder_id = (string) $found[0]['id'];
			} else {
				$made            = $this->json( $this->api( 'POST', 'https://www.googleapis.com/drive/v3/files', [
					'headers' => [ 'Content-Type' => 'application/json' ],
					'body'    => wp_json_encode( [
						'name'     => $this->folder(),
						'mimeType' => 'application/vnd.google-apps.folder',
					] ),
				] ) );
				$this->folder_id = (string) ( $made['id'] ?? '' );
			}
			if ( '' === $this->folder_id ) {
				throw new BackupException( __( 'Could not create the folder in Google Drive.', 'gemoffload' ) );
			}
		}
		return $this->folder_id;
	}

	private function find( string $name ): array {
		return $this->search( 'name = ' . self::quote( $name ) . ' and ' . self::quote( $this->folder_id() ) . ' in parents and trashed = false' );
	}

	public function files(): array {
		$out = [];
		foreach ( $this->search( self::quote( $this->folder_id() ) . ' in parents and trashed = false' ) as $file ) {
			$out[ $file['name'] ] = (int) ( $file['size'] ?? 0 );
		}
		return $out;
	}

	public function size( string $name ): ?int {
		$found = $this->find( $name );
		return $found ? (int) ( $found[0]['size'] ?? 0 ) : null;
	}

	public function delete( array $names ): void {
		foreach ( $names as $name ) {
			foreach ( $this->find( $name ) as $file ) {
				$this->api( 'DELETE', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $file['id'] ), [], [ 200, 204, 404 ] );
			}
		}
	}

	protected function begin( string $name, int $total ): array {
		$this->delete( [ $name ] );
		$response = $this->api( 'POST', 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable', [
			'headers' => [
				'Content-Type'            => 'application/json; charset=UTF-8',
				'X-Upload-Content-Length' => (string) $total,
			],
			'body'    => wp_json_encode( [
				'name'    => $name,
				'parents' => [ $this->folder_id() ],
			] ),
		] );
		$url      = (string) ( $response['headers']['location'] ?? '' );
		if ( '' === $url ) {
			throw new BackupException( __( 'Google Drive did not open an upload.', 'gemoffload' ) );
		}
		return [ 'url' => $url ];
	}

	protected function put_chunk( string $name, string $data, int $offset, int $total, array &$session ): void {
		$this->api( 'PUT', $session['url'], [
			'headers' => [ 'Content-Range' => sprintf( 'bytes %d-%d/%d', $offset, $offset + strlen( $data ) - 1, $total ) ],
			'body'    => $data,
		], [ 200, 201, 308 ] );
	}

	protected function resume_offset( string $name, int $offset, int $total, array &$session ): int {
		$response = $this->api( 'PUT', $session['url'], [
			'headers' => [
				'Content-Range'  => 'bytes */' . $total,
				'Content-Length' => '0',
			],
		], [ 200, 201, 308 ] );
		if ( 308 !== $response['status'] ) {
			return $total;
		}
		return preg_match( '/-(\d+)$/', (string) ( $response['headers']['range'] ?? '' ), $m ) ? (int) $m[1] + 1 : 0;
	}

	protected function read_range( string $name, int $from, int $to ): string {
		$found = $this->find( $name );
		if ( ! $found ) {
			throw new BackupException( sprintf( /* translators: %s: file */ __( '%s is not at this destination.', 'gemoffload' ), $name ) );
		}
		return $this->api( 'GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $found[0]['id'] ) . '?alt=media', [ 'headers' => [ 'Range' => "bytes={$from}-{$to}" ] ], [ 200, 206 ] )['body'];
	}
}
