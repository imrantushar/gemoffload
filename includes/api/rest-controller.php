<?php
namespace GemOffload\Api;

use GemOffload\Backups\Readiness;
use GemOffload\Contexts;
use GemOffload\Http\StorageException;
use GemOffload\Items\Item;
use GemOffload\Integrations\Integrations;
use GemOffload\Integrations\ProductCatalog;
use GemOffload\Items\ItemRepository;
use GemOffload\Jobs\DownloadBackJob;
use GemOffload\Media\MediaHooks;
use GemOffload\Media\OldAddress;
use GemOffload\Jobs\MigrateJob;
use GemOffload\Jobs\Queue;
use GemOffload\Manager;
use GemOffload\Providers\Presets;
use GemOffload\Providers\S3CompatibleDriver;
use GemOffload\Ref;
use GemOffload\Security\BucketCheck;
use GemOffload\Security\Credentials;
use GemOffload\Settings;
use GemOffload\Utils\Conflicts;
use GemOffload\Utils\Helper;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for the admin app, under gemoffload/v1. Administrators only.
 */
final class RestController {

	const NS = 'gemoffload/v1';

	public static function init(): void {
		add_action( 'rest_api_init', [ self::class, 'routes' ] );
	}

	public static function routes(): void {
		$admin = [ self::class, 'can_manage' ];

		register_rest_route( self::NS, '/settings', [
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'get_settings' ],
				'permission_callback' => $admin,
			],
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'save_settings' ],
				'permission_callback' => [ self::class, 'can_connect' ],
			],
		] );

		$routes = [
			'/connection/test'     => [ 'POST', 'test_connection' ],
			'/connection/cors'     => [ 'POST', 'configure_cors' ],
			'/status'              => [ 'GET', 'status' ],
			'/items'               => [ 'GET', 'items' ],
			'/items/retry'         => [ 'POST', 'retry_items' ],
			'/attachment'          => [ 'GET', 'attachment' ],
			'/attachment/save'     => [ 'POST', 'attachment_save' ],
			'/migration/start'     => [ 'POST', 'migration_start' ],
			'/migration/stop'      => [ 'POST', 'migration_stop' ],
			'/download-back/start' => [ 'POST', 'download_back_start' ],
			'/download-back/stop'  => [ 'POST', 'download_back_stop' ],
			'/queue/resume'        => [ 'POST', 'queue_resume' ],
			'/queue/pause'         => [ 'POST', 'queue_pause' ],
			'/menu'                => [ 'GET', 'menu' ],
			'/products'            => [ 'GET', 'products' ],
		];

		foreach ( $routes as $route => $def ) {
			register_rest_route( self::NS, $route, [
				'methods'             => $def[0],
				'callback'            => [ self::class, $def[1] ],
				'permission_callback' => 0 === strpos( $route, '/connection/' ) ? [ self::class, 'can_connect' ] : $admin,
			] );
		}
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Changing where files go needs a super admin on a network: the main
	 * site's bucket also receives backups of every site.
	 */
	public static function can_connect(): bool {
		return self::can_manage() && ( ! is_multisite() || ! is_main_site() || current_user_can( 'manage_network_options' ) );
	}

	// ── Settings ────────────────────────────────────────────────────────────

	public static function get_settings(): WP_REST_Response {
		return new WP_REST_Response( self::settings_payload() );
	}

	public static function save_settings( WP_REST_Request $request ) {
		$body = (array) $request->get_json_params();

		// Where the details are kept is checked before anything is written, and
		// a stored copy is cleared once they are kept in wp-config.php.
		$invalid = self::check_key_source( $body );
		if ( is_wp_error( $invalid ) ) {
			return $invalid;
		}

		// Connecting, or letting the server copy go, is when a backup matters.
		if ( self::moves_data( $body ) ) {
			$unsafe = Readiness::guard( ! empty( $body['acknowledge_backup'] ) );
			if ( $unsafe ) {
				return $unsafe;
			}
		}

		if ( isset( $body['credentials'] ) && is_array( $body['credentials'] ) ) {
			$provider = (string) ( $body['settings']['provider'] ?? Settings::get()['provider'] );
			$provider = in_array( $provider, Settings::PROVIDERS, true ) ? $provider : 'r2';

			Credentials::save(
				(string) ( $body['credentials']['access_key_id'] ?? '' ),
				sanitize_text_field( (string) ( $body['credentials']['secret_access_key'] ?? '' ) ),
				$provider
			);

			// Keys typed for the other providers, kept for when they're chosen.
			foreach ( (array) ( $body['credentials']['profiles'] ?? [] ) as $key => $keys ) {
				if ( $key !== $provider && in_array( $key, Settings::PROVIDERS, true ) && is_array( $keys ) ) {
					Credentials::save_profile( $key, (string) ( $keys['access_key_id'] ?? '' ), sanitize_text_field( (string) ( $keys['secret_access_key'] ?? '' ) ) );
				}
			}
		}

		if ( isset( $body['settings'] ) && is_array( $body['settings'] ) ) {
			Settings::save( $body['settings'] );
		}

		Manager::reset_driver();

		return new WP_REST_Response( self::settings_payload() );
	}

	/**
	 * Whether a settings save starts moving data: it switches cloud storage on,
	 * makes uploads give up their server copy, or switches a plugin's file type
	 * on. Each is a change from what is saved now, so saving other settings
	 * later is never held up.
	 */
	private static function moves_data( array $body ): bool {
		$new = isset( $body['settings'] ) && is_array( $body['settings'] ) ? $body['settings'] : [];
		$now = Settings::get();

		if ( ! empty( $new['enabled'] ) && empty( $now['enabled'] ) ) {
			return true;
		}
		$was = (string) ( $now['media']['local_files'] ?? 'keep' );
		$is  = (string) ( $new['media']['local_files'] ?? $was );
		if ( 'keep' === $was && in_array( $is, [ 'remove_sizes', 'remove_all' ], true ) ) {
			return true;
		}

		// A plugin's file type switched on starts moving that plugin's files.
		foreach ( (array) ( $new['contexts'] ?? [] ) as $key => $post ) {
			$context = Contexts::get( (string) $key );
			if ( ! $context || ! is_array( $post ) ) {
				continue;
			}
			$on_now = ! empty( $context['enabled'] );
			if ( ! empty( $post['enabled'] ) && ! $on_now ) {
				return true;
			}
			foreach ( (array) ( $post['kinds'] ?? [] ) as $kind => $want ) {
				if ( $want && ( ! $on_now || empty( $context['kinds'][ $kind ]['enabled'] ) ) && isset( $context['kinds'][ $kind ] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Check the choice of where the account ID and access keys are kept, the
	 * way the choice is meant: in wp-config.php the constants have to be there,
	 * and the stored copy is emptied so the secret isn't kept twice; in the
	 * database the fields have to be filled in once cloud storage is on.
	 *
	 * Changes $body to empty the stored keys. A request that doesn't carry the
	 * choice (an older caller) is left alone.
	 *
	 * @return WP_Error|null
	 */
	private static function check_key_source( array &$body ) {
		$settings = isset( $body['settings'] ) && is_array( $body['settings'] ) ? $body['settings'] : [];
		$mode     = (string) ( $settings['keys_in'] ?? '' );
		if ( ! in_array( $mode, Settings::KEYS_IN, true ) ) {
			return null;
		}

		$provider = (string) ( $settings['provider'] ?? Settings::get()['provider'] );
		if ( Settings::constant_present( 'provider' ) && in_array( GEMOFFLOAD_PROVIDER, Settings::PROVIDERS, true ) ) {
			$provider = 'wp_config' === $mode ? (string) GEMOFFLOAD_PROVIDER : $provider;
		}
		$provider = in_array( $provider, Settings::PROVIDERS, true ) ? $provider : 'r2';
		$required = Settings::required_constants( $provider );

		if ( 'wp_config' === $mode ) {
			$missing = [];
			foreach ( $required as $field ) {
				if ( ! Settings::constant_present( $field ) ) {
					$missing[] = Settings::CONFIG_CONSTANTS[ $field ];
				}
			}
			if ( $missing ) {
				return new WP_Error(
					'gemoffload_config_missing',
					sprintf(
						/* translators: %s: constant names */
						__( 'wp-config.php is chosen, but these constants are not defined there yet: %s. Add them, or choose Database.', 'gemoffload' ),
						implode( ', ', $missing )
					),
					[ 'status' => 400, 'missing' => $missing ]
				);
			}

			// Kept in wp-config.php: nothing of it stays in the database.
			$body['credentials']['access_key_id']     = '';
			$body['credentials']['secret_access_key'] = '';
			unset( $body['credentials']['profiles'][ $provider ] );
			$body['settings']['endpoint']['account_id'] = '';
			unset( $body['settings']['profiles'][ $provider ]['endpoint']['account_id'] );
			return null;
		}

		// In the database: nothing to check until cloud storage is on, so other
		// settings can still be saved before the connection is filled in.
		if ( empty( $settings['enabled'] ) ) {
			return null;
		}

		$missing = [];
		if ( in_array( 'account_id', $required, true ) && '' === preg_replace( '/[^a-f0-9]/i', '', (string) ( $settings['endpoint']['account_id'] ?? '' ) ) ) {
			$missing[] = __( 'Account ID', 'gemoffload' );
		}
		$credentials = isset( $body['credentials'] ) && is_array( $body['credentials'] ) ? $body['credentials'] : [];
		if ( '' === preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $credentials['access_key_id'] ?? '' ) ) ) {
			$missing[] = __( 'Access key ID', 'gemoffload' );
		}
		$posted = sanitize_text_field( (string) ( $credentials['secret_access_key'] ?? '' ) );
		// The masked value means "keep the stored one".
		$has_secret = '' !== $posted && ( ! Credentials::is_mask( $posted ) || '' !== Credentials::secret_for( $provider ) );
		if ( ! $has_secret ) {
			$missing[] = __( 'Secret access key', 'gemoffload' );
		}
		if ( $missing ) {
			return new WP_Error(
				'gemoffload_keys_missing',
				sprintf(
					/* translators: %s: field names */
					__( 'The details are kept in the database, so these are needed: %s.', 'gemoffload' ),
					implode( ', ', $missing )
				),
				[ 'status' => 400, 'missing' => $missing ]
			);
		}

		return null;
	}

	/** The built-in products and what each still needs: nothing, activating or installing. */
	public static function products(): array {
		return ProductCatalog::status();
	}

	private static function settings_payload(): array {
		return [
			'settings'    => Settings::get(),
			'credentials' => Credentials::for_display(),
			'providers'   => Presets::catalog(),
			'contexts'    => Contexts::all(),
			'old_address_failing' => OldAddress::failing(),
			'private_bucket' => [
				'usable'  => Settings::has_private_bucket(),
				'exposed' => BucketCheck::exposed(),
			],
			'conflicts'   => Conflicts::active(),
			'backup'      => Readiness::status(),
			'auto_path_prefix' => Settings::automatic_path_prefix(),
			'site_origin' => self::origin( home_url() ),
			'constants'   => [
				'encryption_key' => defined( 'GEMOFFLOAD_KEY' ),
			],
		];
	}

	// ── Connection ──────────────────────────────────────────────────────────

	/**
	 * Tests the form as it stands, saved or not: put, head and delete a probe
	 * object in each configured bucket.
	 */
	public static function test_connection( WP_REST_Request $request ): WP_REST_Response {
		list( $settings, $creds ) = self::draft_connection( (array) $request->get_json_params() );

		if ( '' === $creds->access_key_id || '' === $creds->secret_access_key ) {
			return new WP_REST_Response( [
				'ok'      => false,
				'results' => [],
				'message' => __( 'Enter the access key ID and secret access key first.', 'gemoffload' ),
			] );
		}

		$driver  = S3CompatibleDriver::from_settings( $settings, $creds );
		$results = [];
		$tested  = [];

		foreach ( [ 'public', 'private' ] as $role ) {
			$bucket = $settings['buckets'][ $role ]['name'] ?? '';
			if ( '' === $bucket || in_array( $bucket, $tested, true ) ) {
				continue;
			}
			$tested[] = $bucket;
			$report   = $driver->test( $bucket );

			if ( 'private' === $role && $report['ok'] ) {
				$private           = BucketCheck::EXPOSED !== BucketCheck::run( $driver, $settings, $bucket );
				$report['steps'][] = [
					'name' => 'private',
					'ok'   => $private,
					'ms'   => 0,
				];
				if ( ! $private ) {
					$report['ok']    = false;
					$report['error'] = [
						'code'    => 'PublicBucket',
						'message' => __( 'Anyone can read this bucket without signing in.', 'gemoffload' ),
						'hint'    => __( 'Turn on "Block public access" (or remove the public domain), then test again. No private files are uploaded until then.', 'gemoffload' ),
					];
				}
			}

			$results[] = [
				'role'   => $role,
				'report' => $report,
			];
		}

		if ( empty( $results ) ) {
			return new WP_REST_Response( [
				'ok'      => false,
				'results' => [],
				'message' => __( 'Enter at least one bucket name.', 'gemoffload' ),
			] );
		}

		$ok = ! in_array( false, array_map( function ( $r ) {
			return (bool) $r['report']['ok'];
		}, $results ), true );

		// A good test clears a pause caused by bad settings.
		if ( $ok && Queue::is_paused() && 'manual' !== Queue::state()['reason'] ) {
			Queue::resume();
		}

		return new WP_REST_Response( [
			'ok'      => $ok,
			'results' => $results,
		] );
	}

	public static function configure_cors( WP_REST_Request $request ) {
		$which    = sanitize_key( (string) ( $request->get_param( 'bucket' ) ?? 'both' ) );
		$settings = Settings::get();
		$origins  = array_values( array_unique( array_filter( [
			self::origin( home_url() ),
			self::origin( site_url() ),
			self::origin( admin_url() ),
		] ) ) );

		$done = [];
		try {
			foreach ( [ 'public', 'private' ] as $role ) {
				$bucket = $settings['buckets'][ $role ]['name'];
				if ( '' === $bucket || ( 'both' !== $which && $which !== $role ) || in_array( $bucket, $done, true ) ) {
					continue;
				}
				Manager::driver()->put_cors( $bucket, $origins );
				$done[] = $bucket;
			}
		} catch ( StorageException $e ) {
			return new WP_Error( 'gemoffload_cors_failed', $e->getMessage() . ' ' . $e->hint(), [ 'status' => 400 ] );
		}

		return new WP_REST_Response( [
			'ok'      => true,
			'buckets' => $done,
			'origins' => $origins,
		] );
	}

	// ── Status and files ────────────────────────────────────────────────────

	public static function status(): WP_REST_Response {
		$settings = Settings::get();
		$stats    = ItemRepository::stats();
		$warnings = [];

		if ( $stats['oldest_pending'] && strtotime( $stats['oldest_pending'] ) < time() - 15 * MINUTE_IN_SECONDS ) {
			$warnings[] = [
				'type'    => 'warning',
				'message' => __( 'Uploads have been waiting over 15 minutes. WP-Cron may be disabled or blocked on this host; run "wp gemoffload run" or set up a real cron job.', 'gemoffload' ),
			];
		}
		if ( 'r2' === $settings['provider'] && $settings['buckets']['public']['name'] && ! $settings['buckets']['public']['public_url'] ) {
			$warnings[] = [
				'type'    => 'warning',
				'message' => __( 'R2 serves public files only through a custom domain or the r2.dev subdomain. Add a Public URL, or public files keep being served from this server.', 'gemoffload' ),
			];
		}
		if ( BucketCheck::exposed() ) {
			$warnings[] = [
				'type'    => 'error',
				'message' => __( 'The private bucket is publicly readable: anyone could download the files in it. Block public access, then test the connection. No private files are uploaded until then.', 'gemoffload' ),
			];
		} elseif ( $settings['enabled'] && ! Settings::has_private_bucket() ) {
			$warnings[] = [
				'type'    => 'info',
				'message' => __( 'Files can\'t be marked private until you add a private bucket that is separate from the public one.', 'gemoffload' ),
			];
		}
		$shared = ItemRepository::count_private_in( (string) $settings['buckets']['public']['name'] );
		if ( $shared ) {
			$warnings[] = [
				'type'    => 'warning',
				'message' => sprintf(
					/* translators: %d: number of objects */
					__( '%d private objects are still in the public bucket. Add a private bucket, then run "Offload existing media" to move them.', 'gemoffload' ),
					$shared
				),
			];
		}
		$failing = OldAddress::failing();
		if ( $failing ) {
			$warnings[] = [
				'type'    => 'warning',
				'message' => sprintf(
					/* translators: %s: file extensions */
					__( 'This server doesn\'t pass missing %s files to WordPress, so protected plugin files of these types stay on the server and open at their old address. Send missing files in uploads to index.php, as WordPress\'s standard rules do.', 'gemoffload' ),
					implode( ', ', $failing )
				),
			];
		}
		$waiting = Integrations::waiting();
		if ( $waiting && $settings['enabled'] ) {
			$warnings[] = [
				'type'    => 'warning',
				'message' => sprintf(
					/* translators: %s: product names */
					__( 'Add a private bucket to protect %s files. Until then they stay where they are and are not moved into the public bucket.', 'gemoffload' ),
					Integrations::labels( $waiting )
				),
			];
		}
		$active = Integrations::active();
		if ( $active && $settings['enabled'] ) {
			$warnings[] = [
				'type'    => 'info',
				'message' => sprintf(
					/* translators: %s: product names */
					__( 'Protecting files for %s: they go to the private bucket and open only after an access check.', 'gemoffload' ),
					Integrations::labels( $active )
				),
			];
		}
		if ( 'aws' === $settings['provider'] ) {
			$warnings[] = [
				'type'    => 'info',
				'message' => __( 'Amazon S3 charges for every GB downloaded. Cloudflare R2 has no egress fees and suits large paid downloads and video.', 'gemoffload' ),
			];
		}

		return new WP_REST_Response( [
			'enabled'       => (bool) $settings['enabled'],
			'configured'    => Settings::is_configured(),
			'available'     => Manager::available(),
			'provider'      => $settings['provider'],
			'buckets'       => $settings['buckets'],
			'media'         => $settings['media'],
			'stats'         => $stats,
			'queue'         => array_merge( Queue::state(), Queue::stats() ),
			'migration'     => MigrateJob::state(),
			'download_back' => DownloadBackJob::state(),
			'attachments'   => MigrateJob::count_attachments(),
			'conflicts'     => Conflicts::active(),
			'needs_reentry' => Credentials::needs_reentry(),
			'backup'        => Readiness::status(),
			'warnings'      => $warnings,
			'bytes_label'   => Helper::format_bytes( $stats['bytes'] ),
		] );
	}

	public static function items( WP_REST_Request $request ): WP_REST_Response {
		$args = [
			'status'      => sanitize_key( (string) $request->get_param( 'status' ) ),
			'visibility'  => sanitize_key( (string) $request->get_param( 'visibility' ) ),
			'source_type' => sanitize_text_field( (string) $request->get_param( 'source_type' ) ),
			'search'      => sanitize_text_field( (string) $request->get_param( 'search' ) ),
			'page'        => (int) $request->get_param( 'page' ),
			'per_page'    => (int) $request->get_param( 'per_page' ),
		];

		$source = sanitize_text_field( (string) $request->get_param( 'source' ) );
		if ( 'media' === $source ) {
			$args['source_type'] = 'attachment';
		} elseif ( '' !== $source ) {
			$integration        = Integrations::get( $source );
			$args['contexts']   = $integration ? $integration->contexts() : [ $source ];
			$args['private_by'] = $source;
		}

		$result = ItemRepository::paginate( $args );

		$attachment_ids = [];
		foreach ( $result['items'] as $item ) {
			if ( 'attachment' === $item->source_type ) {
				$attachment_ids[] = $item->source_id;
			}
		}
		if ( $attachment_ids ) {
			_prime_post_caches( array_unique( $attachment_ids ), false, true );
		}

		$rows = array_map( function ( Item $item ) {
			$row = $item->to_array();

			$row['size_label'] = $item->size_bytes ? Helper::format_bytes( $item->size_bytes ) : '';
			$row['url']        = $item->is_synced() ? ( $item->is_private() ? null : Manager::public_url( $item ) ) : null;
			// Also private while a newly private file is still moving out of the public bucket.
			$row['private']    = $item->is_private() || ( 'attachment' === $item->source_type && MediaHooks::is_private( $item->source_id ) );
			$row['moving']     = $row['private'] && ! $item->is_private();

			if ( 'attachment' === $item->source_type ) {
				$row['title']    = get_the_title( $item->source_id );
				$row['edit_url'] = get_edit_post_link( $item->source_id, 'raw' );
				$row['thumb']    = 0 === strpos( $item->mime_type, 'image/' ) ? wp_get_attachment_image_url( $item->source_id, 'thumbnail' ) : null;
			}

			return $row;
		}, $result['items'] );

		$sources = [ [ 'value' => 'media', 'label' => __( 'Media library', 'gemoffload' ) ] ];
		foreach ( Integrations::detected() as $key => $integration ) {
			$sources[] = [ 'value' => $key, 'label' => $integration->label() ];
		}

		return new WP_REST_Response( [
			'export_url' => html_entity_decode( \GemOffload\Admin\MediaActions::export_url() ),
			'items'   => $rows,
			'total'   => $result['total'],
			'sources' => $sources,
		] );
	}

	public static function retry_items( WP_REST_Request $request ): WP_REST_Response {
		if ( $request->get_param( 'all' ) ) {
			Queue::enqueue( Queue::REQUEUE, [ 'failed', 0 ] );
			return new WP_REST_Response( [ 'queued' => 'all' ] );
		}

		$ids = array_values( array_filter( array_map( 'intval', (array) $request->get_param( 'ids' ) ) ) );
		ItemRepository::set_status_for( $ids, Item::PENDING, [
			'attempts'   => 0,
			'last_error' => '',
		] );
		foreach ( $ids as $id ) {
			Queue::enqueue( Queue::UPLOAD, [ $id ] );
		}

		return new WP_REST_Response( [ 'queued' => count( $ids ) ] );
	}

	// ── File details ────────────────────────────────────────────────────────

	/**
	 * Everything the file details modal shows for one media library file.
	 */
	public static function attachment( WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'gemoffload_not_found', __( 'That file is no longer in the media library.', 'gemoffload' ), [ 'status' => 404 ] );
		}
		return new WP_REST_Response( self::attachment_payload( $id ) );
	}

	/**
	 * Save the modal: title, alt text, caption, description and "Private".
	 */
	public static function attachment_save( WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'gemoffload_not_found', __( 'That file is no longer in the media library.', 'gemoffload' ), [ 'status' => 404 ] );
		}

		$post = [ 'ID' => $id ];
		if ( null !== $request->get_param( 'title' ) ) {
			$post['post_title'] = sanitize_text_field( (string) $request->get_param( 'title' ) );
		}
		if ( null !== $request->get_param( 'caption' ) ) {
			$post['post_excerpt'] = wp_kses_post( (string) $request->get_param( 'caption' ) );
		}
		if ( null !== $request->get_param( 'description' ) ) {
			$post['post_content'] = wp_kses_post( (string) $request->get_param( 'description' ) );
		}
		if ( count( $post ) > 1 ) {
			$result = wp_update_post( wp_slash( $post ), true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		if ( null !== $request->get_param( 'alt' ) && wp_attachment_is_image( $id ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( (string) $request->get_param( 'alt' ) ) );
		}

		if ( null !== $request->get_param( 'private' ) ) {
			$want = (bool) $request->get_param( 'private' );
			if ( ! MediaHooks::set_private( $id, $want ) && $want && ! MediaHooks::is_private( $id ) && ! Settings::has_private_bucket() ) {
				return new WP_Error( 'gemoffload_no_private_bucket', MediaHooks::no_private_bucket_message(), [ 'status' => 409 ] );
			}
		}

		Integrations::forget( $id );
		ItemRepository::forget( 'attachment', $id );
		return new WP_REST_Response( self::attachment_payload( $id ) );
	}

	private static function attachment_payload( int $id ): array {
		$post     = get_post( $id );
		$meta     = wp_get_attachment_metadata( $id );
		$meta     = is_array( $meta ) ? $meta : [];
		$mime     = (string) get_post_mime_type( $id );
		$kind     = strtok( $mime, '/' );
		$file     = (string) get_attached_file( $id, true );
		$author   = get_userdata( (int) $post->post_author );
		$url      = (string) wp_get_attachment_url( $id );
		$original = ItemRepository::find_variant( 'attachment', $id );
		$size     = (int) ( $meta['filesize'] ?? 0 );
		if ( ! $size && $original ) {
			$size = (int) $original->size_bytes;
		}
		if ( ! $size && $file && file_exists( $file ) ) {
			$size = (int) filesize( $file );
		}

		$uses = [];
		foreach ( Integrations::uses( $id ) as $key => $reasons ) {
			$integration = Integrations::get( $key );
			foreach ( $reasons as $reason ) {
				$uses[] = ( $integration ? $integration->label() . ': ' : '' ) . $reason;
			}
		}

		$variants = [];
		foreach ( ItemRepository::for_source( 'attachment', $id, true ) as $variant => $item ) {
			$variants[] = [
				'variant'     => $variant,
				'bucket'      => $item->bucket,
				'object_key'  => $item->object_key,
				'status'      => $item->status,
				'local_state' => $item->local_state,
				'size_label'  => $item->size_bytes ? Helper::format_bytes( $item->size_bytes ) : '',
				'url'         => $item->is_synced() && ! $item->is_private() ? Manager::public_url( $item ) : null,
			];
		}

		return [
			'id'          => $id,
			'title'       => $post->post_title,
			'alt'         => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'caption'     => $post->post_excerpt,
			'description' => $post->post_content,
			'mime_type'   => $mime,
			'kind'        => in_array( $kind, [ 'image', 'video', 'audio' ], true ) ? $kind : 'file',
			'file_name'   => wp_basename( $file ? $file : (string) get_post_meta( $id, '_wp_attached_file', true ) ),
			'file_type'   => strtoupper( (string) pathinfo( $file, PATHINFO_EXTENSION ) ),
			'size_label'  => $size ? Helper::format_bytes( $size ) : '',
			'width'       => (int) ( $meta['width'] ?? 0 ),
			'height'      => (int) ( $meta['height'] ?? 0 ),
			'length'      => (string) ( $meta['length_formatted'] ?? '' ),
			'uploaded_on' => get_post_time( 'c', true, $post ),
			'author'      => $author ? $author->display_name : '',
			'author_url'  => $author ? get_edit_user_link( $author->ID ) : '',
			'url'         => $url,
			'preview'     => 'image' === $kind ? (string) ( wp_get_attachment_image_url( $id, 'large' ) ?: $url ) : $url,
			'permalink'   => (string) get_permalink( $id ),
			'edit_url'    => (string) get_edit_post_link( $id, 'raw' ),
			'cloud'       => [
				'available' => Manager::available(),
				'label'     => MediaHooks::status_label( $id ),
				'private'   => MediaHooks::is_private( $id ),
				'can_private' => Settings::has_private_bucket(),
				'locked'    => (bool) $uses,
				'uses'      => $uses,
				'orphaned'  => ! $uses && (bool) MediaHooks::private_by( $id ),
				'variants'  => $variants,
			],
		];
	}

	// ── Tools ───────────────────────────────────────────────────────────────

	public static function migration_start( WP_REST_Request $request ) {
		if ( ! Manager::available() ) {
			return self::unavailable();
		}
		// Moving every existing file is the biggest change this plugin makes.
		$unsafe = Readiness::guard( (bool) $request->get_param( 'acknowledge_backup' ) );
		if ( $unsafe ) {
			return $unsafe;
		}
		return new WP_REST_Response( MigrateJob::start( (bool) $request->get_param( 'restart' ) ) );
	}

	public static function migration_stop(): WP_REST_Response {
		return new WP_REST_Response( MigrateJob::stop() );
	}

	public static function download_back_start() {
		if ( ! Manager::available() ) {
			return self::unavailable();
		}
		return new WP_REST_Response( DownloadBackJob::start() );
	}

	public static function download_back_stop(): WP_REST_Response {
		return new WP_REST_Response( DownloadBackJob::stop() );
	}

	public static function queue_resume(): WP_REST_Response {
		Queue::resume();
		return new WP_REST_Response( Queue::state() );
	}

	public static function queue_pause(): WP_REST_Response {
		Queue::pause( 'manual', __( 'Paused by an administrator.', 'gemoffload' ) );
		return new WP_REST_Response( Queue::state() );
	}

	public static function menu(): WP_REST_Response {
		return new WP_REST_Response( Helper::get_admin_menu_list() );
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	/**
	 * Settings and credentials from an unsaved form, falling back to what's
	 * stored (a masked secret means "keep the stored one").
	 *
	 * @return array{0:array,1:Credentials}
	 */
	private static function draft_connection( array $body ): array {
		$settings = Settings::get();
		if ( isset( $body['settings'] ) && is_array( $body['settings'] ) ) {
			$draft    = $body['settings'];
			$settings = array_replace_recursive( $settings, array_intersect_key( $draft, array_flip( [ 'provider', 'endpoint', 'buckets' ] ) ) );
			if ( 'r2' === $settings['provider'] ) {
				$settings['endpoint']['account_id'] = preg_replace( '/[^a-f0-9]/i', '', (string) $settings['endpoint']['account_id'] );
			}
		}

		// The choice on screen decides where the details come from, saved or not.
		$config = isset( $body['settings']['keys_in'] ) ? 'wp_config' === $body['settings']['keys_in'] : Settings::from_config();
		if ( $config ) {
			if ( Settings::constant_present( 'provider' ) && in_array( GEMOFFLOAD_PROVIDER, Settings::PROVIDERS, true ) ) {
				$settings['provider'] = GEMOFFLOAD_PROVIDER;
			}
			if ( Settings::constant_present( 'account_id' ) ) {
				$settings['endpoint']['account_id'] = preg_replace( '/[^a-f0-9]/i', '', (string) GEMOFFLOAD_ACCOUNT_ID );
			}
		}

		$access = Credentials::access_key_id( $config );
		// A masked secret means the stored one of the provider on screen.
		$secret = Credentials::from_config( 'secret_access_key', $config ) ? (string) Credentials::secret( $config ) : Credentials::secret_for( (string) $settings['provider'] );

		if ( ! $config && isset( $body['credentials'] ) && is_array( $body['credentials'] ) ) {
			if ( isset( $body['credentials']['access_key_id'] ) ) {
				$access = preg_replace( '/[^A-Za-z0-9]/', '', (string) $body['credentials']['access_key_id'] );
			}
			$posted = sanitize_text_field( (string) ( $body['credentials']['secret_access_key'] ?? '' ) );
			if ( '' !== $posted && ! Credentials::is_mask( $posted ) ) {
				$secret = $posted;
			}
		}

		return [ $settings, new Credentials( $access, $secret ) ];
	}

	private static function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			return '';
		}
		return ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	private static function unavailable(): WP_Error {
		return new WP_Error( 'gemoffload_unavailable', __( 'Connect a bucket and switch cloud storage on in Settings first.', 'gemoffload' ), [ 'status' => 400 ] );
	}
}
