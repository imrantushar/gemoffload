<?php
namespace GemOffload\Backups\Destinations;

use GemOffload\Backups\BackupException;
use GemOffload\Http\StorageException;
use GemOffload\Providers\Endpoint;
use GemOffload\Providers\S3CompatibleDriver;
use GemOffload\Security\Credentials;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Any S3-compatible service, with its own keys, so backups can live in another
 * account than the media.
 *
 * phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to JSON and logs, never raw HTML.
 */
class S3 extends Destination {

	private ?S3CompatibleDriver $driver = null;

	public static function type(): string {
		return 's3';
	}

	public static function label(): string {
		return __( 'S3-compatible storage', 'gemoffload' );
	}

	public static function fields(): array {
		return [
			[
				'key'     => 'provider',
				'label'   => __( 'Service', 'gemoffload' ),
				'type'    => 'select',
				'default' => 'aws',
				'options' => [
					'aws'     => 'Amazon S3',
					'r2'      => 'Cloudflare R2',
					'b2'      => 'Backblaze B2',
					'wasabi'  => 'Wasabi',
					'spaces'  => 'DigitalOcean Spaces',
					'gcs'     => 'Google Cloud Storage (HMAC keys)',
					'custom'  => __( 'Other (MinIO and compatible)', 'gemoffload' ),
				],
			],
			[
				'key'   => 'region',
				'label' => __( 'Region', 'gemoffload' ),
				'type'  => 'text',
				'help'  => __( 'For example us-east-1. Not needed for R2 or Google.', 'gemoffload' ),
			],
			[
				'key'   => 'endpoint',
				'label' => __( 'Endpoint address', 'gemoffload' ),
				'type'  => 'text',
				'help'  => __( 'Needed for R2 (https://ACCOUNT.r2.cloudflarestorage.com) and "Other".', 'gemoffload' ),
			],
			[
				'key'   => 'bucket',
				'label' => __( 'Private bucket', 'gemoffload' ),
				'type'  => 'text',
			],
			[
				'key'     => 'folder',
				'label'   => __( 'Folder', 'gemoffload' ),
				'type'    => 'text',
				'default' => 'backups',
			],
			[
				'key'   => 'access_key',
				'label' => __( 'Access key ID', 'gemoffload' ),
				'type'  => 'text',
			],
			[
				'key'    => 'secret_key',
				'label'  => __( 'Secret access key', 'gemoffload' ),
				'type'   => 'password',
				'secret' => true,
			],
			[
				'key'     => 'path_style',
				'label'   => __( 'Path-style addresses', 'gemoffload' ),
				'type'    => 'toggle',
				'default' => false,
			],
		];
	}

	protected static function address_fields(): array {
		return [ 'provider', 'endpoint', 'region' ];
	}

	protected function bucket(): string {
		return $this->required( 'bucket', __( 'Private bucket', 'gemoffload' ) );
	}

	protected function prefix(): string {
		$folder = trim( $this->setting( 'folder', 'backups' ), '/' );
		return '' === $folder ? '' : $folder . '/';
	}

	protected function make_driver(): S3CompatibleDriver {
		$provider = $this->setting( 'provider', 'aws' );
		$region   = $this->setting( 'region' );
		$url      = $this->setting( 'endpoint' );
		$path     = ! empty( $this->settings['path_style'] );

		if ( '' === $url ) {
			$need = function () use ( $region ) {
				if ( ! preg_match( '/^[a-z0-9-]+$/', $region ) ) {
					throw new BackupException( __( 'Enter the bucket\'s region.', 'gemoffload' ) );
				}
				return $region;
			};
			switch ( $provider ) {
				case 'aws':
					$url = 'https://s3.' . $need() . '.amazonaws.com';
					break;
				case 'b2':
					$url = 'https://s3.' . $need() . '.backblazeb2.com';
					break;
				case 'wasabi':
					$url = 'https://s3.' . $need() . '.wasabisys.com';
					break;
				case 'spaces':
					$url = 'https://' . $need() . '.digitaloceanspaces.com';
					break;
				case 'gcs':
					$url = 'https://storage.googleapis.com';
					break;
				default:
					throw new BackupException( __( 'Enter the endpoint address.', 'gemoffload' ) );
			}
		}
		if ( in_array( $provider, [ 'r2', 'gcs' ], true ) ) {
			$region = 'auto';
			$path   = true;
		}

		return new S3CompatibleDriver(
			new Endpoint( [
				'url'        => self::require_https( $url ),
				'region'     => '' !== $region ? $region : 'us-east-1',
				'path_style' => $path,
			] ),
			new Credentials( $this->required( 'access_key', __( 'Access key ID', 'gemoffload' ) ), $this->required( 'secret_key', __( 'Secret access key', 'gemoffload' ) ) )
		);
	}

	protected function driver(): S3CompatibleDriver {
		if ( null === $this->driver ) {
			$this->driver = $this->make_driver();
		}
		return $this->driver;
	}

	/** Provider errors become backup errors. */
	private function guard( callable $call ) {
		try {
			return $call();
		} catch ( StorageException $e ) {
			throw new BackupException( static::label() . ': ' . $e->getMessage() . ' ' . $e->hint() );
		}
	}

	protected function chunk_size( int $total ): int {
		return (int) max( 16 * MB_IN_BYTES, ceil( $total / 10000 ) );
	}

	protected function begin( string $name, int $total ): array {
		if ( $total <= $this->chunk_size( $total ) ) {
			return [];
		}
		return $this->guard( function () use ( $name ) {
			return [
				'upload' => $this->driver()->multipart_start( $this->bucket(), $this->prefix() . $name, [ 'content-type' => 'application/octet-stream' ] ),
				'parts'  => [],
			];
		} );
	}

	protected function put_chunk( string $name, string $data, int $offset, int $total, array &$session ): void {
		$this->guard( function () use ( $name, $data, $offset, $total, &$session ) {
			if ( empty( $session['upload'] ) ) {
				$this->driver()->put_string( $this->bucket(), $this->prefix() . $name, $data, [ 'content-type' => 'application/octet-stream' ] );
				return;
			}
			$number                      = (int) ( $offset / $this->chunk_size( $total ) ) + 1;
			$session['parts'][ $number ] = $this->driver()->multipart_part( $this->bucket(), $this->prefix() . $name, $session['upload'], $number, $data );
		} );
	}

	protected function finish( string $name, int $total, array &$session ): void {
		if ( ! empty( $session['upload'] ) ) {
			$this->guard( function () use ( $name, &$session ) {
				$this->driver()->multipart_finish( $this->bucket(), $this->prefix() . $name, $session['upload'], $session['parts'] );
			} );
		}
	}

	public function size( string $name ): ?int {
		return $this->guard( function () use ( $name ) {
			$head = $this->driver()->head( $this->bucket(), $this->prefix() . $name );
			return $head ? $head->size : null;
		} );
	}

	public function files(): array {
		return $this->guard( function () {
			$out   = [];
			$token = null;
			do {
				$page = $this->driver()->list( $this->bucket(), $this->prefix(), $token );
				foreach ( $page['objects'] as $object ) {
					$name = substr( $object->key, strlen( $this->prefix() ) );
					if ( false === strpos( $name, '/' ) ) {
						$out[ $name ] = $object->size;
					}
				}
				$token = $page['next_token'];
			} while ( $token );
			return $out;
		} );
	}

	public function delete( array $names ): void {
		$this->guard( function () use ( $names ) {
			$keys   = array_map( function ( $name ) {
				return $this->prefix() . $name;
			}, $names );
			$result = $this->driver()->delete_many( $this->bucket(), $keys );
			if ( $result['errors'] ) {
				throw new BackupException( (string) reset( $result['errors'] ) );
			}
		} );
	}

	protected function read_range( string $name, int $from, int $to ): string {
		return $this->guard( function () use ( $name, $from, $to ) {
			return $this->driver()->get_range( $this->bucket(), $this->prefix() . $name, $from, $to );
		} );
	}

	/** A bucket anyone can read would publish every backup. */
	protected function probe( string $name ): void {
		list( $host, $path ) = $this->driver()->endpoint()->locate( $this->bucket(), Endpoint::encode_key( $this->prefix() . $name ) );
		$response            = wp_remote_get( $this->driver()->endpoint()->scheme() . '://' . $host . $path, [
			'timeout'     => 20,
			'redirection' => 0,
		] );
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			throw new BackupException( __( 'This bucket is publicly readable: anyone could download your backups. Make it private first.', 'gemoffload' ) );
		}
	}
}
