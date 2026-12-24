<?php
namespace GemOffload\Backups\Destinations;

use GemOffload\Backups\BackupException;
use GemOffload\Backups\Workspace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A folder on this server.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- streaming large files.
 */
final class Local extends Destination {

	public static function type(): string {
		return 'local';
	}

	public static function label(): string {
		return __( 'This server', 'gemoffload' );
	}

	public static function fields(): array {
		return [
			[
				'key'   => 'path',
				'label' => __( 'Folder (optional)', 'gemoffload' ),
				'type'  => 'text',
				'help'  => __( 'An absolute path, ideally outside the website. Empty uses a protected folder in wp-content. A copy here is lost if the server is.', 'gemoffload' ),
			],
		];
	}

	public function folder(): string {
		$path = untrailingslashit( wp_normalize_path( $this->setting( 'path' ) ) );
		if ( '' === $path ) {
			return Workspace::dir( 'local' );
		}
		if ( ! path_is_absolute( $path ) || false !== strpos( $path . '/', '/../' ) || false !== strpos( $path, '://' ) ) {
			throw new BackupException( __( 'The folder must be a plain absolute path.', 'gemoffload' ) );
		}
		if ( ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
			throw new BackupException( sprintf( /* translators: %s: folder */ __( 'Could not create the backup folder %s.', 'gemoffload' ), $path ) );
		}
		Workspace::guard( $path );
		return $path;
	}

	public function path_of( string $name ): string {
		return $this->folder() . '/' . basename( $name );
	}

	public function files(): array {
		$out = [];
		foreach ( (array) glob( $this->folder() . '/*--*' ) as $file ) {
			clearstatcache( true, $file );
			$out[ basename( $file ) ] = (int) filesize( $file );
		}
		return $out;
	}

	public function size( string $name ): ?int {
		$file = $this->path_of( $name );
		clearstatcache( true, $file );
		return is_file( $file ) ? (int) filesize( $file ) : null;
	}

	public function delete( array $names ): void {
		foreach ( $names as $name ) {
			$file = $this->path_of( $name );
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	protected function put_chunk( string $name, string $data, int $offset, int $total, array &$session ): void {
		$file = $this->path_of( $name );
		Workspace::resume_file( $file, $offset );
		if ( file_put_contents( $file, $data, FILE_APPEND ) !== strlen( $data ) ) {
			throw new BackupException( __( 'Could not write to disk. Check free disk space.', 'gemoffload' ) );
		}
		if ( 0 === $offset ) {
			@chmod( $file, 0600 );
		}
	}

	protected function read_range( string $name, int $from, int $to ): string {
		return (string) file_get_contents( $this->path_of( $name ), false, null, $from, $to - $from + 1 );
	}
}
