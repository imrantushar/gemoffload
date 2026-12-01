<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Utils\Conflicts;
use GemOffload\Settings;
use GemOffload\Media\MediaHooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A product that keeps some of its media library files private.
 *
 * The product's own data is the source of truth: an integration answers
 * "which of its records use this attachment?" and "may this user open it?",
 * and never stores a copy of that answer. Each integration is one context
 * on Settings → Plugins, so an admin can switch it off.
 */
abstract class Integration {

	/** Context key, also the integration's ID. */
	abstract public function key(): string;

	/** Product name shown to admins. */
	abstract public function label(): string;

	/** Whether the product is installed and active. */
	abstract public function detected(): bool;

	/** Register the context. Runs on gemoffload/loaded. */
	abstract public function register_context(): void;

	/** Hook into the product. Runs once, after the context is registered. */
	abstract public function hooks(): void;

	/**
	 * The kinds of file the product keeps private, each with its own switch
	 * on Settings → Plugins.
	 *
	 * @return array<string,array{label:string,description:string}>
	 */
	abstract public function kinds(): array;

	/**
	 * Why the product needs this attachment private, one line per use
	 * ("Video of lesson "Intro""), or [] when it doesn't use it.
	 *
	 * @param bool $all_kinds Count kinds that are switched off too. Access
	 *                        checks do: a file already private stays
	 *                        reachable for the people the product allows.
	 * @return string[]
	 */
	abstract public function uses( int $attachment_id, bool $all_kinds = false ): array;

	/**
	 * Whether the current user may open this attachment through the
	 * product's rules. Only asked when uses() is not empty.
	 */
	abstract public function grants( int $attachment_id ): bool;

	/**
	 * Every attachment the product currently uses, for the daily check.
	 *
	 * @return int[]
	 */
	abstract public function all_attachment_ids(): array;

	/**
	 * Contexts this product stores its own files under (Files screen filter).
	 *
	 * @return string[]
	 */
	public function contexts(): array {
		return [ $this->key() ];
	}

	/**
	 * Products may also store files outside the media library. Called by
	 * the daily check; default: nothing to do.
	 */
	public function reconcile_own_files(): void {}

	/**
	 * The product's admin menu, which gets a "Cloud storage" page; '' for none.
	 */
	public function menu_slug(): string {
		return '';
	}

	/**
	 * A request that saves something and has this in its address is followed by
	 * a look for new files; '' for none.
	 */
	public function request_marker(): string {
		return '';
	}

	/**
	 * Anything the "Cloud storage" page should warn about.
	 *
	 * @return string[]
	 */
	public function warnings(): array {
		return [];
	}

	/** Called after the product's "Cloud storage" page saves the switches. */
	public function after_save(): void {}

	/**
	 * Files in use that aren't handled yet, newest first. Each is a kind of
	 * source ('attachment' or 'own') and its ID.
	 *
	 * @return array<int,array{0:string,1:int}>
	 */
	public function missing(): array {
		if ( ! $this->enabled() || Conflicts::media_blocked() ) {
			return [];
		}
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $this->all_attachment_ids() ) ) ) );
		rsort( $ids );
		$out = [];
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in = implode( ',', $chunk );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $in is a list of integers.
			$real    = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID IN ($in)" ) );
			$handled = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ($in)", MediaHooks::PRIVATE_BY_META ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$done = [];
			foreach ( $handled as $row ) {
				if ( in_array( $this->key(), (array) maybe_unserialize( $row->meta_value ), true ) ) {
					$done[] = (int) $row->post_id;
				}
			}
			foreach ( $chunk as $id ) {
				if ( in_array( $id, $real, true ) && ! in_array( $id, $done, true ) ) {
					$out[] = [ 'attachment', $id ];
				}
			}
		}
		return $out;
	}

	/**
	 * @param array{0:string,1:int} $file One entry of missing().
	 */
	public function move_file( array $file ): void {
		if ( 'attachment' === $file[0] ) {
			$this->protect( [ (int) $file[1] ] );
		}
	}

	/** Handle the newest files no hook caught. */
	public function pick_up( int $limit ): void {
		foreach ( array_slice( $this->missing(), 0, $limit ) as $file ) {
			$this->move_file( $file );
		}
	}

	/** Move everything that is still on the server, with progress. */
	public function start_move(): void {
		Mover::start( $this );
	}

	/**
	 * @return array{status:string,done:int,total:int}
	 */
	public function move_state(): array {
		return Mover::state( $this->key() );
	}

	/**
	 * What this product has in the cloud.
	 *
	 * @return array{stored:int,waiting:int,failed:int,removed:int,bytes:int}
	 */
	public function counts(): array {
		global $wpdb;
		$contexts = $this->contexts();
		$where    = $wpdb->prepare( 'source_type IN (' . implode( ',', array_fill( 0, count( $contexts ), '%s' ) ) . ')', $contexts ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$ids      = array_filter( array_map( 'intval', $this->all_attachment_ids() ) );
		if ( $ids ) {
			$where .= " OR ( source_type = 'attachment' AND variant = 'original' AND visibility = 'private' AND source_id IN (" . implode( ',', $ids ) . ') )';
		}
		return self::count_items( $where );
	}

	/**
	 * @param string $where Prepared SQL condition on the items table.
	 */
	protected static function count_items( string $where ): array {
		global $wpdb;
		$out = [
			'stored'  => 0,
			'waiting' => 0,
			'failed'  => 0,
			'removed' => 0,
			'bytes'   => 0,
		];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- GemOffload's own table; $where is prepared by the callers.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, local_state, COUNT(*) AS n, COALESCE(SUM(size_bytes),0) AS b FROM %i', ItemRepository::table() ) . " WHERE $where GROUP BY status, local_state" );
		foreach ( (array) $rows as $row ) {
			if ( Item::SYNCED === $row->status ) {
				$out['stored']  += (int) $row->n;
				$out['bytes']   += (int) $row->b;
				$out['removed'] += 'removed' === $row->local_state ? (int) $row->n : 0;
			} elseif ( Item::FAILED === $row->status ) {
				$out['failed'] += (int) $row->n;
			} else {
				$out['waiting'] += (int) $row->n;
			}
		}
		return $out;
	}

	/**
	 * Switched on in Settings → Plugins, and a private bucket is set up.
	 * Without one, "private" files would land in the public bucket, so the
	 * product's files are left exactly as they are until one is added.
	 */
	public function enabled(): bool {
		return $this->switched_on() && self::has_private_bucket();
	}

	public function switched_on(): bool {
		return Contexts::enabled( $this->key() );
	}

	/**
	 * Whether files of this kind are made private (or, with $all_kinds,
	 * whether to look at them at all).
	 */
	protected function kind_on( string $kind, bool $all_kinds = false ): bool {
		return $all_kinds || Contexts::kind_enabled( $this->key(), $kind );
	}

	public static function has_private_bucket(): bool {
		return Settings::has_private_bucket();
	}

	/**
	 * Bring each attachment into line: mark it private for this product and
	 * move it to the private bucket when it isn't there yet.
	 *
	 * @param int[] $attachment_ids
	 */
	public function protect( array $attachment_ids ): void {
		// Another offload plugin owns the media library: moving files would
		// have two plugins working on the same ones.
		if ( ! $this->enabled() || Conflicts::media_blocked() ) {
			return;
		}
		foreach ( array_unique( array_filter( array_map( 'intval', $attachment_ids ) ) ) as $id ) {
			// Already handled: skip the lookups, this runs on page views too.
			if ( MediaHooks::is_protected( $id, $this->key() ) ) {
				continue;
			}
			if ( 'attachment' === get_post_type( $id ) && $this->uses( $id ) ) {
				MediaHooks::claim( $id, $this->key() );
			}
		}
	}
}
