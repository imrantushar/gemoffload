<?php
namespace GemOffload;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds object keys from a context's path template.
 *
 * Public media mirrors the uploads layout ({prefix}/2026/10/photo.jpg), so a
 * CDN URL reads like the local one. Private files get a random segment: the
 * signature protects them, the random part just stops names leaking through
 * logs and referrers.
 */
final class Keys {

	public static function build( string $template, array $vars ): string {
		$filename = sanitize_file_name( $vars['filename'] ?? '' );
		$time     = isset( $vars['time'] ) ? (int) $vars['time'] : time();

		$replacements = [
			'{prefix}'   => trim( (string) ( $vars['prefix'] ?? Settings::value( 'path_prefix', '' ) ), '/' ),
			'{file}'     => ltrim( (string) ( $vars['file'] ?? $filename ), '/' ),
			'{Y}'        => gmdate( 'Y', $time ),
			'{m}'        => gmdate( 'm', $time ),
			'{uuid}'     => $vars['uuid'] ?? str_replace( '-', '', wp_generate_uuid4() ),
			'{filename}' => $filename,
			'{context}'  => str_replace( '.', '-', (string) ( $vars['context'] ?? '' ) ),
			'{id}'       => (string) ( $vars['id'] ?? '' ),
		];

		$key = strtr( $template, $replacements );
		$key = preg_replace( '#/+#', '/', $key );

		// Changed content under a template without {uuid}: a folder named after
		// the content keeps the new object apart from the old one.
		$revision = (string) preg_replace( '/[^a-f0-9]/', '', (string) ( $vars['revision'] ?? '' ) );
		if ( '' !== $revision ) {
			$cut = strrpos( $key, '/' );
			$key = false === $cut ? $revision . '/' . $key : substr( $key, 0, $cut ) . '/' . $revision . substr( $key, $cut );
		}

		/**
		 * Filters an object key before it is stored.
		 *
		 * @param string $key  The key.
		 * @param array  $vars Template variables (context, id, filename, file).
		 */
		return ltrim( (string) apply_filters( 'gemoffload/object_key', $key, $vars ), '/' );
	}

	/**
	 * The revision for a changed file: part of its checksum, or '' when the
	 * template already gets a fresh {uuid}.
	 */
	public static function revision( string $template, string $path ): string {
		return false === strpos( $template, '{uuid}' ) ? substr( (string) md5_file( $path ), 0, 10 ) : '';
	}

	/**
	 * The folder a public file's key starts with: kept from what is already
	 * stored, so that choosing another folder never moves a stored file.
	 *
	 * @param Items\Item[] $stored What is stored for the same source.
	 */
	public static function prefix_of( array $stored ): string {
		foreach ( $stored as $item ) {
			if ( $item && ! $item->is_private() ) {
				// Stored before folders could be chosen: the automatic one.
				return (string) ( $item->meta['prefix'] ?? Settings::automatic_path_prefix() );
			}
		}
		return Settings::path_prefix();
	}

	/**
	 * The revision for a key that is being built. A changed file gets a new
	 * one; a stored public file keeps its own; a new one gets one when every
	 * upload is versioned.
	 *
	 * @param Items\Item|null $item What is stored for this file now.
	 */
	public static function revision_for( string $template, string $path, $item, bool $changed ): string {
		if ( $changed ) {
			return self::revision( $template, $path );
		}
		if ( $item && ! $item->is_private() ) {
			return (string) ( $item->meta['revision'] ?? '' );
		}
		return Settings::versions_files() && is_readable( $path ) ? self::revision( $template, $path ) : '';
	}

	/**
	 * The path of a file relative to the uploads base directory, or '' when it
	 * lives outside uploads.
	 */
	public static function relative_to_uploads( string $path ): string {
		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$path    = wp_normalize_path( $path );

		return 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : '';
	}
}
