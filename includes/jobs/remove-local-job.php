<?php
namespace GemOffload\Jobs;

use GemOffload\Contexts;
use GemOffload\Items\Fingerprint;
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Manager;
use GemOffload\Media\MediaHooks;
use GemOffload\Media\OldAddress;
use GemOffload\Media\Optimizers;
use GemOffload\Ref;
use GemOffload\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Offload mode: delete local copies once every variant of an attachment is
 * synced and verified. Never runs before a verified upload.
 *
 *  remove_sizes  generated sizes only; originals stay as a backup.
 *  remove_all    every file; originals come back on demand.
 */
final class RemoveLocalJob {

	public static function run( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;
		$items         = ItemRepository::for_source( 'attachment', $attachment_id, true );

		if ( empty( $items ) ) {
			return;
		}

		$level = self::level_for( $items );
		if ( 'keep' === $level ) {
			return;
		}

		// An optimiser still has to read these files. Private ones don't wait:
		// on the server they can be downloaded by anyone who knows the address.
		$private = (bool) array_filter( $items, function ( Item $item ) {
			return $item->is_private();
		} );
		if ( ! $private && Optimizers::busy( $attachment_id ) ) {
			Queue::enqueue( Queue::REMOVE_LOCAL, [ $attachment_id ], 10 * MINUTE_IN_SECONDS );
			return;
		}

		foreach ( $items as $item ) {
			if ( ! $item->is_synced() ) {
				return; // Wait until everything is in the bucket.
			}
		}

		$removable = self::removable( $items, $level );

		// A file rewritten since its upload is the only copy of that content:
		// upload it first. The finished upload brings this job back.
		foreach ( $removable as $item ) {
			if ( Fingerprint::changed( $item ) ) {
				MediaHooks::sync_attachment( $attachment_id );
				return;
			}
		}

		foreach ( $removable as $item ) {
			if ( 'removed' !== $item->local_state ) {
				self::remove( $item );
			}
		}
	}

	/**
	 * One file a product stores outside the media library, for a context that
	 * asked for its local copy to be removed.
	 */
	public static function run_item( $item_id ): void {
		$item = ItemRepository::find( (int) $item_id );
		if ( ! $item || ! self::removes_local( $item ) || ! $item->is_synced() || 'removed' === $item->local_state || ! empty( $item->meta['kept_local'] ) ) {
			return;
		}

		if ( Fingerprint::changed( $item ) ) {
			Manager::upload( $item->local_path, Ref::of( $item->source_type, $item->source_id ), [
				'variant'    => $item->variant,
				'visibility' => $item->visibility,
				'filename'   => $item->filename(),
			] );
			return;
		}

		// Only ever delete inside uploads, wherever the path claims to be.
		$real    = realpath( $item->local_path );
		$uploads = realpath( wp_get_upload_dir()['basedir'] );
		if ( ! $real || ! $uploads || 0 !== strpos( wp_normalize_path( $real ), trailingslashit( wp_normalize_path( $uploads ) ) ) ) {
			return;
		}

		// Removing the file must not break the address the product saved.
		$context = Contexts::get( $item->source_type );
		if ( ! empty( $context['keep_address'] ) && ! OldAddress::works( (string) pathinfo( $item->local_path, PATHINFO_EXTENSION ) ) ) {
			return;
		}

		self::remove( $item );
	}

	public static function removes_local( Item $item ): bool {
		if ( 'attachment' === $item->source_type ) {
			return false;
		}
		$context = Contexts::get( $item->source_type );
		return $context && $context['enabled'] && ! empty( $context['remove_local'] ) && ( $item->is_private() || ! empty( $context['remove_public'] ) );
	}

	private static function remove( Item $item ): void {
		if ( '' !== $item->local_path && file_exists( $item->local_path ) ) {
			wp_delete_file( $item->local_path );
		}
		if ( ! file_exists( $item->local_path ) ) {
			$meta = $item->meta;
			unset( $meta['restored_at'] );
			ItemRepository::update( $item->id, [
				'local_state' => 'removed',
				'meta'        => $meta,
			] );
		}
	}

	/**
	 * A private file left in uploads would stay publicly downloadable from
	 * this server, so private attachments are always fully offloaded.
	 *
	 * @param Item[] $items
	 */
	public static function level_for( array $items ): string {
		foreach ( $items as $item ) {
			if ( $item->is_private() ) {
				return 'remove_all';
			}
		}
		return (string) Settings::value( 'media.local_files', 'keep' );
	}

	/**
	 * @param Item[] $items
	 * @return Item[]
	 */
	public static function removable( array $items, string $level ): array {
		if ( 'remove_all' === $level ) {
			return array_values( $items );
		}

		return array_values( array_filter( $items, function ( Item $item ) {
			return 0 !== strpos( $item->variant, 'backup:' ) && ! in_array( strtok( $item->variant, '+' ), [ 'original', 'original_image' ], true );
		} ) );
	}
}
