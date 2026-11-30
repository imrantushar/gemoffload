<?php
namespace GemOffload\Jobs;

use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Daily: abort multipart uploads older than 24 hours, unstick rows a dead
 * worker left in "uploading", remove files that were brought back on demand
 * when Offload mode says they shouldn't be local, and queue again any
 * unfinished work that has nothing waiting for it.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table.
 */
final class CleanupJob {

	public static function run(): void {
		if ( ! Manager::available() ) {
			return;
		}

		\GemOffload\Security\BucketCheck::refresh();
		\GemOffload\Items\LocalCopy::purge( DAY_IN_SECONDS );

		global $wpdb;
		$table = ItemRepository::table();

		// Rows stuck in "uploading" for over an hour: the worker died.
		$stuck = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = %s AND updated_at < %s LIMIT 500", $table, Item::UPLOADING, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
		foreach ( array_map( 'intval', (array) $stuck ) as $id ) {
			$item = ItemRepository::find( $id );
			if ( ! $item ) {
				continue;
			}
			$started = (int) ( $item->meta['multipart_started'] ?? 0 );
			if ( $started && $started < time() - DAY_IN_SECONDS ) {
				self::abort_multipart( $item );
			}
			ItemRepository::update( $id, [ 'status' => Item::PENDING ] );
			Queue::enqueue( Queue::UPLOAD, [ $id ] );
		}

		// Multipart uploads abandoned by failed rows.
		$abandoned = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = %s AND meta LIKE %s LIMIT 500", $table, Item::FAILED, '%"upload_id"%' ) );
		foreach ( array_map( 'intval', (array) $abandoned ) as $id ) {
			$item = ItemRepository::find( $id );
			if ( $item ) {
				self::abort_multipart( $item );
			}
		}

		// Files downloaded on demand more than a day ago. RemoveLocalJob
		// decides per attachment (private ones always go).
		$restored      = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE source_type = 'attachment' AND status = %s AND local_state = 'present' AND meta LIKE %s LIMIT 500", $table, Item::SYNCED, '%"restored_at"%' ) );
		$by_attachment = [];
		foreach ( (array) $restored as $row ) {
			$item = Item::from_row( $row );
			if ( (int) ( $item->meta['restored_at'] ?? 0 ) < time() - DAY_IN_SECONDS ) {
				$by_attachment[ $item->source_id ] = true;
			}
		}
		foreach ( array_keys( $by_attachment ) as $attachment_id ) {
			RemoveLocalJob::run( $attachment_id );
		}

		// Product files saved in ways no hook saw (imports, direct edits).
		\GemOffload\Integrations\Integrations::schedule_reconcile();

		self::resume_unfinished();
	}

	/**
	 * Work whose next action was lost (a worker that died, storage switched
	 * off mid-run). Queueing never doubles an action that is already waiting.
	 */
	private static function resume_unfinished(): void {
		if ( ItemRepository::ids_with_status( Item::DELETING, 1 ) ) {
			Queue::enqueue( Queue::DELETE );
		}
		if ( ItemRepository::ids_with_status( Item::PENDING, 1 ) ) {
			Queue::enqueue( Queue::REQUEUE, [ 'pending' ] );
		}
		if ( 'running' === MigrateJob::state()['status'] ) {
			Queue::enqueue( Queue::MIGRATE );
		}
		if ( 'running' === DownloadBackJob::state()['status'] ) {
			Queue::enqueue( Queue::DOWNLOAD_BACK );
		}
	}

	private static function abort_multipart( Item $item ): void {
		$upload_id = $item->meta['upload_id'] ?? '';
		if ( ! $upload_id ) {
			return;
		}
		try {
			Manager::driver()->multipart_abort( $item->bucket, $item->object_key, $upload_id );
		} catch ( \Throwable $e ) {
			return;
		}
		$meta = $item->meta;
		unset( $meta['upload_id'], $meta['parts'], $meta['part_size'], $meta['multipart_started'] );
		ItemRepository::update( $item->id, [ 'meta' => $meta ] );
	}
}
