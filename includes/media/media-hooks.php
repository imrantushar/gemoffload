<?php
namespace GemOffload\Media;

use GemOffload\Contexts;
use GemOffload\Integrations\Integrations;
use GemOffload\Items\Fingerprint;
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Jobs\DownloadBackJob;
use GemOffload\Jobs\Queue;
use GemOffload\Keys;
use GemOffload\Manager;
use GemOffload\Ref;
use GemOffload\Settings;
use GemOffload\Utils\Conflicts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Media library lifecycle: offload after WordPress has written every image
 * size, record each object in the items table, rewrite URLs at render time
 * (never in the database). Switching the plugin off is a full rollback.
 */
final class MediaHooks {

	/** Set by an admin ticking "Private". */
	const PRIVATE_META = '_gemoffload_private';

	/**
	 * Products that made the file private, e.g. ['academy.course_files'].
	 * It stays private after the product stops using it (a deleted lesson,
	 * a removed submission) until an admin unticks "Private": a file that
	 * was once protected never becomes public by itself.
	 */
	const PRIVATE_BY_META = '_gemoffload_private_by';

	/** @var array<int,true> replaced files to record when the request ends */
	private static array $later = [];

	public static function init(): void {
		// Objects already stored must still be cleaned up and brought back
		// when needed, even while another offload plugin owns the media URLs.
		add_action( 'delete_attachment', [ self::class, 'on_delete' ], 10, 1 );
		add_filter( 'get_attached_file', [ self::class, 'attached_file' ], 99, 2 );

		if ( Conflicts::media_blocked() ) {
			return;
		}

		add_filter( 'wp_generate_attachment_metadata', [ self::class, 'on_metadata' ], 99, 2 );
		add_filter( 'wp_update_attachment_metadata', [ self::class, 'on_metadata' ], 99, 2 );

		UrlRewriter::init();
		Optimizers::init();

		if ( is_admin() ) {
			add_filter( 'attachment_fields_to_edit', [ self::class, 'fields_to_edit' ], 20, 2 );
			add_filter( 'attachment_fields_to_save', [ self::class, 'fields_to_save' ], 20, 2 );
			add_filter( 'manage_media_columns', [ self::class, 'columns' ] );
			add_action( 'manage_media_custom_column', [ self::class, 'column' ], 10, 2 );
		}
	}

	public static function offload_enabled(): bool {
		return Manager::available() && (bool) Settings::value( 'media.offload', true ) && Contexts::enabled( Contexts::MEDIA );
	}

	/**
	 * Runs on both metadata filters; sync_attachment() is idempotent, so the
	 * second call finds nothing to do.
	 */
	public static function on_metadata( $metadata, $attachment_id ) {
		if ( is_array( $metadata ) && self::offload_enabled() ) {
			if ( self::file_replaced( (int) $attachment_id ) ) {
				self::sync_later( (int) $attachment_id );
			} else {
				self::sync_attachment( (int) $attachment_id, $metadata );
			}
		}
		return $metadata;
	}

	/**
	 * Whether the attachment now points at a different file than the one stored:
	 * an image edit, "Restore original" or a media replacement.
	 */
	private static function file_replaced( int $attachment_id ): bool {
		$item = ItemRepository::find_variant( 'attachment', $attachment_id );
		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		return $item && '' !== $file && trailingslashit( wp_get_upload_dir()['basedir'] ) . $file !== $item->local_path;
	}

	/**
	 * WordPress records the files it keeps for "Restore original" after it has
	 * saved the new metadata, so wait until the request is done writing.
	 */
	private static function sync_later( int $attachment_id ): void {
		if ( ! self::$later ) {
			add_action( 'shutdown', [ self::class, 'sync_replaced' ], 3 );
		}
		self::$later[ $attachment_id ] = true;
	}

	public static function sync_replaced(): void {
		$ids         = array_keys( self::$later );
		self::$later = [];
		foreach ( $ids as $id ) {
			ItemRepository::forget( 'attachment', $id );
			self::sync_attachment( $id );
		}
	}

	/**
	 * Make the items table match the attachment's files: queue new or changed
	 * variants, delete objects for variants that are gone.
	 */
	public static function sync_attachment( int $attachment_id, ?array $metadata = null ): void {
		if ( ! Manager::available() || 'attachment' !== get_post_type( $attachment_id ) ) {
			return;
		}

		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' === $file ) {
			return;
		}

		$metadata    = $metadata ?? wp_get_attachment_metadata( $attachment_id, true );
		$metadata    = is_array( $metadata ) ? $metadata : [];
		$variants    = self::variants( $file, $metadata );
		$variants   += self::backup_variants( $attachment_id, $file, $variants );
		$private     = self::is_private( $attachment_id );
		$context_key = $private ? Contexts::MEDIA_PRIVATE : Contexts::MEDIA;
		$context     = Contexts::get( $context_key );

		if ( ! $context || ! $context['enabled'] ) {
			return;
		}

		// Nowhere private to put it: leave what is stored exactly as it is.
		if ( $private && ! Settings::has_private_bucket() ) {
			return;
		}

		$visibility = $context['visibility'];
		$bucket     = Settings::bucket_for( $visibility );
		$basedir    = trailingslashit( wp_get_upload_dir()['basedir'] );
		$existing   = ItemRepository::for_source( 'attachment', $attachment_id, true );
		$existing   = self::follow_files( $attachment_id, $existing, $variants, $basedir );

		/**
		 * Filters whether a public media file is offloaded. Asked only before
		 * anything of it is stored; what is already in the cloud keeps being
		 * kept up to date. Private files are not asked about: leaving one on
		 * the server would leave it open to anyone with its address.
		 *
		 *     add_filter( 'gemoffload/should_offload', function ( $offload, $id, $path ) {
		 *         return $offload && filesize( $path ) <= 5 * MB_IN_BYTES;
		 *     }, 10, 3 );
		 *
		 * @param bool   $offload       Default true.
		 * @param int    $attachment_id The media file.
		 * @param string $path          Its main file on this server.
		 */
		if ( ! $private && ! $existing && ! apply_filters( 'gemoffload/should_offload', true, $attachment_id, $basedir . $file ) ) {
			return;
		}

		$variants   = self::with_sidecars( $variants, $existing, $basedir );
		$prefix     = Keys::prefix_of( $existing );
		$uuid       = $existing['original']->meta['uuid'] ?? str_replace( '-', '', wp_generate_uuid4() );
		$time       = (int) get_post_time( 'U', true, $attachment_id );
		$keys       = [];

		foreach ( $variants as $variant => $relative ) {
			$path = $basedir . $relative;
			$item = $existing[ $variant ] ?? null;

			// Rewritten under the same name since the upload.
			$changed  = $item && $item->is_synced() && $item->local_path === $path && Fingerprint::changed( $item );
			$own_uuid = $changed ? str_replace( '-', '', wp_generate_uuid4() ) : (string) ( $item->meta['uuid'] ?? $uuid );
			$revision = Keys::revision_for( $context['path'], $path, $item, (bool) $changed );
			$key      = Keys::build( $context['path'], [
				'prefix'   => $prefix,
				'context'  => 'media',
				'id'       => $attachment_id,
				'filename' => wp_basename( $relative ),
				'file'     => $relative,
				'uuid'     => $own_uuid,
				'time'     => $time ? $time : time(),
				'revision' => $revision,
			] );

			// A WebP or AVIF copy lives beside the file it was made from, so its
			// address is that file's address with the other name.
			$source = self::sidecar_source( $variant );
			if ( '' !== $source ) {
				if ( ! isset( $keys[ $source ] ) ) {
					continue;
				}
				$key = ( false === strrpos( $keys[ $source ], '/' ) ? '' : substr( $keys[ $source ], 0, strrpos( $keys[ $source ], '/' ) + 1 ) ) . wp_basename( $relative );
				if ( $changed && $item->object_key === $key && $item->bucket === $bucket ) {
					ItemRepository::update( $item->id, [
						'status'     => Item::PENDING,
						'size_bytes' => (int) filesize( $path ),
						'attempts'   => 0,
					] );
					Queue::enqueue( Queue::UPLOAD, [ $item->id ] );
					continue;
				}
			}
			$keys[ $variant ] = $key;

			// An earlier version of the image, kept for "Restore original": leave
			// its object where it is, even when its server copy is gone.
			if ( $item && 0 === strpos( $variant, 'backup:' ) && $item->bucket === $bucket && $item->local_path === $path ) {
				if ( Item::PENDING === $item->status ) {
					Queue::enqueue( Queue::UPLOAD, [ $item->id ] );
				}
				continue;
			}

			if ( $item && $item->object_key === $key && $item->bucket === $bucket ) {
				if ( $item->local_path !== $path ) {
					ItemRepository::update( $item->id, [ 'local_path' => $path ] );
				}
				if ( Item::PENDING === $item->status ) {
					Queue::enqueue( Queue::UPLOAD, [ $item->id ] );
				}
				continue;
			}

			// Moving an offloaded file (e.g. to the private bucket) needs it on disk first.
			if ( $item && ! file_exists( $path ) && $item->is_synced() && 'removed' === $item->local_state && $item->local_path === $path ) {
				DownloadBackJob::restore( $item );
			}

			if ( ! file_exists( $path ) ) {
				continue;
			}

			if ( $item ) {
				Manager::queue_delete_object( $item );
			}

			$new = ItemRepository::upsert( [
				'source_type' => 'attachment',
				'source_id'   => $attachment_id,
				'variant'     => $variant,
				'provider'    => Settings::value( 'provider' ),
				'bucket'      => $bucket,
				'object_key'  => $key,
				'visibility'  => $visibility,
				'mime_type'   => Manager::mime_type( $path ),
				'size_bytes'  => (int) filesize( $path ),
				'etag'        => '',
				'status'      => Item::PENDING,
				'local_state' => 'present',
				'local_path'  => $path,
				'attempts'    => 0,
				'last_error'  => '',
				'meta'        => [
					'context'  => $context_key,
					'filename' => wp_basename( $relative ),
					'uuid'     => $own_uuid,
					'revision' => $revision,
					'prefix'   => $prefix,
				],
			] );

			Queue::enqueue( Queue::UPLOAD, [ $new->id ] );
		}

		foreach ( $existing as $variant => $item ) {
			if ( ! isset( $variants[ $variant ] ) ) {
				Manager::queue_delete_object( $item );
			}
		}

		ItemRepository::forget( 'attachment', $attachment_id );
	}

	/**
	 * Files WordPress keeps so an edited image can be restored.
	 *
	 * @return array<string,string> variant => path relative to uploads
	 */
	private static function backup_variants( int $attachment_id, string $file, array $variants ): array {
		$backups = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		$dir     = dirname( ltrim( $file, '/' ) );
		$dir     = '.' === $dir ? '' : trailingslashit( $dir );
		$out     = [];

		foreach ( is_array( $backups ) ? $backups : [] as $name => $data ) {
			if ( empty( $data['file'] ) ) {
				continue;
			}
			$relative = $dir . wp_basename( $data['file'] );
			if ( ! in_array( $relative, $variants, true ) && ! in_array( $relative, $out, true ) ) {
				$out[ substr( 'backup:' . $name, 0, 57 ) ] = $relative;
			}
		}
		return $out;
	}

	/**
	 * An image edit gives each size a new file and keeps the old one as a
	 * backup; "Restore original" swaps them back. Move each stored object to the
	 * variant its file now belongs to, so no version is deleted or uploaded
	 * twice, even when its server copy is gone.
	 *
	 * @param Item[] $existing
	 * @return Item[]
	 */
	private static function follow_files( int $attachment_id, array $existing, array $variants, string $basedir ): array {
		$by_path = [];
		foreach ( $existing as $name => $item ) {
			$by_path[ $item->local_path ] = $name;
		}

		$moves = [];
		foreach ( $variants as $variant => $relative ) {
			$path = $basedir . $relative;
			$old  = $by_path[ $path ] ?? null;
			if ( null !== $old && $old !== $variant && ( ! isset( $existing[ $variant ] ) || $existing[ $variant ]->local_path !== $path ) ) {
				$moves[ $variant ] = $existing[ $old ];
			}
		}
		if ( ! $moves ) {
			return $existing;
		}

		// Two steps, so a variant name freed by one move can be taken by another.
		foreach ( $moves as $item ) {
			ItemRepository::update( $item->id, [ 'variant' => '#' . $item->id ] );
		}
		foreach ( $moves as $variant => $item ) {
			$taken = ItemRepository::find_variant( 'attachment', $attachment_id, $variant );
			if ( $taken ) {
				Manager::queue_delete_object( $taken );
			}
			ItemRepository::update( $item->id, [ 'variant' => $variant ] );
		}

		return ItemRepository::for_source( 'attachment', $attachment_id, true );
	}

	/**
	 * Add each file's WebP and AVIF copies. A copy already stored stays listed
	 * while its source is, even after its server copy was removed.
	 */
	private static function with_sidecars( array $variants, array $existing, string $basedir ): array {
		$out = $variants;
		foreach ( $variants as $variant => $relative ) {
			foreach ( Optimizers::sidecars( $relative ) as $sidecar ) {
				if ( ! in_array( $sidecar, $out, true ) ) {
					$out[ self::sidecar_name( $variant, $sidecar ) ] = $sidecar;
				}
			}
		}

		$base = wp_normalize_path( $basedir );
		foreach ( $existing as $name => $item ) {
			$source = self::sidecar_source( (string) $name );
			$path   = wp_normalize_path( $item->local_path );
			if ( '' === $source || isset( $out[ $name ] ) || ! isset( $variants[ $source ] ) || 'removed' !== $item->local_state || 0 !== strpos( $path, $base ) ) {
				continue;
			}
			$relative = substr( $path, strlen( $base ) );
			// Only while the source keeps the name the copy was made from.
			if ( 0 === strpos( wp_basename( $relative ), (string) pathinfo( $variants[ $source ], PATHINFO_FILENAME ) . '.' ) ) {
				$out[ $name ] = $relative;
			}
		}
		return $out;
	}

	private static function sidecar_name( string $variant, string $file ): string {
		return substr( $variant, 0, 50 ) . '+' . strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
	}

	/** The variant a sidecar belongs to, or '' for an ordinary variant. */
	private static function sidecar_source( string $variant ): string {
		$at = strrpos( $variant, '+' );
		return false !== $at && in_array( substr( $variant, $at + 1 ), [ 'webp', 'avif' ], true ) ? substr( $variant, 0, $at ) : '';
	}

	// ── Privacy ─────────────────────────────────────────────────────────────

	public static function is_private( int $attachment_id ): bool {
		return (bool) get_post_meta( $attachment_id, self::PRIVATE_META, true ) || [] !== self::private_by( $attachment_id );
	}

	/**
	 * @return string[] integration keys
	 */
	public static function private_by( int $attachment_id ): array {
		$by = get_post_meta( $attachment_id, self::PRIVATE_BY_META, true );
		return is_array( $by ) ? array_values( array_filter( $by, 'is_string' ) ) : [];
	}

	/**
	 * Whether a product already made this file private and it is stored
	 * that way (or can't be stored at all right now).
	 */
	public static function is_protected( int $attachment_id, string $by ): bool {
		if ( ! in_array( $by, self::private_by( $attachment_id ), true ) ) {
			return false;
		}
		if ( ! self::offload_enabled() ) {
			return true;
		}
		$item = ItemRepository::find_variant( 'attachment', $attachment_id );
		return $item && $item->is_private();
	}

	/**
	 * A product needs this file private: record it, and move the file to the
	 * private bucket (uploaded, checked, then removed from the public one).
	 */
	public static function claim( int $attachment_id, string $by ): void {
		if ( Conflicts::media_blocked() ) {
			return;
		}

		if ( ! Settings::has_private_bucket() ) {
			return;
		}

		$list = self::private_by( $attachment_id );
		if ( ! in_array( $by, $list, true ) ) {
			$list[] = $by;
			update_post_meta( $attachment_id, self::PRIVATE_BY_META, $list );
		}

		if ( self::offload_enabled() ) {
			$item = ItemRepository::find_variant( 'attachment', $attachment_id, 'original' );
			if ( ! $item || ! $item->is_private() ) {
				self::sync_attachment( $attachment_id );
			}
		}
	}

	/**
	 * Variant name => path relative to uploads. A file used by two sizes is
	 * stored once, under the first.
	 *
	 * @return array<string,string>
	 */
	public static function variants( string $file, array $metadata ): array {
		$file = ltrim( $file, '/' );
		$dir  = dirname( $file );
		$dir  = '.' === $dir ? '' : trailingslashit( $dir );

		$variants = [ 'original' => $file ];

		if ( ! empty( $metadata['original_image'] ) ) {
			$variants['original_image'] = $dir . $metadata['original_image'];
		}

		foreach ( (array) ( $metadata['sizes'] ?? [] ) as $size => $data ) {
			if ( empty( $data['file'] ) ) {
				continue;
			}
			$relative = $dir . $data['file'];
			if ( in_array( $relative, $variants, true ) ) {
				continue;
			}
			$variants[ substr( (string) $size, 0, 64 ) ] = $relative;
		}

		// Modern Image Formats records its WebP and AVIF files in the metadata.
		$sources = [ 'original' => $metadata['sources'] ?? [] ];
		foreach ( (array) ( $metadata['sizes'] ?? [] ) as $size => $data ) {
			$sources[ (string) $size ] = $data['sources'] ?? [];
		}
		foreach ( $sources as $name => $formats ) {
			foreach ( (array) $formats as $format ) {
				$relative = empty( $format['file'] ) ? '' : $dir . wp_basename( $format['file'] );
				if ( '' !== $relative && isset( $variants[ $name ] ) && ! in_array( $relative, $variants, true ) && preg_match( '/\.(webp|avif)$/i', $relative ) ) {
					$variants[ self::sidecar_name( (string) $name, $relative ) ] = $relative;
				}
			}
		}

		return $variants;
	}

	public static function on_delete( $attachment_id ): void {
		if ( ! Settings::mirrors_delete() ) {
			self::keep_cloud_copies( (int) $attachment_id );
		} elseif ( Manager::available() ) {
			Manager::delete( Ref::attachment( (int) $attachment_id ) );
		}
	}

	/**
	 * Forget a deleted media file without touching what reached the bucket.
	 * Anything only half sent is still cleared away.
	 */
	private static function keep_cloud_copies( int $attachment_id ): void {
		foreach ( ItemRepository::for_source( 'attachment', $attachment_id, true ) as $item ) {
			if ( $item->is_synced() ) {
				ItemRepository::delete( $item->id );
			} else {
				Manager::queue_delete_object( $item );
			}
		}
		ItemRepository::forget( 'attachment', $attachment_id );
	}

	/**
	 * A removed original comes back when something asks for the file:
	 * image editing, thumbnail regeneration, plugins reading it from disk.
	 */
	public static function attached_file( $file, $attachment_id ) {
		if ( ! $file || file_exists( $file ) || ! self::download_on_demand() ) {
			return $file;
		}

		$wanted = wp_normalize_path( (string) $file );
		foreach ( ItemRepository::for_source( 'attachment', (int) $attachment_id ) as $item ) {
			if ( wp_normalize_path( $item->local_path ) === $wanted && $item->is_synced() && 'removed' === $item->local_state ) {
				DownloadBackJob::restore( $item, true );
				break;
			}
		}

		return $file;
	}

	private static function download_on_demand(): bool {
		$default = is_admin() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI );

		/**
		 * Whether a removed original may be downloaded when it is asked for.
		 * Off on ordinary front-end page views, which don't need the file.
		 *
		 * @param bool $default
		 */
		return (bool) apply_filters( 'gemoffload/download_on_demand', $default );
	}

	// ── Media library UI ────────────────────────────────────────────────────

	public static function fields_to_edit( array $fields, \WP_Post $post ): array {
		if ( ! Manager::available() ) {
			return $fields;
		}

		$private = self::is_private( $post->ID );
		$label   = self::status_label( $post->ID );
		$uses    = Integrations::uses( $post->ID );
		$blocked = ! $private && ! Settings::has_private_bucket();

		$html  = '<p style="margin:0 0 6px">' . esc_html( $label ) . '</p>';
		$html .= '<label><input type="checkbox" name="attachments[' . (int) $post->ID . '][gemoffload_private]" value="1" ' . checked( $private, true, false ) . disabled( (bool) $uses || $blocked, true, false ) . ' /> ';
		$html .= esc_html__( 'Private: keep in the private bucket and serve through a signed URL after an access check', 'gemoffload' ) . '</label>';

		if ( $blocked && ! $uses ) {
			$html .= '<p class="description" style="margin:6px 0 0">' . esc_html( self::no_private_bucket_message() ) . '</p>';
		}

		if ( $uses ) {
			// Products decide while they use the file; the box can't be unticked.
			$html .= '<p class="description" style="margin:6px 0 0">' . esc_html__( 'Kept private because it is used by:', 'gemoffload' ) . '</p><ul style="margin:4px 0 0 16px;list-style:disc">';
			foreach ( $uses as $key => $reasons ) {
				$integration = Integrations::get( $key );
				foreach ( array_slice( $reasons, 0, 5 ) as $reason ) {
					$html .= '<li>' . esc_html( ( $integration ? $integration->label() . ': ' : '' ) . $reason ) . '</li>';
				}
			}
			$html .= '</ul>';
		} elseif ( self::private_by( $post->ID ) ) {
			$html .= '<p class="description" style="margin:6px 0 0">' . esc_html__( 'Made private by a product that no longer uses it. It stays private until you untick the box.', 'gemoffload' ) . '</p>';
		}

		$html .= '<input type="hidden" name="attachments[' . (int) $post->ID . '][gemoffload_present]" value="1" />';

		$fields['gemoffload'] = [
			'label' => __( 'Cloud storage', 'gemoffload' ),
			'input' => 'html',
			'html'  => $html,
		];

		return $fields;
	}

	public static function fields_to_save( array $post, array $attachment ): array {
		if ( empty( $attachment['gemoffload_present'] ) || empty( $post['ID'] ) ) {
			return $post;
		}

		self::set_private( (int) $post['ID'], ! empty( $attachment['gemoffload_private'] ) );

		return $post;
	}

	/**
	 * An admin ticks or unticks "Private". Ignored while a product uses the
	 * file (the product decides then), and refused without a private bucket.
	 *
	 * @return bool Whether the choice was applied.
	 */
	public static function set_private( int $id, bool $want ): bool {
		if ( Integrations::uses( $id ) ) {
			return false;
		}

		if ( $want && ! self::is_private( $id ) && ! Settings::has_private_bucket() ) {
			return false;
		}

		if ( $want !== self::is_private( $id ) ) {
			if ( $want ) {
				update_post_meta( $id, self::PRIVATE_META, 1 );
			} else {
				delete_post_meta( $id, self::PRIVATE_META );
				delete_post_meta( $id, self::PRIVATE_BY_META );
			}
			if ( Manager::available() ) {
				self::sync_attachment( $id );
			}
		}
		return true;
	}

	public static function no_private_bucket_message(): string {
		return __( 'Marking files private needs a private bucket that is not publicly readable. Add one under GemOffload → Settings → Connection.', 'gemoffload' );
	}

	public static function columns( array $columns ): array {
		$columns['gemoffload'] = __( 'Cloud', 'gemoffload' );
		return $columns;
	}

	public static function column( string $column, int $post_id ): void {
		if ( 'gemoffload' !== $column ) {
			return;
		}
		$item  = ItemRepository::find_variant( 'attachment', $post_id );
		$color = [
			Item::SYNCED    => '#16A34A',
			Item::PENDING   => '#EAB308',
			Item::UPLOADING => '#006BFF',
			Item::FAILED    => '#DC2626',
		];
		$dot = $item ? ( $color[ $item->status ] ?? '#A2ADB9' ) : '#A2ADB9';
		printf(
			'<span title="%1$s" style="display:inline-flex;align-items:center;gap:6px"><span style="width:8px;height:8px;border-radius:50%%;background:%2$s"></span>%3$s</span>',
			esc_attr( $item && $item->last_error ? $item->last_error : '' ),
			esc_attr( $dot ),
			esc_html( self::status_label( $post_id ) )
		);
	}

	public static function status_label( int $attachment_id ): string {
		$item = ItemRepository::find_variant( 'attachment', $attachment_id );
		if ( ! $item ) {
			return __( 'Local only', 'gemoffload' );
		}

		$labels = [
			Item::SYNCED    => __( 'In the cloud', 'gemoffload' ),
			Item::PENDING   => __( 'Waiting to upload', 'gemoffload' ),
			Item::UPLOADING => __( 'Uploading', 'gemoffload' ),
			Item::FAILED    => __( 'Upload failed', 'gemoffload' ),
			Item::DELETING  => __( 'Removing', 'gemoffload' ),
		];

		$label = $labels[ $item->status ] ?? $item->status;
		if ( $item->is_private() ) {
			$label .= ' · ' . __( 'private', 'gemoffload' );
		}
		if ( 'removed' === $item->local_state ) {
			$label .= ' · ' . __( 'not on this server', 'gemoffload' );
		}
		return $label;
	}
}
