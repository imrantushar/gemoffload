<?php
namespace GemOffload\Items;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells whether a local file is still the one that was uploaded. Optimisers,
 * thumbnail regeneration and "replace media" rewrite files under the same
 * name; the cloud copy must follow.
 */
final class Fingerprint {

	/**
	 * @return array{md5:string,mtime:int}
	 */
	public static function of( string $path ): array {
		clearstatcache( true, $path );
		return [
			'md5'   => (string) md5_file( $path ),
			'mtime' => (int) filemtime( $path ),
		];
	}

	/**
	 * Whether the file on disk differs from the stored object. False when
	 * there is no file to compare.
	 */
	public static function changed( Item $item ): bool {
		$path = $item->local_path;
		if ( '' === $path ) {
			return false;
		}
		clearstatcache( true, $path );
		if ( ! is_file( $path ) ) {
			return false;
		}
		if ( (int) filesize( $path ) !== $item->size_bytes ) {
			return true;
		}

		$source = $item->meta['source'] ?? null;
		if ( is_array( $source ) && ! empty( $source['md5'] ) ) {
			// Untouched since the upload: no need to read it.
			if ( (int) filemtime( $path ) === (int) ( $source['mtime'] ?? 0 ) ) {
				return false;
			}
			return md5_file( $path ) !== $source['md5'];
		}

		// Uploaded by an older version: a single-part ETag is the file's MD5.
		if ( preg_match( '/^[a-f0-9]{32}$/i', $item->etag ) ) {
			return md5_file( $path ) !== strtolower( $item->etag );
		}

		return false;
	}
}
