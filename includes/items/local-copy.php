<?php
namespace GemOffload\Items;

use GemOffload\Http\StorageException;
use GemOffload\Jobs\DownloadBackJob;
use GemOffload\Manager;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hands code a readable file after the local copy was removed.
 *
 * A public file goes back where it was. A private one is downloaded into a
 * folder outside uploads with an unguessable name, so reading it never makes
 * it reachable at its old address; the daily cleanup empties the folder.
 */
final class LocalCopy {

	/**
	 * @return string|WP_Error
	 */
	public static function path( Item $item ) {
		if ( '' !== $item->local_path && is_readable( $item->local_path ) ) {
			return $item->local_path;
		}
		if ( ! Manager::available() ) {
			return new WP_Error( 'gemoffload_unavailable', __( 'Cloud storage is not configured.', 'gemoffload' ) );
		}
		if ( ! $item->is_synced() ) {
			return new WP_Error( 'gemoffload_not_synced', __( 'This file has not finished uploading.', 'gemoffload' ) );
		}

		if ( ! $item->is_private() && '' !== $item->local_path ) {
			return DownloadBackJob::restore( $item, true )
				? $item->local_path
				: new WP_Error( 'gemoffload_download_failed', __( 'The file could not be fetched from storage.', 'gemoffload' ) );
		}

		$folder = self::folder() . $item->id . '-' . substr( md5( $item->object_key . '|' . $item->etag ), 0, 12 ) . '/';
		$target = $folder . sanitize_file_name( $item->filename() );

		if ( is_file( $target ) && (int) filesize( $target ) === $item->size_bytes ) {
			return $target;
		}

		try {
			Manager::driver()->get( $item->bucket, $item->object_key, $target );
		} catch ( StorageException $e ) {
			return Manager::to_wp_error( $e );
		}

		return $target;
	}

	/**
	 * The stored object a temporary copy was made from, or null for any other
	 * path.
	 */
	public static function item_for_path( string $path ): ?Item {
		$folder = wp_normalize_path( self::folder() );
		$path   = wp_normalize_path( $path );
		if ( 0 !== strpos( $path, $folder ) || ! preg_match( '#^(\d+)-[a-f0-9]{12}/[^/]+$#', substr( $path, strlen( $folder ) ), $m ) ) {
			return null;
		}
		return ItemRepository::find( (int) $m[1] );
	}

	/**
	 * The temporary folder, created on first use.
	 */
	public static function folder(): string {
		$folder = trailingslashit( get_temp_dir() ) . 'gemoffload-' . substr( wp_hash( 'gemoffload-local-copy', 'nonce' ), 0, 20 ) . '/';

		if ( ! is_dir( $folder ) && wp_mkdir_p( $folder ) ) {
			// Some hosts keep the temporary folder inside the web root.
			// phpcs:disable WordPress.WP.AlternativeFunctions -- two tiny guard files.
			@chmod( $folder, 0700 );
			file_put_contents( $folder . '.htaccess', "Require all denied\nDeny from all\n" );
			file_put_contents( $folder . 'index.php', "<?php\n" );
			// phpcs:enable WordPress.WP.AlternativeFunctions
		}

		return $folder;
	}

	/**
	 * Delete copies older than $age seconds.
	 */
	public static function purge( int $age ): void {
		foreach ( (array) glob( self::folder() . '*', GLOB_ONLYDIR ) as $dir ) {
			if ( (int) filemtime( $dir ) > time() - $age ) {
				continue;
			}
			foreach ( (array) glob( $dir . '/*' ) as $file ) {
				wp_delete_file( $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own empty folder.
			@rmdir( $dir );
		}
	}
}
