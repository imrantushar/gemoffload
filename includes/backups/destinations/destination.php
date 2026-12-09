<?php
namespace GemOffload\Backups\Destinations;

use GemOffload\Backups\BackupException;
use GemOffload\Backups\Workspace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A place backups are kept. Files are stored flat in one folder, and moved in
 * chunks, so a transfer resumes where the last slice stopped.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- streaming large files.
 */
abstract class Destination {

	protected string $id;
	protected array $settings;

	public function __construct( string $id, array $settings ) {
		$this->id       = $id;
		$this->settings = $settings;
	}

	abstract public static function type(): string;

	abstract public static function label(): string;

	/**
	 * Settings the admin fills in, used to draw the form.
	 * type: text | password | toggle | select.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	abstract public static function fields(): array;

	/** Setting keys that decide where secrets are sent. */
	protected static function address_fields(): array {
		return [];
	}

	public static function address_changed( array $old, array $new ): bool {
		foreach ( static::address_fields() as $key ) {
			if ( (string) ( $old[ $key ] ?? '' ) !== (string) ( $new[ $key ] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	public static function uses_oauth(): bool {
		return false;
	}

	/** '' when this server can use the destination, otherwise why not. */
	public static function unavailable(): string {
		return '';
	}

	/** @return array<string,int|null> file name => size, where the service reports it */
	abstract public function files(): array;

	/** @param string[] $names */
	abstract public function delete( array $names ): void;

	/** Bytes $from to $to (inclusive) of a stored file. */
	abstract protected function read_range( string $name, int $from, int $to ): string;

	/** Open an upload and return whatever later calls need. */
	protected function begin( string $name, int $total ): array {
		return [];
	}

	abstract protected function put_chunk( string $name, string $data, int $offset, int $total, array &$session ): void;

	protected function finish( string $name, int $total, array &$session ): void {}

	/** How much the service already holds of an interrupted upload. */
	protected function resume_offset( string $name, int $offset, int $total, array &$session ): int {
		return $offset;
	}

	protected function chunk_size( int $total ): int {
		return 8 * MB_IN_BYTES;
	}

	public function size( string $name ): ?int {
		$files = $this->files();
		return array_key_exists( $name, $files ) ? (int) $files[ $name ] : null;
	}

	/**
	 * Upload until the deadline; true once stored and its size confirmed.
	 */
	public function upload_step( string $local, string $name, array &$state, float $deadline ): bool {
		clearstatcache( true, $local );
		$total = (int) filesize( $local );
		$in    = fopen( $local, 'rb' );
		if ( ! $in ) {
			throw new BackupException( __( 'The file to upload is missing.', 'gemoffload' ) );
		}
		if ( ! isset( $state['offset'] ) ) {
			$state = [
				'offset'  => 0,
				'session' => $this->begin( $name, $total ),
			];
		} elseif ( $state['offset'] > 0 ) {
			$state['offset'] = $this->resume_offset( $name, $state['offset'], $total, $state['session'] );
		}
		$chunk = $this->chunk_size( $total );

		while ( $state['offset'] < $total ) {
			fseek( $in, $state['offset'] );
			$data = (string) fread( $in, (int) min( $chunk, $total - $state['offset'] ) );
			$this->put_chunk( $name, $data, $state['offset'], $total, $state['session'] );
			$state['offset'] += strlen( $data );
			if ( microtime( true ) > $deadline && $state['offset'] < $total ) {
				fclose( $in );
				return false;
			}
		}
		fclose( $in );
		$this->finish( $name, $total, $state['session'] );

		$stored = $this->size( $name );
		if ( $stored !== $total ) {
			throw new BackupException( sprintf( /* translators: 1: file, 2: bytes stored, 3: bytes sent */ __( '%1$s did not arrive intact: %2$s of %3$s bytes stored.', 'gemoffload' ), $name, null === $stored ? '0' : (string) $stored, (string) $total ) );
		}
		return true;
	}

	/**
	 * Download until the deadline; true when complete.
	 */
	public function download_step( string $name, string $local, array &$state, float $deadline ): bool {
		if ( ! isset( $state['total'] ) ) {
			$total = $this->size( $name );
			if ( null === $total ) {
				throw new BackupException( sprintf( /* translators: %s: file */ __( '%s is not at this destination.', 'gemoffload' ), $name ) );
			}
			$state = [
				'total' => $total,
				'size'  => 0,
			];
		}
		Workspace::resume_file( $local, (int) $state['size'] );
		$out = fopen( $local, 'ab' );
		if ( ! $out ) {
			throw new BackupException( __( 'Could not write the downloaded file.', 'gemoffload' ) );
		}
		while ( $state['size'] < $state['total'] ) {
			$to   = (int) min( $state['size'] + 8 * MB_IN_BYTES, $state['total'] ) - 1;
			$data = $this->read_range( $name, (int) $state['size'], $to );
			if ( strlen( $data ) !== $to - $state['size'] + 1 || fwrite( $out, $data ) !== strlen( $data ) ) {
				fclose( $out );
				throw new BackupException( sprintf( /* translators: %s: file */ __( 'The download of %s was incomplete.', 'gemoffload' ), $name ) );
			}
			$state['size'] += strlen( $data );
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		fclose( $out );
		return $state['size'] >= $state['total'];
	}

	/**
	 * Write, read back and delete a probe file.
	 *
	 * @throws BackupException
	 */
	public function test(): void {
		$name  = 'gemoffload-probe--' . strtolower( wp_generate_password( 10, false ) ) . '.txt';
		$local = Workspace::dir( 'tmp' ) . '/' . $name;
		$body  = 'GemOffload backup destination test ' . gmdate( 'c' );
		file_put_contents( $local, $body );
		try {
			$state = [];
			while ( ! $this->upload_step( $local, $name, $state, microtime( true ) + 30 ) ) {
				continue;
			}
			if ( $this->read_range( $name, 0, strlen( $body ) - 1 ) !== $body ) {
				throw new BackupException( __( 'The test file read back differently.', 'gemoffload' ) );
			}
			$this->probe( $name );
		} finally {
			wp_delete_file( $local );
			try {
				$this->delete( [ $name ] );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
	}

	/** Extra checks while the probe file exists. */
	protected function probe( string $name ): void {}

	protected function setting( string $key, string $default = '' ): string {
		$value = (string) ( $this->settings[ $key ] ?? '' );
		return '' !== $value ? $value : $default;
	}

	protected function required( string $key, string $label ): string {
		$value = $this->setting( $key );
		if ( '' === $value ) {
			throw new BackupException( sprintf( /* translators: %s: field name */ __( 'Fill in "%s".', 'gemoffload' ), $label ) );
		}
		return $value;
	}

	/** Passwords never travel unencrypted, except to this machine. */
	protected static function require_https( string $url ): string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) && ! in_array( $host, [ 'localhost', '127.0.0.1', '::1' ], true ) ) {
			throw new BackupException( __( 'The address must start with https://.', 'gemoffload' ) );
		}
		return $url;
	}

	/**
	 * An HTTP request that throws on failure.
	 *
	 * @param int[] $accept Status codes that count as success.
	 * @return array{status:int,headers:mixed,body:string}
	 */
	protected function http( string $method, string $url, array $args = [], array $accept = [ 200, 201, 202, 204, 206 ] ): array {
		$response = wp_remote_request(
			$url,
			array_merge(
				[
					'method'      => $method,
					'timeout'     => 120,
					'redirection' => 0,
				],
				$args
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new BackupException( static::label() . ': ' . $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );
		if ( ! in_array( $status, $accept, true ) ) {
			throw new BackupException( sprintf( '%s answered HTTP %d. %s', static::label(), $status, substr( wp_strip_all_tags( $body ), 0, 300 ) ), $status );
		}
		return [
			'status'  => $status,
			'headers' => wp_remote_retrieve_headers( $response ),
			'body'    => $body,
		];
	}
}
