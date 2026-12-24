<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CSV files Zaplane workflows save to the media library. They often hold
 * customer or order data, so they can be made private there.
 *
 * Zaplane keeps no record of which files it wrote, so each one is marked when
 * Zaplane announces it (the zaplane/csv/file_saved action). Files written
 * before that action existed aren't recognised.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one meta key.
 */
final class ZaplaneExports extends Integration {

	const KEY  = 'zaplane.exports';
	const META = '_gemoffload_zaplane_export';

	public function key(): string {
		return self::KEY;
	}

	public function label(): string {
		return __( 'Zaplane exports', 'gemoffload' );
	}

	public function detected(): bool {
		return defined( 'ZAPLANE_VERSION' );
	}

	public function kinds(): array {
		return [];
	}

	/**
	 * No page of its own: the switches live in Zaplane's settings, on the Cloud storage tab.
	 */
	public function menu_slug(): string {
		return '';
	}

	public function request_marker(): string {
		return 'zaplane';
	}

	public function register_context(): void {
		Contexts::register( self::KEY, [
			'label'       => __( 'CSV exports', 'gemoffload' ),
			'product'     => 'Zaplane',
			'description' => __( 'CSV files workflows save to the media library. Made private: only administrators and editors can open them, so a link sent to a customer stops working, and a workflow step that runs later may not find the file on the server.', 'gemoffload' ),
			'visibility'  => 'private',
			'source'      => 'Zaplane',
			'locked'      => [ 'visibility' ],
			'opt_in'      => true,
		] );
	}

	public function hooks(): void {
		add_action( 'zaplane/csv/file_saved', [ $this, 'on_saved' ], 10, 1 );
	}

	public function on_saved( $attachment_id ): void {
		$id = (int) $attachment_id;
		if ( $id && 'attachment' === get_post_type( $id ) ) {
			// Marked even while switched off, so switching on later covers it.
			update_post_meta( $id, self::META, 1 );
			$this->protect( [ $id ] );
		}
	}

	public function uses( int $attachment_id, bool $all_kinds = false ): array {
		return get_post_meta( $attachment_id, self::META, true ) ? [ __( 'CSV export of a workflow', 'gemoffload' ) ] : [];
	}

	/** Only people who can edit the file; that is checked before this. */
	public function grants( int $attachment_id ): bool {
		return false;
	}

	public function all_attachment_ids(): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META ) ) );
	}
}
