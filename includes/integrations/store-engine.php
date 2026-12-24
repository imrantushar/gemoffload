<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;
use GemOffload\Items\Fingerprint;
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Items\LocalCopy;
use GemOffload\Keys;
use GemOffload\Manager;
use GemOffload\Media\UrlRewriter;
use GemOffload\Ref;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * StoreEngine: downloadable product files are private.
 *
 * Files attached to a membership plan are made private the same way and open
 * for the plan's members.
 *
 * Documents suppliers send through StoreEngine Pro's supplier portal (licences,
 * certificates, the certificate of a shipment line) are made private and open
 * for store staff alone: one supplier's papers are never another's.
 *
 * A product's downloadable files go to the private bucket: media library
 * files are moved there, files kept outside the media library (for example
 * in storeengine_uploads) are copied there and also stay on the server.
 *
 * Buyers never get a bucket address up front. StoreEngine's own download
 * link still does every check (order paid, download permission, expiry,
 * login); only then, instead of reading the file from disk, the buyer is
 * sent to a signed link that works for a few minutes. If the file isn't in
 * the cloud yet, StoreEngine serves it from the server as before.
 *
 * Invoices aren't stored: StoreEngine builds them from the order when asked,
 * so there is nothing to put in a bucket.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery -- product meta looked up by value.
 */
final class StoreEngine extends Integration {

	const KEY      = 'storeengine.downloads';
	const RELEASES = 'storeengine.releases';
	const BACKUPS  = 'storeengine.backups';

	/** Query argument of StoreEngine Pro's signed reward download link. */
	const REWARD_QUERY = 'storeengine_reward_file';
	const META_KEY = '_storeengine_product_downloadable_files';

	/** Files attached to a membership plan (an access group). */
	const PLAN_META = '_storeengine_membership_attachments';

	/** Download name StoreEngine settled on for the current request. */
	private string $filename = '';

	/** @var int[]|null Attachments of supplier documents and certificates, read once per request. */
	private ?array $supplier_files = null;

	public function key(): string {
		return self::KEY;
	}

	public function label(): string {
		return __( 'StoreEngine', 'gemoffload' );
	}

	public function detected(): bool {
		return defined( 'STOREENGINE_VERSION' ) && class_exists( '\StoreEngine\Classes\DownloadHandler' );
	}

	public function kinds(): array {
		return [
			'media_downloads' => [
				'label'       => __( 'Downloads from the media library', 'gemoffload' ),
				'description' => __( 'Ebooks, software, templates, music and other files picked from the media library. Moved to the private bucket.', 'gemoffload' ),
			],
			'other_downloads' => [
				'label'       => __( 'Downloads stored elsewhere on this server', 'gemoffload' ),
				'description' => __( 'Files outside the media library, such as storeengine_uploads. Copied to the private bucket; the server keeps its copy.', 'gemoffload' ),
			],
			'releases'        => [
				'label'       => __( 'Licensed release files', 'gemoffload' ),
				'description' => __( 'Plugin and theme packages for licence updates. Copied to the private bucket and downloaded from there; the server keeps its copy.', 'gemoffload' ),
				'opt_in'      => true,
			],
			'reward_files'    => [
				'label'       => __( 'Crowdfunding reward files', 'gemoffload' ),
				'description' => __( 'Digital rewards. Made private and handed out through the backer\'s reward link.', 'gemoffload' ),
				'opt_in'      => true,
			],
			'return_photos'   => [
				'label'       => __( 'Return photos', 'gemoffload' ),
				'description' => __( 'Photos and videos customers send with a return. Opened only by that customer and store staff.', 'gemoffload' ),
				'opt_in'      => true,
			],
			'supplier_documents' => [
				'label'       => __( 'Supplier documents', 'gemoffload' ),
				'description' => __( 'Licences, certificates and other papers suppliers upload in StoreEngine Pro\'s supplier portal, and the certificates of their shipments. Made private and opened only by store staff.', 'gemoffload' ),
				'opt_in'      => true,
			],
			'membership_files' => [
				'label'       => __( 'Membership plan downloads', 'gemoffload' ),
				'description' => __( 'Files attached to a membership plan. Made private and opened only by the plan\'s active members and administrators.', 'gemoffload' ),
				'opt_in'      => true,
			],
			'data_backups'    => [
				'label'       => __( 'Store data backups', 'gemoffload' ),
				'description' => __( 'StoreEngine\'s own backup archives. Copied to the private bucket once a day.', 'gemoffload' ),
				'opt_in'      => true,
			],
		];
	}

	/**
	 * No page of its own under the StoreEngine menu: the switches live in
	 * StoreEngine's Settings, on the Cloud storage tab.
	 */
	public function menu_slug(): string {
		return '';
	}

	public function request_marker(): string {
		return 'storeengine';
	}

	public function register_context(): void {
		Contexts::register( self::KEY, [
			'label'       => __( 'StoreEngine downloadable files', 'gemoffload' ),
			'description' => __( 'Files customers buy, and the other private files switched on below. Kept in the private bucket. A purchased download is handed out only through StoreEngine\'s download link, after it checks the order, then as a signed link that expires in minutes. Point-of-sale customer files, CSV imports and exports, settings transfers and invoice fonts stay on this server; encrypted backups can include the customer files.', 'gemoffload' ),
			'visibility'  => 'private',
			'path'        => 'private/storeengine/{id}/{uuid}/{filename}',
			'source'      => 'StoreEngine',
			'locked'      => [ 'visibility' ],
			'kinds'       => $this->kinds(),
		] );

		// Switched by the sub-switches of the context above.
		foreach ( [ self::RELEASES => __( 'StoreEngine release files', 'gemoffload' ), self::BACKUPS => __( 'StoreEngine data backups', 'gemoffload' ) ] as $key => $label ) {
			Contexts::register( $key, [
				'label'      => $label,
				'visibility' => 'private',
				'path'       => 'private/{context}/{uuid}/{filename}',
				'source'     => 'StoreEngine',
				'locked'     => [ 'visibility' ],
				'internal'   => true,
			] );
		}
	}

	public function contexts(): array {
		return [ self::KEY, self::RELEASES, self::BACKUPS ];
	}

	public function hooks(): void {
		add_filter( 'sanitize_post_meta_' . self::META_KEY, [ $this, 'canonical_files' ], 5 );
		add_action( 'added_post_meta', [ $this, 'on_meta' ], 10, 4 );
		add_action( 'updated_post_meta', [ $this, 'on_meta' ], 10, 4 );
		add_action( 'deleted_post_meta', [ $this, 'on_meta' ], 10, 4 );
		add_action( 'before_delete_post', [ $this, 'on_delete_product' ], 10, 1 );

		add_filter( 'storeengine/downloads/attachment_filename', [ $this, 'remember_filename' ], 99, 1 );
		add_filter( 'storeengine/downloads/file_download_method', [ $this, 'send_from_cloud' ], 99, 3 );

		// Return photos: tied to a return by this meta, or by the shipping proof.
		add_action( 'added_post_meta', [ $this, 'on_return_meta' ], 10, 3 );
		add_action( 'updated_post_meta', [ $this, 'on_return_meta' ], 10, 3 );
		add_action( 'storeengine/return/shipped_by_customer', [ $this, 'on_return_shipped' ], 10, 2 );

		// Reward files: StoreEngine fires nothing when a tier is saved.
		add_filter( 'rest_request_after_callbacks', [ $this, 'after_rest' ], 10, 3 );
		add_filter( 'get_attached_file', [ $this, 'reward_file' ], 100, 2 );
	}

	public function on_return_meta( $meta_id, $object_id, $meta_key ): void {
		if ( '_storeengine_return_id' === $meta_key ) {
			$this->protect( [ (int) $object_id ] );
		}
	}

	public function on_return_shipped( $return_id, $data = [] ): void {
		$this->protect( (array) ( $data['proof_attachment_ids'] ?? [] ) );
	}

	public function after_rest( $response, $handler, $request ) {
		if ( $request instanceof \WP_REST_Request && 'GET' !== $request->get_method() && false !== strpos( $request->get_route(), 'storeengine' ) && preg_match( '#reward|campaign#', $request->get_route() ) && $this->kind_on( 'reward_files' ) ) {
			$this->protect( $this->reward_ids() );
		}
		// Supplier documents, and the certificates sent with a shipment: StoreEngine Pro fires nothing when they are saved.
		if ( $request instanceof \WP_REST_Request && 'GET' !== $request->get_method() && preg_match( '#^/storeengine/v1/(portal/documents|supplier-portal/(documents|purchase-orders/\d+/shipments))#', $request->get_route() ) && $this->kind_on( 'supplier_documents' ) ) {
			$this->supplier_files = null;
			$this->protect( $this->supplier_file_ids() );
		}
		return $response;
	}

	/**
	 * A reward link checks the file on disk before sending it. When the local
	 * copy was removed, hand it a temporary one outside uploads; the download
	 * itself is then redirected to the cloud (see send_from_cloud()).
	 *
	 * @param string $file
	 * @param int    $attachment_id
	 * @return string
	 */
	public function reward_file( $file, $attachment_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- StoreEngine verifies the link's signature.
		if ( empty( $_GET[ self::REWARD_QUERY ] ) || ! $file || file_exists( $file ) ) {
			return $file;
		}
		$copy = Manager::local_copy( Ref::attachment( (int) $attachment_id ) );
		return is_wp_error( $copy ) ? $file : $copy;
	}

	// ── Saving products ─────────────────────────────────────────────────────

	/**
	 * Store the local uploads URL even when the seller picked the file while
	 * the media modal was showing cloud URLs, so products never depend on
	 * this plugin to keep working.
	 *
	 * @param mixed $files
	 * @return mixed
	 */
	public function canonical_files( $files ) {
		if ( ! is_array( $files ) ) {
			return $files;
		}
		foreach ( $files as $key => $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['file'] ) && is_string( $entry['file'] ) ) {
				$files[ $key ]['file'] = UrlRewriter::canonical_url( $entry['file'] );
			}
		}
		return $files;
	}

	public function on_meta( $meta_ids, $object_id, $meta_key, $meta_value ): void {
		if ( self::META_KEY === $meta_key ) {
			$this->sync_product( (int) $object_id );
		} elseif ( self::PLAN_META === $meta_key ) {
			$this->protect( self::plan_file_ids( $meta_value ) );
		}
	}

	public function on_delete_product( $post_id ): void {
		if ( $this->is_product( (int) $post_id ) && Manager::available() ) {
			Manager::delete( Ref::of( self::KEY, (int) $post_id ) );
		}
	}

	/**
	 * Bring one product's files into line: media library files are made
	 * private, other local files are copied to the private bucket, and copies
	 * of files the product no longer offers are deleted.
	 */
	public function sync_product( int $product_id ): void {
		if ( ! $this->enabled() || ! Manager::available() ) {
			return;
		}

		$attachments = [];
		$own         = [];

		foreach ( $this->files( $product_id ) as $entry ) {
			$file = (string) ( $entry['file'] ?? '' );
			if ( '' === $file ) {
				continue;
			}
			$attachment_id = UrlRewriter::attachment_for_url( $file );
			if ( $attachment_id ) {
				$attachments[] = $attachment_id;
				continue;
			}
			// Switched off: the cloud copy is deleted below, the server's stays.
			$path = $this->kind_on( 'other_downloads' ) ? $this->local_path( $file ) : null;
			if ( $path ) {
				$own[ self::variant( $file ) ] = $path;
			}
		}

		$this->protect( $attachments );

		foreach ( $own as $variant => $path ) {
			Manager::upload( $path, Ref::of( self::KEY, $product_id ), [ 'variant' => $variant ] );
		}

		foreach ( ItemRepository::for_source( self::KEY, $product_id, true ) as $variant => $item ) {
			if ( ! isset( $own[ $variant ] ) ) {
				Manager::queue_delete_object( $item );
			}
		}
		ItemRepository::forget( self::KEY, $product_id );
	}

	// ── Downloading ─────────────────────────────────────────────────────────

	public function remember_filename( $filename ) {
		$this->filename = (string) $filename;
		return $filename;
	}

	/**
	 * Runs inside StoreEngine's download(), after every permission check.
	 * When the file is in the cloud, send the buyer there and stop;
	 * otherwise let StoreEngine serve it from disk as usual.
	 *
	 * @param string $method
	 * @param string $file_path
	 * @param int    $product_id
	 * @return string
	 */
	public function send_from_cloud( $method, $file_path, $product_id ) {
		if ( ! $this->enabled() || ! Manager::available() ) {
			return $method;
		}

		$file = (string) $file_path;

		if ( $this->is_release( $file ) ) {
			$item = $this->kind_on( 'releases' ) ? $this->mirror( self::RELEASES, $file ) : null;
			return $this->redirect_to( $item, $method, (int) $product_id );
		}

		// The temporary copy made for a reward link: send the stored object.
		$temporary = LocalCopy::item_for_path( $file );
		if ( $temporary ) {
			return $this->redirect_to( $temporary, $method, (int) $product_id );
		}

		$attachment_id = UrlRewriter::attachment_for_url( $file );

		if ( $attachment_id ) {
			// Products saved before the plugin was set up get protected now.
			$this->protect( [ $attachment_id ] );
			$item = ItemRepository::find_variant( 'attachment', $attachment_id );
		} else {
			$item = ItemRepository::find_variant( self::KEY, (int) $product_id, self::variant( $file ) );
			if ( ! $item && $this->local_path( $file ) ) {
				$this->sync_product( (int) $product_id );
			}
		}

		return $this->redirect_to( $item, $method, (int) $product_id );
	}

	/**
	 * Redirect to a signed link and stop, or return $method so StoreEngine
	 * serves the file from disk.
	 */
	private function redirect_to( $item, $method, int $product_id ) {
		if ( ! $item || ! $item->is_synced() ) {
			return $method;
		}

		$url = Manager::signed_url_for( $item, [
			'filename'    => '' !== $this->filename ? $this->filename : $item->filename(),
			'disposition' => 'attachment',
		] );
		if ( is_wp_error( $url ) ) {
			return $method;
		}

		/**
		 * Fires before a buyer is sent to a signed download link.
		 *
		 * @param \GemOffload\Items\Item $item       The stored file.
		 * @param int                         $product_id Product.
		 */
		do_action( 'gemoffload/storeengine/download', $item, (int) $product_id );

		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		wp_redirect( $url, 302 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- signed provider URL.
		exit;
	}

	// ── Integration ─────────────────────────────────────────────────────────

	public function uses( int $attachment_id, bool $all_kinds = false ): array {
		$reasons = [];
		if ( $this->kind_on( 'media_downloads', $all_kinds ) ) {
			foreach ( $this->products_using( $attachment_id ) as $product_id => $name ) {
				/* translators: 1: file name, 2: product name */
				$reasons[] = sprintf( __( 'Download "%1$s" of product "%2$s"', 'gemoffload' ), $name, get_the_title( $product_id ) );
			}
		}
		if ( $this->kind_on( 'reward_files', $all_kinds ) && in_array( $attachment_id, $this->reward_ids(), true ) ) {
			$reasons[] = __( 'Crowdfunding reward file', 'gemoffload' );
		}
		if ( $this->kind_on( 'membership_files', $all_kinds ) ) {
			foreach ( $this->plans_with( $attachment_id ) as $plan_id ) {
				/* translators: %s: membership plan name */
				$reasons[] = sprintf( __( 'Download of membership plan "%s"', 'gemoffload' ), get_the_title( $plan_id ) );
			}
		}
		if ( $this->kind_on( 'supplier_documents', $all_kinds ) && in_array( $attachment_id, $this->supplier_file_ids(), true ) ) {
			$reasons[] = __( 'Supplier document', 'gemoffload' );
		}
		if ( $this->kind_on( 'return_photos', $all_kinds ) ) {
			foreach ( $this->returns_with( $attachment_id ) as $return ) {
				/* translators: %d: return number */
				$reasons[] = sprintf( __( 'Photo of return #%d', 'gemoffload' ), (int) $return->id );
			}
		}
		return $reasons;
	}

	/**
	 * Downloads and rewards are only handed out through StoreEngine's checked
	 * links, which go straight to a signed URL, so the plain private link opens
	 * them for editors and admins alone. A return photo also opens for the
	 * customer who sent it and for staff who handle orders, a membership
	 * plan's file for the members StoreEngine currently lets in, and a supplier
	 * document for shop managers.
	 */
	public function grants( int $attachment_id ): bool {
		$user = get_current_user_id();
		if ( ! $user ) {
			return false;
		}
		foreach ( $this->returns_with( $attachment_id ) as $return ) {
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- StoreEngine's capabilities.
			if ( (int) $return->customer_id === $user || current_user_can( 'manage_storeengine_shop_manager' ) || current_user_can( 'edit_storeengine_orders' ) ) {
				return true;
			}
		}
		foreach ( $this->plans_with( $attachment_id ) as $plan_id ) {
			if ( self::is_member( $user, $plan_id ) ) {
				return true;
			}
		}
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- StoreEngine's capability.
		if ( current_user_can( 'manage_storeengine_shop_manager' ) && in_array( $attachment_id, $this->supplier_file_ids(), true ) ) {
			return true;
		}
		return false;
	}

	public function all_attachment_ids(): array {
		$ids = [];
		if ( $this->kind_on( 'media_downloads' ) ) {
			foreach ( $this->all_products() as $files ) {
				foreach ( $files as $entry ) {
					$ids[] = UrlRewriter::attachment_for_url( (string) ( $entry['file'] ?? '' ) );
				}
			}
		}
		if ( $this->kind_on( 'reward_files' ) ) {
			$ids = array_merge( $ids, $this->reward_ids() );
		}
		if ( $this->kind_on( 'membership_files' ) ) {
			foreach ( $this->all_plans() as $files ) {
				$ids = array_merge( $ids, $files );
			}
		}
		if ( $this->kind_on( 'supplier_documents' ) ) {
			$ids = array_merge( $ids, $this->supplier_file_ids() );
		}
		if ( $this->kind_on( 'return_photos' ) ) {
			foreach ( [ 'request_attachment_ids', 'proof_attachment_ids' ] as $column ) {
				foreach ( $this->column( 'storeengine_returns', $column ) as $list ) {
					$ids = array_merge( $ids, array_map( 'intval', explode( ',', $list ) ) );
				}
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/** Releases and backups sit in folders no hook announces. */
	public function pick_up( int $limit ): void {
		parent::pick_up( $limit );
		if ( $this->enabled() ) {
			$this->mirror_all();
		}
	}

	public function reconcile_own_files(): void {
		foreach ( array_keys( $this->all_products() ) as $product_id ) {
			$this->sync_product( (int) $product_id );
		}
		if ( $this->enabled() ) {
			$this->mirror_all();
		}
	}

	private function mirror_all(): void {
		$uploads = wp_get_upload_dir()['basedir'];
		if ( $this->kind_on( 'releases' ) ) {
			$this->mirror_folders( self::RELEASES, [ $uploads . '/storeengine_uploads/versioned-files', $uploads . '/storeengine-free-versions' ], '/\\.zip$/i' );
		}
		if ( $this->kind_on( 'data_backups' ) ) {
			$this->mirror_folders( self::BACKUPS, [ $uploads . '/storeengine_uploads/backups' ], '/^storeengine-(backup|prerestore)[a-z0-9-]*\\.zip$/i' );
		}
	}

	private function is_release( string $file ): bool {
		$path = wp_normalize_path( $file );
		return false === strpos( $path, '..' ) && (bool) preg_match( '#/(storeengine_uploads/versioned-files|storeengine-free-versions)/#', $path ) && 0 === strpos( $path, wp_normalize_path( wp_get_upload_dir()['basedir'] ) . '/' );
	}

	/** Keep a cloud copy of one file that also stays on the server. */
	private function mirror( string $context, string $path ) {
		if ( ! is_file( $path ) ) {
			return null;
		}
		$id   = (int) sprintf( '%u', crc32( Keys::relative_to_uploads( $path ) ) );
		$item = ItemRepository::find_variant( $context, $id );
		if ( $item && $item->is_synced() && ! Fingerprint::changed( $item ) ) {
			return $item;
		}
		if ( ! $item || ! in_array( $item->status, [ Item::PENDING, Item::UPLOADING ], true ) ) {
			Manager::upload( $path, Ref::of( $context, $id ) );
		}
		return null;
	}

	/**
	 * Copy up every matching file, and delete cloud copies of files that are
	 * gone from the server.
	 *
	 * @param string[] $folders
	 */
	private function mirror_folders( string $context, array $folders, string $pattern ): void {
		foreach ( $folders as $folder ) {
			if ( ! is_dir( $folder ) ) {
				continue;
			}
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $folder, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				if ( $file->isFile() && preg_match( $pattern, $file->getFilename() ) ) {
					$this->mirror( $context, wp_normalize_path( $file->getPathname() ) );
				}
			}
		}
		foreach ( ItemRepository::query( [ 'context' => $context, 'per_page' => 100 ] )['items'] as $item ) {
			if ( ! file_exists( $item->local_path ) && 'present' === $item->local_state ) {
				Manager::queue_delete_object( $item );
			}
		}
	}

	/**
	 * @return int[] Attachments offered by any reward tier.
	 */
	private function reward_ids(): array {
		$ids = [];
		foreach ( $this->column( 'storeengine_donation_rewards', 'download_ids' ) as $json ) {
			$ids = array_merge( $ids, array_map( 'intval', (array) json_decode( $json, true ) ) );
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Attachments of supplier documents and of shipment line certificates.
	 * Empty without StoreEngine Pro's suppliers add-on, whose tables they sit in.
	 *
	 * @return int[]
	 */
	private function supplier_file_ids(): array {
		if ( null === $this->supplier_files ) {
			$ids = array_merge(
				$this->column( 'storeengine_supplier_documents', 'attachment_id' ),
				$this->column( 'storeengine_po_shipment_lines', 'cert_attachment_id' )
			);
			$this->supplier_files = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		}
		return $this->supplier_files;
	}

	/**
	 * Asked of StoreEngine each time, so an expired or cancelled member is
	 * refused. Without its membership add-on, nobody is a member.
	 */
	private static function is_member( int $user_id, int $plan_id ): bool {
		$access = '\StoreEngine\Addons\Membership\Access';
		try {
			return class_exists( $access ) && true === $access::user_has_group_access( $user_id, $plan_id );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Attachment IDs in a plan's file list, which holds IDs or entries with one.
	 *
	 * @param mixed $files
	 * @return int[]
	 */
	private static function plan_file_ids( $files ): array {
		$ids = [];
		foreach ( (array) maybe_unserialize( $files ) as $file ) {
			$ids[] = is_array( $file ) ? (int) ( $file['id'] ?? 0 ) : (int) $file;
		}
		return array_values( array_filter( $ids ) );
	}

	/**
	 * @return array<int,int[]> plan ID => attachment IDs
	 */
	private function all_plans(): array {
		global $wpdb;
		$out = [];
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::PLAN_META ) ) as $row ) {
			$ids = self::plan_file_ids( $row->meta_value );
			if ( $ids ) {
				$out[ (int) $row->post_id ] = $ids;
			}
		}
		return $out;
	}

	/**
	 * @return int[] Plans that offer this attachment.
	 */
	private function plans_with( int $attachment_id ): array {
		return array_keys( array_filter( $this->all_plans(), function ( array $ids ) use ( $attachment_id ) {
			return in_array( $attachment_id, $ids, true );
		} ) );
	}

	/**
	 * @return object[] Returns that carry this attachment.
	 */
	private function returns_with( int $attachment_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'storeengine_returns';
		if ( ! $this->table_exists( $table ) ) {
			return [];
		}
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT id, customer_id FROM %i WHERE FIND_IN_SET(%d, request_attachment_ids) OR FIND_IN_SET(%d, proof_attachment_ids)',
			$table,
			$attachment_id,
			$attachment_id
		) );
	}

	private function column( string $name, string $column ): array {
		global $wpdb;
		$table = $wpdb->prefix . $name;
		if ( ! $this->table_exists( $table ) ) {
			return [];
		}
		return array_filter( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i', $column, $table ) ) );
	}

	private function table_exists( string $table ): bool {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	// ── Lookups ─────────────────────────────────────────────────────────────

	/**
	 * @return array<int,string> product id => download name
	 */
	private function products_using( int $attachment_id ): array {
		global $wpdb;

		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' === $file ) {
			return [];
		}

		// Narrow by the file's name, then confirm each entry really is it.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
			self::META_KEY,
			'%' . $wpdb->esc_like( pathinfo( $file, PATHINFO_FILENAME ) ) . '%'
		) );

		$out = [];
		foreach ( (array) $rows as $row ) {
			foreach ( (array) maybe_unserialize( $row->meta_value ) as $entry ) {
				if ( is_array( $entry ) && ! empty( $entry['file'] ) && UrlRewriter::attachment_for_url( (string) $entry['file'] ) === $attachment_id ) {
					$out[ (int) $row->post_id ] = (string) ( $entry['name'] ?? wp_basename( $file ) );
				}
			}
		}
		return $out;
	}

	/**
	 * @return array<int,array> product id => downloadable files
	 */
	private function all_products(): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' AND meta_value <> 'a:0:{}'",
			self::META_KEY
		) );

		$out = [];
		foreach ( (array) $rows as $row ) {
			$files = maybe_unserialize( $row->meta_value );
			if ( is_array( $files ) && $files ) {
				$out[ (int) $row->post_id ] = $files;
			}
		}
		return $out;
	}

	private function files( int $product_id ): array {
		$files = get_post_meta( $product_id, self::META_KEY, true );
		return is_array( $files ) ? array_filter( $files, 'is_array' ) : [];
	}

	/**
	 * A file on this server that isn't in the media library, resolved the
	 * way StoreEngine resolves it, and only inside the uploads folder.
	 */
	private function local_path( string $file ): ?string {
		$parsed = \StoreEngine\Classes\DownloadHandler::parse_file_path( $file );
		if ( ! empty( $parsed['remote_file'] ) ) {
			return null;
		}

		$path    = realpath( (string) $parsed['file_path'] );
		$uploads = realpath( wp_get_upload_dir()['basedir'] );
		if ( ! $path || ! $uploads || ! is_file( $path ) || 0 !== strpos( wp_normalize_path( $path ), trailingslashit( wp_normalize_path( $uploads ) ) ) ) {
			return null;
		}
		return $path;
	}

	/** One row per file, found again from the stored file string. */
	private static function variant( string $file ): string {
		return 'file-' . md5( trim( $file ) );
	}

	private function is_product( int $post_id ): bool {
		return class_exists( '\StoreEngine\Utils\Helper' ) && \StoreEngine\Utils\Helper::PRODUCT_POST_TYPE === get_post_type( $post_id );
	}
}
