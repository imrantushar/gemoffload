<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;
use GemOffload\Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fluent Community's pictures and files.
 *
 * Fluent Community keeps what members upload in uploads/fluent-community and
 * lists each file in its media table. GemOffload copies those files to the
 * public bucket and, once a copy is stored, hands out its address instead of
 * the one on this server. The files and the rows stay as Fluent Community made
 * them, so switching this off, or removing GemOffload, changes nothing there.
 *
 * Off until an administrator switches it on. Listed as a third-party
 * integration: it is not made by Kodezen.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fluent Community's own table.
 */
final class FluentCommunity extends FolderIntegration {

	const KEY = 'fluent-community.media';

	public function key(): string {
		return self::KEY;
	}

	public function label(): string {
		return __( 'Pictures and files', 'gemoffload' );
	}

	protected function product(): string {
		return 'Fluent Community';
	}

	protected function description(): string {
		return __( 'Pictures and files members add to posts, comments and profiles. Copied to the public bucket and served from there; the files on this server stay as they are. Files of private spaces are public here once copied, as they already are on this server for anyone with the address.', 'gemoffload' );
	}

	public function detected(): bool {
		return defined( 'FLUENT_COMMUNITY_PLUGIN_VERSION' );
	}

	public function request_marker(): string {
		return 'fluent-community';
	}

	/** Public files need no private bucket. */
	public function enabled(): bool {
		return $this->switched_on() && Manager::available();
	}

	public function register_context(): void {
		Contexts::register( $this->key(), [
			'label'       => $this->label(),
			'product'     => $this->product(),
			'source'      => $this->product(),
			'description' => $this->description(),
			'visibility'  => 'public',
			'path'        => '{prefix}/{file}',
			'locked'      => [ 'visibility' ],
			'opt_in'      => true,
			'third_party' => true,
		] );
	}

	public function hooks(): void {
		// After Fluent Community Pro's own storage module, which may already
		// have moved the file elsewhere (then there is nothing here to copy).
		add_filter( 'fluent_community/media_upload_data', [ $this, 'on_upload' ], 30 );
		add_filter( 'fluent_community/media_public_url_local', [ $this, 'public_url' ], 10, 2 );
	}

	/**
	 * @param mixed $data Media row about to be saved.
	 * @return mixed The data, unchanged.
	 */
	public function on_upload( $data ) {
		if ( is_array( $data ) && 'local' === ( $data['driver'] ?? '' ) && is_string( $data['media_path'] ?? null ) && is_file( $data['media_path'] ) ) {
			$this->store( self::id_for_path( $data['media_path'] ), $data['media_path'] );
		}
		return $data;
	}

	/**
	 * @param mixed $url   The address on this server.
	 * @param mixed $media The media row.
	 * @return mixed
	 */
	public function public_url( $url, $media ) {
		if ( ! $this->enabled() || ! is_object( $media ) || ! is_string( $media->media_path ?? null ) ) {
			return $url;
		}
		return Manager::url_for_path( $media->media_path ) ?? $url;
	}

	/** Files this integration lists, by the same stable ID store() uses. */
	protected function own_files(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'fcom_media_archive';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return [];
		}
		$paths = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT media_path FROM %i WHERE driver = %s ORDER BY id', $table, 'local' ) );
		$out   = [];
		foreach ( $paths as $path ) {
			if ( is_string( $path ) && self::inside_uploads( $path ) ) {
				$out[ self::id_for_path( $path ) ] = $path;
			}
		}
		return $out;
	}

	/** Server copies are never removed, so there is nothing to retry. */
	protected function retry_removals(): void {}

	/** Nobody is asked: the files are public. */
	public function may_open( int $source_id, int $user_id ): bool {
		return true;
	}
}
