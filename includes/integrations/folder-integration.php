<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Jobs\Queue;
use GemOffload\Keys;
use GemOffload\Manager;
use GemOffload\Ref;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A product that stores files in its own uploads folder instead of the media
 * library. Its files go to the private bucket; the server copy is removed once
 * the old address is known to keep working (see Media\OldAddress).
 *
 * Off until an administrator switches it on.
 */
abstract class FolderIntegration extends Integration {

	/** Card name on Settings → Plugins. */
	abstract protected function product(): string;

	abstract protected function description(): string;

	/** Whether the current user may open one of these files by its numbered link. */
	abstract public function may_open( int $source_id, int $user_id ): bool;

	/** Whether the file's unguessable address is itself the permission. */
	protected function link_is_key(): bool {
		return false;
	}

	public function register_context(): void {
		Contexts::register( $this->key(), [
			'label'        => $this->label(),
			'product'      => $this->product(),
			'description'  => $this->description(),
			'visibility'   => 'private',
			'path'         => 'private/{context}/{Y}/{m}/{uuid}/{filename}',
			'source'       => $this->product(),
			'locked'       => [ 'visibility' ],
			'opt_in'       => true,
			'remove_local' => true,
			'keep_address' => true,
			'link_is_key'  => $this->link_is_key(),
			'can_access'   => function ( $item, $user_id ) {
				return $this->may_open( (int) $item->source_id, (int) $user_id );
			},
		] );
	}

	public function kinds(): array {
		return [];
	}

	public function uses( int $attachment_id, bool $all_kinds = false ): array {
		return [];
	}

	public function grants( int $attachment_id ): bool {
		return false;
	}

	public function all_attachment_ids(): array {
		return [];
	}

	/**
	 * Store one file, if the integration is on and the file is inside uploads.
	 */
	protected function store( int $source_id, string $path ): void {
		if ( ! $this->enabled() || ! Manager::available() || ! self::inside_uploads( $path ) ) {
			return;
		}
		// An upload already on its way is left alone.
		$item = ItemRepository::find_variant( $this->key(), $source_id );
		if ( $item && $item->local_path === $path && in_array( $item->status, [ Item::PENDING, Item::UPLOADING ], true ) ) {
			return;
		}
		Manager::upload( $path, Ref::of( $this->key(), $source_id ) );
	}

	protected function forget_file( int $source_id ): void {
		if ( Manager::available() ) {
			Manager::delete( Ref::of( $this->key(), $source_id ) );
		}
	}

	/**
	 * Every stored file of this integration.
	 *
	 * @return Item[]
	 */
	protected function stored_items(): array {
		$items = [];
		$page  = 1;
		do {
			$found = ItemRepository::query( [
				'context'  => $this->key(),
				'per_page' => 100,
				'page'     => $page++,
			] );
			$items = array_merge( $items, $found['items'] );
		} while ( count( $found['items'] ) === 100 );

		return $items;
	}

	/** Server copies still waiting to be removed are tried again. */
	protected function retry_removals(): void {
		foreach ( $this->stored_items() as $item ) {
			if ( $item->is_synced() && 'present' === $item->local_state && empty( $item->meta['kept_local'] ) ) {
				Queue::enqueue( Queue::REMOVE_ITEM, [ $item->id ], 30 );
			}
		}
	}

	/** @var array<int,string>|null per-request cache of own_files() */
	private ?array $own = null;

	/**
	 * The files on this server that belong in the cloud.
	 *
	 * @return array<int,string> source ID => path
	 */
	protected function own_files(): array {
		return [];
	}

	public function missing(): array {
		if ( ! $this->enabled() ) {
			return [];
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GemOffload's own table.
		$known     = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT source_id FROM %i WHERE source_type = %s', ItemRepository::table(), $this->key() ) ) );
		$this->own = null;
		$ids       = array_diff( array_keys( $this->files() ), $known );

		return array_map( function ( $id ) {
			return [ 'own', (int) $id ];
		}, array_values( array_reverse( $ids ) ) );
	}

	public function move_file( array $file ): void {
		$path = 'own' === $file[0] ? ( $this->files()[ (int) $file[1] ] ?? '' ) : '';
		if ( '' !== $path ) {
			$this->store( (int) $file[1], $path );
		}
	}

	/** @return array<int,string> own_files() that exist, read once per request */
	private function files(): array {
		if ( null === $this->own ) {
			$this->own = array_filter( $this->own_files(), 'is_file' );
		}
		return $this->own;
	}

	public function reconcile_own_files(): void {
		if ( ! $this->enabled() ) {
			return;
		}
		foreach ( $this->own_files() as $id => $path ) {
			$this->store( (int) $id, $path );
		}
		$this->retry_removals();
	}

	/**
	 * The path of an uploads file given its URL, whatever host or scheme it was
	 * saved with; '' for anything else.
	 */
	protected static function path_for_url( string $url ): string {
		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) );
		$path    = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$path    = (string) preg_replace( '#/{2,}#', '/', $path );

		if ( 0 !== strpos( $path, $base ) || false !== strpos( $path, '..' ) ) {
			return '';
		}
		return trailingslashit( $uploads['basedir'] ) . substr( $path, strlen( $base ) );
	}

	protected static function inside_uploads( string $path ): bool {
		return '' !== Keys::relative_to_uploads( $path ) && false === strpos( $path, '..' );
	}

	/** A stable source ID for a file that has no record of its own. */
	protected static function id_for_path( string $path ): int {
		return (int) sprintf( '%u', crc32( Keys::relative_to_uploads( $path ) ) );
	}
}
