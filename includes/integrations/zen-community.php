<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;
use GemOffload\Items\ItemRepository;
use GemOffload\Manager;
use GemOffload\Ref;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Files of the private parts of ZenCommunity: posts and comments in private
 * groups, direct and group messages, and support tickets. Pictures everyone
 * can see (avatars, covers, public posts) stay on the server, and so do live
 * chat files, whose guest visitors can't be told apart here.
 *
 * Access is asked of ZenCommunity at the time of each request. When it can't
 * be established, the file stays closed.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ZenCommunity's own tables.
 */
final class ZenCommunity extends FolderIntegration {

	public function key(): string {
		return 'zencommunity.private';
	}

	public function label(): string {
		return __( 'Private community files', 'gemoffload' );
	}

	protected function product(): string {
		return 'ZenCommunity';
	}

	protected function description(): string {
		return __( 'Files from private groups, messages and support tickets. Kept in the private bucket and opened only by people ZenCommunity lets see them. Avatars, covers, public posts and live chat files stay on this server.', 'gemoffload' );
	}

	public function detected(): bool {
		return defined( 'ZENCOMMUNITY_VERSION' );
	}

	public function kinds(): array {
		return [
			'private_groups' => [
				'label'       => __( 'Private and secret groups', 'gemoffload' ),
				'description' => __( 'Files in their posts and comments.', 'gemoffload' ),
			],
			'messages'       => [
				'label'       => __( 'Messages', 'gemoffload' ),
				'description' => __( 'Files sent in direct and group chats.', 'gemoffload' ),
			],
			'tickets'        => [
				'label'       => __( 'Support tickets', 'gemoffload' ),
				'description' => __( 'Files on tickets and replies. Files on internal notes open for staff only.', 'gemoffload' ),
			],
		];
	}

	public function register_context(): void {
		parent::register_context();
		Contexts::add_kinds( $this->key(), $this->kinds() );
	}

	public function hooks(): void {
		add_action( 'zencommunity/attachments/after_delete', [ $this, 'on_deleted' ], 10, 1 );
		// Files are tied to a post, message or ticket after the upload, with no
		// action of their own, so look once a request that writes has finished.
		add_action( 'init', [ $this, 'watch_writes' ], 20 );
	}

	public function watch_writes(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only searched for a word.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( in_array( $method, [ 'post', 'put', 'patch' ], true ) && false !== stripos( $uri, 'zencommunity' ) && $this->enabled() ) {
			add_action( 'shutdown', function () {
				$this->sync( 200 );
			}, 5 );
		}
	}

	/**
	 * @param mixed $paths Stored paths of the deleted files.
	 */
	public function on_deleted( $paths ): void {
		foreach ( (array) $paths as $path ) {
			$file = self::file_of( (string) $path );
			$item = '' !== $file ? ItemRepository::find_by_path( $file ) : null;
			if ( $item && $this->key() === $item->source_type && Manager::available() ) {
				Manager::delete( Ref::of( $this->key(), $item->source_id ) );
			}
		}
	}

	public function reconcile_own_files(): void {
		if ( $this->enabled() ) {
			$this->sync( 0 );
			$this->retry_removals();
		}
	}

	/**
	 * Store the private files among the attachments, newest first.
	 *
	 * @param int $limit How many of the newest to look at; 0 for all.
	 */
	private function sync( int $limit ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'zenc_attachments';
		if ( ! $this->table_exists( $table ) ) {
			return;
		}
		$below = PHP_INT_MAX;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM %i WHERE id < %d AND object_type IN ('feed','comment','message','ticket','conversation') ORDER BY id DESC LIMIT %d",
				$table,
				$below,
				$limit ? $limit : 500
			) );
			foreach ( $rows as $row ) {
				$below = (int) $row->id;
				$kind  = $this->kind_of( $row );
				$file  = self::file_of( (string) $row->path );
				// Only the community's own copies: a media library pick belongs there.
				if ( $kind && $this->kind_on( $kind ) && false !== strpos( $file, '/zencommunity_uploads/' ) && ( is_file( $file ) || ItemRepository::find_variant( $this->key(), (int) $row->id ) ) ) {
					$this->store( (int) $row->id, $file );
				}
			}
		} while ( ! $limit && 500 === count( $rows ) );
	}

	/** The file on this server behind a stored path, which may omit a subfolder. */
	private static function file_of( string $stored ): string {
		$model = '\ZenCommunity\Database\Models\Attachment';
		$file  = class_exists( $model ) && method_exists( $model, 'stored_path_to_absolute' ) ? (string) $model::stored_path_to_absolute( $stored ) : '';
		return '' !== $file ? $file : self::path_for_url( $stored );
	}

	/** Which private part a file belongs to, or '' when it isn't private. */
	private function kind_of( object $row ): string {
		if ( 'message' === $row->object_type ) {
			return 'messages';
		}
		if ( 'ticket' === $row->object_type || 'conversation' === $row->object_type ) {
			return 'tickets';
		}
		$feed = $this->feed_of( $row );
		if ( ! $feed || empty( $feed->group_id ) ) {
			return '';
		}
		return 'public' === $this->privacy( (int) $feed->group_id ) ? '' : 'private_groups';
	}

	public function may_open( int $source_id, int $user_id ): bool {
		if ( $user_id && user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		$row = $this->row( 'zenc_attachments', $source_id );
		if ( ! $row ) {
			return false;
		}

		try {
			switch ( (string) $row->object_type ) {
				case 'feed':
				case 'comment':
					$feed = $this->feed_of( $row );
					if ( ! $feed || ! class_exists( '\ZenCommunity\Database\Models\Feed' ) || ! \ZenCommunity\Database\Models\Feed::user_can_view_status( (array) $feed, $user_id ) ) {
						return false;
					}
					$group = (int) $feed->group_id;
					return 'public' === $this->privacy( $group ) || ( $user_id && \ZenCommunity\Database\Models\Group::is_member_of( $user_id, $group ) );

				case 'message':
					$message = $user_id ? $this->row( 'zenc_messages', (int) $row->object_id ) : null;
					if ( ! $message ) {
						return false;
					}
					$class = empty( $message->group_id )
						? '\ZenCommunityPro\Addons\Messaging\Database\Models\PrivateMessage'
						: '\ZenCommunityPro\Addons\Messaging\Database\Models\GroupMessage';
					if ( ! class_exists( $class ) ) {
						return false;
					}
					$class::authorize( $user_id, (int) $message->id ); // Throws when refused.
					return true;

				case 'ticket':
				case 'conversation':
					$class = '\ZenCommunityPro\Addons\TicketingSystem\Database\Models\Ticket';
					if ( ! $user_id || ! class_exists( $class ) ) {
						return false;
					}
					$ticket = (int) $row->object_id;
					if ( 'conversation' === $row->object_type ) {
						$reply = $this->row( 'zenc_ticket_conversations', $ticket );
						// An internal note is for staff; admins were let in above.
						if ( ! $reply || ( ! empty( $reply->is_note ) && ! $this->is_agent( $user_id ) ) ) {
							return false;
						}
						$ticket = (int) $reply->ticket_id;
					}
					$class::user_can_view_ticket( $ticket, $user_id ); // Throws when refused.
					return true;
			}
		} catch ( \Throwable $e ) {
			return false;
		}
		return false;
	}

	private function is_agent( int $user_id ): bool {
		foreach ( [ '\ZenCommunityPro\Addons\TicketingSystem\Classes\RoleManager', '\ZenCommunity\Classes\RoleManager', '\ZenCommunityPro\Classes\RoleManager' ] as $class ) {
			if ( class_exists( $class ) && method_exists( $class, 'user_has_global_perm' ) ) {
				return (bool) $class::user_has_global_perm( $user_id, 'reply_ticket' );
			}
		}
		return false;
	}

	private function feed_of( object $row ): ?object {
		$feed = (int) $row->object_id;
		if ( 'comment' === $row->object_type ) {
			$comment = $this->row( 'zenc_comments', $feed );
			$feed    = $comment ? (int) $comment->feed_id : 0;
		}
		return $feed ? $this->row( 'zenc_feeds', $feed ) : null;
	}

	private function privacy( int $group_id ): string {
		$group = $this->row( 'zenc_groups', $group_id );
		return $group ? (string) $group->privacy : '';
	}

	private function row( string $table, int $id ): ?object {
		global $wpdb;
		$name = $wpdb->prefix . $table;
		if ( ! $this->table_exists( $name ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $name, $id ) );
		return $row ? $row : null;
	}

	private function table_exists( string $table ): bool {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}
}
