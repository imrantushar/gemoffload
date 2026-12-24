<?php
namespace GemOffload\Media;

use GemOffload\Jobs\Queue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Image optimisers (EWWW Image Optimizer, Imagify, Modern Image Formats)
 * rewrite images and add WebP or AVIF copies next to them, often after the
 * upload has finished. Those copies are stored beside their originals, and
 * server copies wait until the optimiser has had its turn.
 */
final class Optimizers {

	/** Set once an optimiser reports it has finished an attachment. */
	const DONE_META = '_gemoffload_optimized';

	/** How long local files wait for an optimiser that never reports back. */
	const WAIT = HOUR_IN_SECONDS;

	/** @var array<int,true> */
	private static array $finished = [];

	public static function init(): void {
		add_action( 'ewww_image_optimizer_after_optimize_attachment', [ self::class, 'ewww_finished' ], 10, 1 );
		add_action( 'imagify_after_optimize', [ self::class, 'imagify_finished' ], 10, 2 );
		add_filter( 'webp_allowed_urls', [ self::class, 'allow_cloud_urls' ] );
	}

	public static function active(): bool {
		$active = defined( 'EWWW_IMAGE_OPTIMIZER_VERSION' ) || function_exists( 'ewww_image_optimizer' ) || defined( 'IMAGIFY_VERSION' );

		/**
		 * Filters whether a plugin that rewrites images after upload is active.
		 *
		 * @param bool $active
		 */
		return (bool) apply_filters( 'gemoffload/optimizer_active', $active );
	}

	/**
	 * Whether local copies should still wait for an optimiser.
	 */
	public static function busy( int $attachment_id ): bool {
		return self::active()
			&& wp_attachment_is_image( $attachment_id )
			&& ! get_post_meta( $attachment_id, self::DONE_META, true )
			&& (int) get_post_time( 'U', true, $attachment_id ) > time() - self::WAIT;
	}

	public static function ewww_finished( $attachment_id ): void {
		self::finished( (int) $attachment_id );
	}

	public static function imagify_finished( $process, $item = [] ): void {
		self::finished( (int) ( is_array( $item ) ? ( $item['id'] ?? 0 ) : 0 ) );
	}

	/**
	 * Sorted out at the end of the request: an optimiser can report back while
	 * WordPress is still writing the image's metadata.
	 */
	public static function finished( int $attachment_id ): void {
		if ( ! $attachment_id || 'attachment' !== get_post_type( $attachment_id ) ) {
			return;
		}
		update_post_meta( $attachment_id, self::DONE_META, time() );
		if ( ! self::$finished ) {
			add_action( 'shutdown', [ self::class, 'sync_finished' ], 4 );
		}
		self::$finished[ $attachment_id ] = true;
	}

	public static function sync_finished(): void {
		foreach ( array_keys( self::$finished ) as $id ) {
			if ( MediaHooks::offload_enabled() ) {
				MediaHooks::sync_attachment( $id );
				Queue::enqueue( Queue::REMOVE_LOCAL, [ $id ], 60 );
			}
		}
		self::$finished = [];
	}

	/**
	 * WebP and AVIF copies that exist for a file.
	 *
	 * @param string $relative Path of the source file, relative to uploads.
	 * @return string[] Paths relative to uploads.
	 */
	public static function sidecars( string $relative ): array {
		$basedir = trailingslashit( wp_get_upload_dir()['basedir'] );
		$found   = [];

		// The appended form (photo.jpg.webp) can only belong to this file.
		foreach ( [ '.webp', '.avif' ] as $extension ) {
			if ( is_file( $basedir . $relative . $extension ) ) {
				$found[] = $relative . $extension;
			}
		}

		// EWWW can also swap the extension (photo.webp). That name might be an
		// upload of its own, which must never be treated as a copy.
		if ( function_exists( 'ewww_image_optimizer_get_webp_path' ) ) {
			$path = wp_normalize_path( (string) ewww_image_optimizer_get_webp_path( $basedir . $relative ) );
			$base = wp_normalize_path( $basedir );
			if ( 0 === strpos( $path, $base ) && is_file( $path ) ) {
				$other = substr( $path, strlen( $base ) );
				if ( $other !== $relative && ! in_array( $other, $found, true ) && ! self::is_own_upload( $other ) ) {
					$found[] = $other;
				}
			}
		}

		/**
		 * Filters the extra files stored alongside a media file.
		 *
		 * @param string[] $found    Paths relative to uploads.
		 * @param string   $relative The source file.
		 */
		return (array) apply_filters( 'gemoffload/sidecar_files', $found, $relative );
	}

	/** EWWW's page rewriting only offers WebP for addresses it is told about. */
	public static function allow_cloud_urls( $urls ) {
		$base = \GemOffload\Manager::available() ? \GemOffload\Manager::public_base_url( (string) \GemOffload\Settings::value( 'buckets.public.name', '' ) ) : null;
		if ( is_array( $urls ) && $base ) {
			$urls[] = trailingslashit( $base );
		}
		return $urls;
	}

	private static function is_own_upload( string $relative ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one exact meta lookup.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $relative ) );
	}
}
