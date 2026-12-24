<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Jobs\DownloadBackJob;
use GemOffload\Jobs\Queue;
use GemOffload\Keys;
use GemOffload\Manager;
use GemOffload\Media\UrlRewriter;
use GemOffload\Ref;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every file ZenCommunity stores.
 *
 * Each attachment is sorted by what it belongs to, at the moment ZenCommunity
 * ties it there and again when a post or group changes:
 *
 *  - public pictures and posts go to the public bucket and are handed out as
 *    cloud addresses (see ZenCommunityRest);
 *  - files of private groups, unpublished posts, messages, tickets and stories
 *    go to the private bucket and open only for people ZenCommunity lets in;
 *  - live chat files go to the private bucket; their unguessable address keeps
 *    working for a visitor who has it, as it did on this server.
 *
 * The stored paths in ZenCommunity's tables are never changed.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ZenCommunity's own tables.
 */
final class ZenCommunity extends Integration {

	const KEY      = 'zencommunity.private';
	const OPEN     = 'zencommunity.public';
	const LIVECHAT = 'zencommunity.livechat';

	const SYNC_HOOK  = 'gemoffload/zencommunity_sync';
	const GROUP_HOOK = 'gemoffload/zencommunity_group';
	const STATE      = 'gemoffload_zencommunity_sync';
	const BATCH      = 100;

	/** Where ZenCommunity records a member's saved Gravatar copy. */
	const GRAVATAR_META = 'zenc_avatar_gravatar_file';

	/** New files looked at after a request that saves something. */
	const RECENT = 20;

	/** Files added by background work are picked up this often. */
	const NEW_HOOK  = 'gemoffload/zencommunity_new';
	const NEW_EVERY = 5 * MINUTE_IN_SECONDS;

	/** Kinds ZenCommunity refers to from elsewhere instead of tying to a record. */
	const REFERENCED = [ 'event_cover', 'poll_option_image', 'reaction_icon' ];

	const REACTIONS_OPTION = 'zenc_reaction_settings';

	/** @var array<int,true> attachments to sort when the request ends */
	private array $waiting = [];

	/** @var array<string,string> stored path => address handed out */
	private array $addresses = [];

	public function key(): string {
		return self::KEY;
	}

	public function label(): string {
		return 'ZenCommunity';
	}

	public function contexts(): array {
		return [ self::KEY, self::OPEN, self::LIVECHAT ];
	}

	public function detected(): bool {
		return defined( 'ZENCOMMUNITY_VERSION' );
	}

	public function kinds(): array {
		return [
			'private_groups' => [
				'label'       => __( 'Private groups and unpublished posts', 'gemoffload' ),
				'description' => __( 'Files in posts and comments of private and hidden groups, and in drafts, scheduled and pending posts.', 'gemoffload' ),
			],
			'messages'       => [
				'label'       => __( 'Messages', 'gemoffload' ),
				'description' => __( 'Files sent in direct and group chats.', 'gemoffload' ),
			],
			'tickets'        => [
				'label'       => __( 'Support tickets', 'gemoffload' ),
				'description' => __( 'Files on tickets and replies. Files on internal notes open for staff only.', 'gemoffload' ),
			],
			'stories'        => [
				'label'       => __( 'Stories', 'gemoffload' ),
				'description' => __( 'Story pictures and videos, opened by the people who may watch the story.', 'gemoffload' ),
			],
		];
	}

	private function public_kinds(): array {
		return [
			'profile_images' => [
				'label'       => __( 'Profile pictures and covers', 'gemoffload' ),
				'description' => __( 'Member avatars and cover images.', 'gemoffload' ),
			],
			'group_images'   => [
				'label'       => __( 'Group images', 'gemoffload' ),
				'description' => __( 'Group icons, covers and featured images.', 'gemoffload' ),
			],
			'public_posts'   => [
				'label'       => __( 'Public posts and comments', 'gemoffload' ),
				'description' => __( 'Files in published posts outside private groups.', 'gemoffload' ),
			],
			'site_images'    => [
				'label'       => __( 'Logos, banners and product images', 'gemoffload' ),
				'description' => __( 'Images set in community settings, welcome banners and support products.', 'gemoffload' ),
			],
			'remove_copies'  => [
				'label'       => __( 'Remove server copies of public files', 'gemoffload' ),
				'description' => __( 'Frees disk space. The old addresses keep working and send visitors to the cloud.', 'gemoffload' ),
				'opt_in'      => true,
			],
		];
	}

	public function register_context(): void {
		$shared = [
			'product'      => 'ZenCommunity',
			'source'       => 'ZenCommunity',
			'locked'       => [ 'visibility' ],
			'opt_in'       => true,
			'remove_local' => true,
			'keep_address' => true,
		];
		$check  = function ( $item, $user_id ) {
			return $this->may_open( (int) $item->source_id, (int) $user_id );
		};

		Contexts::register( self::KEY, $shared + [
			'label'       => __( 'Private community files', 'gemoffload' ),
			'description' => __( 'Kept in the private bucket and opened only by people ZenCommunity lets see them.', 'gemoffload' ),
			'visibility'  => 'private',
			'path'        => 'private/zencommunity/{Y}/{m}/{uuid}/{filename}',
			'kinds'       => $this->kinds(),
			'can_access'  => $check,
		] );
		Contexts::register( self::OPEN, $shared + [
			'label'       => __( 'Public community files', 'gemoffload' ),
			'description' => __( 'Served from the public bucket or your CDN.', 'gemoffload' ),
			'visibility'  => 'public',
			'path'        => '{prefix}/zencommunity/{Y}/{m}/{uuid}/{filename}',
			'kinds'       => $this->public_kinds(),
		] );
		Contexts::register( self::LIVECHAT, $shared + [
			'label'       => __( 'Live chat files', 'gemoffload' ),
			'description' => __( 'Kept in the private bucket. A visitor\'s original link, with its random name, keeps working.', 'gemoffload' ),
			'visibility'  => 'private',
			'path'        => 'private/zencommunity-chat/{Y}/{m}/{uuid}/{filename}',
			'link_is_key' => true,
			'can_access'  => $check,
		] );

		Contexts::set_arg( self::OPEN, 'remove_public', Contexts::kind_enabled( self::OPEN, 'remove_copies' ) );
	}

	/**
	 * No page of its own under the ZenCommunity menu: the switches live in
	 * ZenCommunity's Settings, on the Cloud storage tab.
	 */
	public function menu_slug(): string {
		return '';
	}

	public function after_save(): void {
		Contexts::set_arg( self::OPEN, 'remove_public', Contexts::kind_enabled( self::OPEN, 'remove_copies' ) );
	}

	/** ZenCommunity sorts every file its own way, so it moves them itself. */
	public function missing(): array {
		return [];
	}

	public function pick_up( int $limit ): void {}

	public function start_move(): void {
		$this->start_sync();
	}

	public function move_state(): array {
		return self::state();
	}

	public function counts(): array {
		global $wpdb;
		return self::count_items( $wpdb->prepare( 'source_type LIKE %s', 'zencommunity.%' ) );
	}

	/** Any of the three parts switched on. */
	public function switched_on(): bool {
		return Contexts::enabled( self::KEY ) || Contexts::enabled( self::OPEN ) || Contexts::enabled( self::LIVECHAT );
	}

	/** Public files need no private bucket. */
	public function enabled(): bool {
		return Contexts::enabled( self::OPEN ) || ( $this->switched_on() && self::has_private_bucket() );
	}

	public function hooks(): void {
		add_action( 'zencommunity/attachments/attached', [ $this, 'on_attached' ], 10, 1 );
		add_action( 'zencommunity/attachments/after_delete', [ $this, 'on_deleted' ], 10, 1 );
		add_action( 'zencommunity/feed/saved', [ $this, 'on_feed' ], 10, 1 );
		add_action( 'zencommunity/group/updated', [ $this, 'on_group' ], 10, 1 );
		// ZenCommunity announces no saved Gravatar, but records its path.
		add_action( 'added_user_meta', [ $this, 'on_user_meta' ], 10, 4 );
		add_action( 'updated_user_meta', [ $this, 'on_user_meta' ], 10, 4 );
		( new ZenCommunityRest( [ $this, 'address' ], [ $this, 'stored_path' ] ) )->register();
		add_action( self::SYNC_HOOK, [ $this, 'sync_batch' ], 10, 1 );
		add_action( self::GROUP_HOOK, [ $this, 'sync_group' ], 10, 2 );
		add_action( self::NEW_HOOK, [ $this, 'sync_background' ] );
		add_action( 'admin_init', [ $this, 'schedule' ] );
		add_action( 'gemoffload/settings_saved', [ $this, 'schedule' ], 20, 0 );
		add_action( 'add_option_' . self::REACTIONS_OPTION, [ $this, 'on_reactions' ] );
		add_action( 'update_option_' . self::REACTIONS_OPTION, [ $this, 'on_reactions' ] );
		// Nothing is announced when a file is tied to a post or message, so look
		// once a request that saves something has finished.
		add_action( 'init', [ $this, 'watch_writes' ], 20 );
	}

	// ── What ZenCommunity tells us ──────────────────────────────────────────

	/** @param mixed $ids */
	public function on_attached( $ids ): void {
		$this->later( (array) $ids );
	}

	/** Reaction icons are chosen in the settings. */
	public function on_reactions(): void {
		$this->later( $this->reaction_icons() );
	}

	/**
	 * Keep a short-interval check while any part is switched on: emailed ticket
	 * attachments, imports and comment sync save files without a page request.
	 */
	public function schedule(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}
		$scheduled = false !== as_next_scheduled_action( self::NEW_HOOK, [], Queue::GROUP );
		if ( $this->enabled() && ! $scheduled ) {
			as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, self::NEW_EVERY, self::NEW_HOOK, [], Queue::GROUP );
		} elseif ( ! $this->enabled() && $scheduled ) {
			as_unschedule_all_actions( self::NEW_HOOK, [], Queue::GROUP );
		}
	}

	public function sync_background(): void {
		if ( $this->enabled() && Manager::available() && ! Queue::is_paused() ) {
			$this->sync_new( 200 );
		}
	}

	public function on_feed( $feed_id ): void {
		$this->later( $this->ids_of_feeds( [ (int) $feed_id ] ) );
	}

	/** A change of privacy moves every file of the group. */
	public function on_group( $group_id ): void {
		if ( $this->enabled() ) {
			Queue::enqueue( self::GROUP_HOOK, [ (int) $group_id, 0 ] );
		}
	}

	public function on_user_meta( $meta_id, $user_id, $key, $value ): void {
		if ( self::GRAVATAR_META === $key ) {
			$this->on_avatar( $user_id, $value );
		}
	}

	public function on_avatar( $user_id, $stored ): void {
		$file = self::file_of( (string) $stored );
		if ( $this->on( self::OPEN, 'profile_images' ) && Manager::available() && '' !== $file && is_file( $file ) ) {
			Manager::upload( $file, Ref::of( self::OPEN, (int) $user_id ), [ 'variant' => 'avatar' ] );
		}
	}

	/** @param mixed $paths Stored paths of the deleted files. */
	public function on_deleted( $paths ): void {
		foreach ( (array) $paths as $path ) {
			$file = self::file_of( (string) $path );
			$item = '' !== $file ? ItemRepository::find_by_path( $file ) : null;
			if ( $item && in_array( $item->source_type, $this->contexts(), true ) && Manager::available() ) {
				Manager::queue_delete_object( $item );
			}
		}
	}

	public function watch_writes(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only searched for a word.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( in_array( $method, [ 'post', 'put', 'patch' ], true ) && false !== stripos( $uri, 'zencommunity' ) && $this->enabled() ) {
			add_action( 'shutdown', function () {
				$this->sync_new();
			}, 5 );
		}
	}

	/**
	 * The newest files in use that aren't stored yet: a handful of rows, so a
	 * busy community pays one small query per save. Files that change place are
	 * handled when their post or group is saved, and by the daily check.
	 */
	public function sync_new( int $limit = self::RECENT ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'zenc_attachments';
		if ( ! $this->table_exists( $table ) ) {
			return;
		}
		$ids = $wpdb->get_col( $wpdb->prepare(
			'SELECT a.id FROM %i a WHERE (a.object_type IS NOT NULL OR a.type IN (%s, %s, %s)) AND a.created_at > %s AND NOT EXISTS (SELECT 1 FROM %i i WHERE i.source_id = a.id AND i.source_type IN (%s, %s, %s) AND i.variant = %s) ORDER BY a.id DESC LIMIT %d',
			$table,
			self::REFERENCED[0],
			self::REFERENCED[1],
			self::REFERENCED[2],
			gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			ItemRepository::table(),
			self::KEY,
			self::OPEN,
			self::LIVECHAT,
			'original',
			$limit
		) );
		foreach ( (array) $ids as $id ) {
			$this->sync_attachment( (int) $id );
		}
	}

	/** Sort these once the request has finished saving everything. */
	private function later( array $ids ): void {
		if ( ! $ids || ! $this->enabled() ) {
			return;
		}
		if ( ! $this->waiting ) {
			add_action( 'shutdown', [ $this, 'flush' ], 4 );
		}
		foreach ( $ids as $id ) {
			$this->waiting[ (int) $id ] = true;
		}
	}

	public function flush(): void {
		$ids           = array_keys( $this->waiting );
		$this->waiting = [];
		foreach ( $ids as $id ) {
			$this->sync_attachment( $id );
		}
	}

	// ── Addresses ───────────────────────────────────────────────────────────

	/**
	 * The cloud address of a public file. Private files keep their stored
	 * path: that address checks who is asking.
	 *
	 * @param string $stored
	 * @return string
	 */
	public function address( $stored ) {
		$stored = (string) $stored;
		if ( ! isset( $this->addresses[ $stored ] ) ) {
			$this->addresses[ $stored ] = $stored;
			if ( Manager::available() && Contexts::enabled( self::OPEN ) ) {
				$file = self::file_of( $stored );
				$item = '' !== $file ? ItemRepository::find_by_path( $file ) : null;
				if ( $item && self::OPEN === $item->source_type && $item->is_synced() ) {
					$url = Manager::public_url( $item );
					if ( $url ) {
						$this->addresses[ $stored ] = $url;
					}
				}
			}
		}
		return $this->addresses[ $stored ];
	}

	/**
	 * @param string $url An address a client sent back.
	 * @return string The path ZenCommunity stores, or the value unchanged.
	 */
	public function stored_path( $url ) {
		$item = Manager::available() ? UrlRewriter::item_for_url( (string) $url ) : null;
		if ( ! $item || self::OPEN !== $item->source_type ) {
			return $url;
		}
		$relative = Keys::relative_to_uploads( $item->local_path );
		if ( '' === $relative ) {
			return $url;
		}
		$base = untrailingslashit( wp_get_upload_dir()['baseurl'] );
		$site = untrailingslashit( set_url_scheme( site_url(), wp_parse_url( $base, PHP_URL_SCHEME ) ) );
		if ( 0 === strpos( $base, $site ) ) {
			$base = substr( $base, strlen( $site ) );
		}
		return $base . '/' . $relative;
	}

	// ── Sorting ─────────────────────────────────────────────────────────────

	/**
	 * Put one attachment where it belongs now, moving it if that changed.
	 */
	public function sync_attachment( int $id ): void {
		$row = $this->attachment( $id );
		if ( ! $row || ! Manager::available() ) {
			return;
		}
		$file = self::file_of( (string) $row->path );
		// Only the community's own copies: a media library pick belongs there.
		if ( '' === $file || false === strpos( $file, '/zencommunity_uploads/' ) ) {
			return;
		}

		$target = $this->target( $row );
		if ( ! $target ) {
			return;
		}
		list( $context, $kind ) = $target;

		// Stored somewhere it no longer belongs (a public post made private, or
		// the other way round): bring the file back, then drop that copy.
		foreach ( $this->contexts() as $other ) {
			$item = $other !== $context ? ItemRepository::find_variant( $other, $id ) : null;
			if ( $item ) {
				if ( ! file_exists( $file ) && ! DownloadBackJob::restore( $item ) ) {
					return;
				}
				Manager::queue_delete_object( $item );
			}
		}

		if ( ! $this->on( $context, $kind ) || ( self::OPEN !== $context && ! self::has_private_bucket() ) ) {
			return;
		}
		$item = ItemRepository::find_variant( $context, $id );
		if ( $item && $item->local_path === $file && in_array( $item->status, [ Item::PENDING, Item::UPLOADING ], true ) ) {
			return;
		}
		if ( $item || is_file( $file ) ) {
			$item = Manager::upload( $file, Ref::of( $context, $id ) );
			if ( $item instanceof Item && $item->is_synced() && 'present' === $item->local_state && empty( $item->meta['kept_local'] ) ) {
				Queue::enqueue( Queue::REMOVE_ITEM, [ $item->id ], 30 );
			}
		}
	}

	/**
	 * @return array{0:string,1:string}|null Context and kind, or null to leave
	 *                                       the file alone.
	 */
	private function target( object $row ): ?array {
		$type  = (string) ( $row->type ?? '' );
		$owner = (string) ( $row->object_type ?? '' );

		if ( false !== strpos( $type, 'product' ) || in_array( $owner, [ 'settings', 'product', 'ticket_product', 'live_chat_product', 'welcome_banner_logged', 'welcome_banner_guest' ], true ) ) {
			return [ self::OPEN, 'site_images' ];
		}
		switch ( $owner ) {
			case 'profile':
				return [ self::OPEN, 'profile_images' ];
			case 'group':
				return [ self::OPEN, 'group_images' ];
			case 'message':
				return [ self::KEY, 'messages' ];
			case 'ticket':
			case 'conversation':
				return [ self::KEY, 'tickets' ];
			case 'story':
				return [ self::KEY, 'stories' ];
			case 'live_chat':
				return [ self::LIVECHAT, '' ];
			case 'event':
				return 'public' === $this->privacy( (int) $row->object_id ) ? [ self::OPEN, 'public_posts' ] : [ self::KEY, 'private_groups' ];
			case 'feed':
			case 'comment':
				$feed = $this->feed_of( $row );
				if ( ! $feed ) {
					return null;
				}
				$open = 'published' === (string) ( $feed->status ?? 'published' )
					&& ( empty( $feed->group_id ) || 'public' === $this->privacy( (int) $feed->group_id ) );
				return $open ? [ self::OPEN, 'public_posts' ] : [ self::KEY, 'private_groups' ];
		}
		return null; // Something this version doesn't know stays where it is.
	}

	/**
	 * An attachment with what it belongs to. Poll pictures, event covers and
	 * reaction icons are never tied to a record; whatever refers to them says
	 * where they belong.
	 */
	private function attachment( int $id ): ?object {
		global $wpdb;
		$row = $this->row( 'zenc_attachments', $id );
		if ( ! $row || ! empty( $row->object_type ) || ! in_array( (string) $row->type, self::REFERENCED, true ) ) {
			return $row;
		}

		if ( 'poll_option_image' === $row->type && $this->table_exists( $wpdb->prefix . 'zenc_poll_options' ) ) {
			$feed = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT feed_id FROM %i WHERE media_id = %d LIMIT 1', $wpdb->prefix . 'zenc_poll_options', $id ) );
			if ( $feed ) {
				$row->object_type = 'feed';
				$row->object_id   = $feed;
			}
		} elseif ( 'event_cover' === $row->type && $this->table_exists( $wpdb->prefix . 'zenc_group_events' ) ) {
			// The event holds the cover's address; its file name is unique.
			$group = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE cover_image LIKE %s LIMIT 1', $wpdb->prefix . 'zenc_group_events', '%' . $wpdb->esc_like( wp_basename( (string) $row->path ) ) ) );
			if ( $group ) {
				$row->object_type = 'event';
				$row->object_id   = $group;
			}
		} elseif ( 'reaction_icon' === $row->type && in_array( $id, $this->reaction_icons(), true ) ) {
			$row->object_type = 'settings';
			$row->object_id   = 0;
		}
		return $row;
	}

	/** @return int[] */
	private function reaction_icons(): array {
		$settings = get_option( self::REACTIONS_OPTION, [] );
		$items    = is_array( $settings ) ? (array) ( $settings['reactions'] ?? [] ) : [];
		return array_values( array_filter( array_map( 'intval', array_column( $items, 'icon_id' ) ) ) );
	}

	private function on( string $context, string $kind ): bool {
		return '' === $kind ? Contexts::enabled( $context ) : Contexts::kind_enabled( $context, $kind );
	}

	// ── Moving what already exists ──────────────────────────────────────────

	/**
	 * @return array{status:string,cursor:int,done:int,total:int,finished_at:?string}
	 */
	public static function state(): array {
		$state = get_option( self::STATE, [] );
		return wp_parse_args( is_array( $state ) ? $state : [], [
			'status'      => 'idle',
			'cursor'      => 0,
			'done'        => 0,
			'total'       => 0,
			'finished_at' => null,
		] );
	}

	/** Look at every attachment again, in batches. */
	public function start_sync(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'zenc_attachments';
		if ( ! $this->table_exists( $table ) || ! $this->enabled() ) {
			return;
		}
		if ( 'running' !== self::state()['status'] ) {
			update_option( self::STATE, [
				'status'      => 'running',
				'cursor'      => 0,
				'done'        => 0,
				'total'       => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type IS NOT NULL OR type IN (%s, %s, %s)', $table, self::REFERENCED[0], self::REFERENCED[1], self::REFERENCED[2] ) ),
				'finished_at' => null,
			], false );
		}
		Queue::enqueue( self::SYNC_HOOK, [ (int) self::state()['cursor'] ] );
	}

	public function sync_batch( $cursor = 0 ): void {
		global $wpdb;
		$state = self::state();
		if ( 'running' !== $state['status'] || Queue::is_paused() || ! Manager::available() ) {
			return;
		}
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE (object_type IS NOT NULL OR type IN (%s, %s, %s)) AND id > %d ORDER BY id ASC LIMIT %d', $wpdb->prefix . 'zenc_attachments', self::REFERENCED[0], self::REFERENCED[1], self::REFERENCED[2], (int) $state['cursor'], self::BATCH ) ) );
		foreach ( $ids as $id ) {
			$this->sync_attachment( $id );
			$state['cursor'] = $id;
			++$state['done'];
		}
		if ( count( $ids ) < self::BATCH ) {
			$this->sync_avatars();
			$state['status']      = 'done';
			$state['finished_at'] = gmdate( 'c' );
		}
		update_option( self::STATE, $state, false );
		if ( 'running' === $state['status'] ) {
			Queue::enqueue( self::SYNC_HOOK, [ $state['cursor'] ] );
		}
	}

	public function sync_group( $group_id, $after = 0 ): void {
		global $wpdb;
		if ( ! $this->table_exists( $wpdb->prefix . 'zenc_feeds' ) ) {
			return;
		}
		$feeds = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE group_id = %d AND id > %d ORDER BY id ASC LIMIT %d', $wpdb->prefix . 'zenc_feeds', (int) $group_id, (int) $after, self::BATCH ) ) );
		$ids = $this->ids_of_feeds( $feeds );
		// Event covers follow the group too.
		$events = $wpdb->prefix . 'zenc_group_events';
		if ( ! $after && $this->table_exists( $events ) ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT cover_image FROM %i WHERE group_id = %d', $events, (int) $group_id ) ) as $cover ) {
				if ( $cover ) {
					$ids = array_merge( $ids, array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE type = %s AND path LIKE %s', $wpdb->prefix . 'zenc_attachments', 'event_cover', '%' . $wpdb->esc_like( wp_basename( $cover ) ) ) ) ) );
				}
			}
		}
		foreach ( $ids as $id ) {
			$this->sync_attachment( $id );
		}
		if ( count( $feeds ) === self::BATCH ) {
			Queue::enqueue( self::GROUP_HOOK, [ (int) $group_id, (int) end( $feeds ) ] );
		}
	}

	/** Gravatar copies have a file but no attachment record. */
	private function sync_avatars(): void {
		$folder = trailingslashit( wp_get_upload_dir()['basedir'] ) . 'zencommunity/avatars/';
		foreach ( (array) glob( $folder . 'gravatar-*' ) as $file ) {
			if ( preg_match( '/gravatar-(\d+)-/', wp_basename( $file ), $m ) && $this->on( self::OPEN, 'profile_images' ) ) {
				Manager::upload( $file, Ref::of( self::OPEN, (int) $m[1] ), [ 'variant' => 'avatar' ] );
			}
		}
	}

	public function reconcile_own_files(): void {
		$this->schedule();
		if ( $this->enabled() ) {
			$this->start_sync();
		}
	}

	/** @return int[] Attachments of these posts and their comments. */
	private function ids_of_feeds( array $feeds ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'zenc_attachments';
		$ids   = [];
		if ( ! $this->table_exists( $table ) ) {
			return $ids;
		}
		foreach ( array_filter( array_map( 'intval', $feeds ) ) as $feed ) {
			$ids = array_merge( $ids, (array) $wpdb->get_col( $wpdb->prepare(
				"SELECT id FROM %i WHERE (object_type = 'feed' AND object_id = %d) OR (object_type = 'comment' AND parent_object_type = 'feed' AND parent_object_id = %d)",
				$table,
				$feed,
				$feed
			) ) );
		}
		$polls = $wpdb->prefix . 'zenc_poll_options';
		if ( $this->table_exists( $polls ) ) {
			foreach ( array_filter( array_map( 'intval', $feeds ) ) as $feed ) {
				$ids = array_merge( $ids, (array) $wpdb->get_col( $wpdb->prepare( 'SELECT media_id FROM %i WHERE feed_id = %d AND media_id > 0', $polls, $feed ) ) );
			}
		}
		return array_map( 'intval', $ids );
	}

	// ── Who may open a private file ─────────────────────────────────────────

	/**
	 * Asked of ZenCommunity each time. When it can't be established, no.
	 */
	public function may_open( int $source_id, int $user_id ): bool {
		if ( $user_id && user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		$row = $this->attachment( $source_id );
		if ( ! $row ) {
			return false;
		}
		$object = (int) $row->object_id;

		try {
			switch ( (string) $row->object_type ) {
				case 'feed':
				case 'comment':
					$feed = $this->feed_of( $row );
					if ( ! $feed || ! class_exists( '\ZenCommunity\Database\Models\Feed' ) || ! \ZenCommunity\Database\Models\Feed::user_can_view_status( (array) $feed, $user_id ) ) {
						return false;
					}
					$group = (int) $feed->group_id;
					return ! $group || 'public' === $this->privacy( $group ) || ( $user_id && \ZenCommunity\Database\Models\Group::is_member_of( $user_id, $group ) );

				case 'event':
					return 'public' === $this->privacy( $object ) || ( $user_id && \ZenCommunity\Database\Models\Group::is_member_of( $user_id, $object ) );

				case 'message':
					$message = $user_id ? $this->row( 'zenc_messages', $object ) : null;
					$class   = $message && ! empty( $message->group_id )
						? '\ZenCommunityPro\Addons\Messaging\Database\Models\GroupMessage'
						: '\ZenCommunityPro\Addons\Messaging\Database\Models\PrivateMessage';
					if ( ! $message || ! class_exists( $class ) ) {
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
					if ( 'conversation' === $row->object_type ) {
						$reply = $this->row( 'zenc_ticket_conversations', $object );
						// An internal note is for staff.
						if ( ! $reply || ( ! empty( $reply->is_note ) && ! $this->is_agent( $user_id ) ) ) {
							return false;
						}
						$object = (int) $reply->ticket_id;
					}
					$class::user_can_view_ticket( $object, $user_id ); // Throws when refused.
					return true;

				case 'story':
					$class = '\ZenCommunityPro\Addons\Stories\Database\Models\Story';
					return $user_id && class_exists( $class ) && null !== $class::viewable( $object, $user_id );

				case 'live_chat':
					$message = $user_id ? $this->row( 'zenc_live_chat_messages', $object ) : null;
					$class   = '\ZenCommunityPro\Addons\LiveChat\Database\Models\LiveChat';
					if ( ! $message || ! class_exists( $class ) ) {
						return false;
					}
					return $this->is_agent( $user_id ) || $class::is_owned_by( (int) $message->chat_id, $user_id );
			}
		} catch ( \Throwable $e ) {
			return false;
		}
		return false;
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

	private function is_agent( int $user_id ): bool {
		$class = '\ZenCommunity\Classes\RoleManager';
		return class_exists( $class ) && method_exists( $class, 'user_has_global_perm' ) && $class::user_has_global_perm( $user_id, 'reply_ticket' );
	}

	/** The file on this server behind a stored path, which may omit a subfolder. */
	private static function file_of( string $stored ): string {
		$model = '\ZenCommunity\Database\Models\Attachment';
		$file  = class_exists( $model ) && method_exists( $model, 'stored_path_to_absolute' ) ? (string) $model::stored_path_to_absolute( $stored ) : '';
		return $file;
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
		static $known = [];
		if ( empty( $known[ $table ] ) ) {
			$known[ $table ] = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
		}
		return $known[ $table ];
	}
}
