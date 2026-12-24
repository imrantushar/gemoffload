<?php
namespace GemOffload\Admin;

use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Manager;
use GemOffload\Media\MediaHooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-file controls in the media library: offload one file or several now,
 * retry failed ones, filter by cloud status, and export what failed.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GemOffload's own table.
 */
final class MediaActions {

	const ACTION = 'gemoffload_offload';
	const EXPORT = 'gemoffload_export_errors';
	const FILTER = 'gemoffload_status';

	public static function init(): void {
		add_filter( 'media_row_actions', [ self::class, 'row_actions' ], 20, 2 );
		add_filter( 'bulk_actions-upload', [ self::class, 'bulk_actions' ] );
		add_filter( 'handle_bulk_actions-upload', [ self::class, 'handle_bulk' ], 10, 3 );
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle_one' ] );
		add_action( 'admin_post_' . self::EXPORT, [ self::class, 'export' ] );
		add_action( 'restrict_manage_posts', [ self::class, 'filter_control' ] );
		add_filter( 'posts_where', [ self::class, 'filter_query' ], 10, 2 );
		add_action( 'admin_notices', [ self::class, 'notice' ] );
	}

	public static function statuses(): array {
		return [
			'synced'  => __( 'In the cloud', 'gemoffload' ),
			'waiting' => __( 'Waiting or uploading', 'gemoffload' ),
			'failed'  => __( 'Upload failed', 'gemoffload' ),
			'local'   => __( 'Not offloaded', 'gemoffload' ),
		];
	}

	/**
	 * Queue one attachment: new files are recorded, failed ones start over.
	 *
	 * @return bool Whether there is anything on its way to the cloud.
	 */
	public static function offload( int $id ): bool {
		if ( ! MediaHooks::offload_enabled() || 'attachment' !== get_post_type( $id ) ) {
			return false;
		}
		$failed = array_filter( ItemRepository::for_source( 'attachment', $id, true ), function ( Item $item ) {
			return Item::FAILED === $item->status;
		} );
		foreach ( $failed as $item ) {
			ItemRepository::update( $item->id, [
				'status'     => Item::PENDING,
				'attempts'   => 0,
				'last_error' => '',
			] );
		}
		MediaHooks::sync_attachment( $id );

		return [] !== ItemRepository::for_source( 'attachment', $id, true );
	}

	public static function row_actions( array $actions, \WP_Post $post ): array {
		if ( ! MediaHooks::offload_enabled() || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}
		$statuses = wp_list_pluck( ItemRepository::for_source( 'attachment', $post->ID ), 'status' );
		if ( $statuses && ! in_array( Item::FAILED, $statuses, true ) ) {
			return $actions;
		}
		$url = wp_nonce_url( add_query_arg( [
			'action'     => self::ACTION,
			'attachment' => $post->ID,
		], admin_url( 'admin-post.php' ) ), self::ACTION . '_' . $post->ID );

		$actions['gemoffload'] = sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( $statuses ? __( 'Retry upload', 'gemoffload' ) : __( 'Offload now', 'gemoffload' ) ) );

		return $actions;
	}

	public static function handle_one(): void {
		$id = isset( $_GET['attachment'] ) ? absint( $_GET['attachment'] ) : 0;
		check_admin_referer( self::ACTION . '_' . $id );
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'gemoffload' ), '', [ 'response' => 403 ] );
		}
		self::back( wp_get_referer() ? wp_get_referer() : admin_url( 'upload.php?mode=list' ), self::offload( $id ) ? 1 : 0, 1 );
	}

	public static function bulk_actions( array $actions ): array {
		if ( MediaHooks::offload_enabled() ) {
			$actions[ self::ACTION ] = __( 'Offload to cloud', 'gemoffload' );
		}
		return $actions;
	}

	/**
	 * WordPress has already checked the bulk form's nonce.
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( self::ACTION !== $action || ! current_user_can( 'upload_files' ) ) {
			return $redirect;
		}
		$queued = 0;
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			if ( current_user_can( 'edit_post', $id ) && self::offload( $id ) ) {
				++$queued;
			}
		}
		return add_query_arg( [
			'gemoffload_queued' => $queued,
			'gemoffload_asked'  => count( (array) $ids ),
		], $redirect );
	}

	private static function back( string $url, int $queued, int $asked ): void {
		wp_safe_redirect( add_query_arg( [
			'gemoffload_queued' => $queued,
			'gemoffload_asked'  => $asked,
		], $url ) );
		exit;
	}

	public static function notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'upload' !== $screen->id ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only chooses what to show.
		if ( isset( $_GET['gemoffload_queued'], $_GET['gemoffload_asked'] ) ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				/* translators: 1: files queued, 2: files selected */
				esc_html( sprintf( __( 'Cloud upload queued for %1$d of %2$d files.', 'gemoffload' ), absint( $_GET['gemoffload_queued'] ), absint( $_GET['gemoffload_asked'] ) ) )
			);
		}
		if ( current_user_can( 'manage_options' ) && 'failed' === self::chosen() ) {
			printf( '<div class="notice notice-info"><p><a href="%s">%s</a></p></div>', esc_url( self::export_url() ), esc_html__( 'Export failed uploads (CSV)', 'gemoffload' ) );
		}
		// phpcs:enable
	}

	private static function chosen(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a list filter.
		$value = isset( $_GET[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER ] ) ) : '';
		return isset( self::statuses()[ $value ] ) ? $value : '';
	}

	public static function filter_control( $post_type ): void {
		if ( 'attachment' !== $post_type ) {
			return;
		}
		echo '<label class="screen-reader-text" for="gemoffload-status">' . esc_html__( 'Filter by cloud status', 'gemoffload' ) . '</label>';
		echo '<select id="gemoffload-status" name="' . esc_attr( self::FILTER ) . '"><option value="">' . esc_html__( 'Any cloud status', 'gemoffload' ) . '</option>';
		foreach ( self::statuses() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( self::chosen(), $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * A file with several sizes counts as failed when any of them failed, as
	 * waiting when any is still on its way, and as in the cloud otherwise.
	 */
	public static function filter_query( $where, $query ) {
		$status = self::chosen();
		if ( ! $status || ! is_admin() || ! $query->is_main_query() || 'attachment' !== $query->get( 'post_type' ) ) {
			return $where;
		}
		global $wpdb;
		$has = function ( string $statuses ) use ( $wpdb ) {
			return $wpdb->prepare( "EXISTS (SELECT 1 FROM %i gi WHERE gi.source_type = 'attachment' AND gi.source_id = {$wpdb->posts}.ID", ItemRepository::table() ) . " {$statuses})";
		};
		$failed  = $has( "AND gi.status = 'failed'" );
		$waiting = $has( "AND gi.status IN ('pending','uploading')" );
		$any     = $has( '' );

		$clauses = [
			'failed'  => $failed,
			'waiting' => "{$waiting} AND NOT {$failed}",
			'synced'  => "{$any} AND NOT {$waiting} AND NOT {$failed}",
			'local'   => "NOT {$any}",
		];

		return $where . ' AND ' . $clauses[ $status ];
	}

	public static function export_url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::EXPORT ), self::EXPORT );
	}

	/** Every failed upload, media and plugin files alike. */
	public static function export(): void {
		check_admin_referer( self::EXPORT );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'gemoffload' ), '', [ 'response' => 403 ] );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="gemoffload-failed-uploads-' . gmdate( 'Ymd-His' ) . '.csv"' );
		self::write_csv( 'php://output' );
		exit;
	}

	public static function write_csv( string $target ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming a download.
		$out = fopen( $target, 'w' );
		fputcsv( $out, [ 'source', 'id', 'version', 'file', 'object_key', 'attempts', 'error', 'last_tried_utc' ], ',', '"', '\\' );
		$after = 0;
		do {
			$items = ItemRepository::by_status( Item::FAILED, 500, $after );
			foreach ( $items as $item ) {
				$after = $item->id;
				$row   = [ $item->source_type, $item->source_id, $item->variant, Manager::relative_name( $item ), $item->object_key, $item->attempts, $item->last_error, $item->updated_at ];
				fputcsv( $out, array_map( [ self::class, 'cell' ], $row ), ',', '"', '\\' );
			}
		} while ( count( $items ) === 500 );
		fclose( $out );
		// phpcs:enable
	}

	/** A spreadsheet runs text starting with these characters as a formula. */
	private static function cell( $value ): string {
		$value = (string) $value;
		return '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ? "'" . $value : $value;
	}
}
