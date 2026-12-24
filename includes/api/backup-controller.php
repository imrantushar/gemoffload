<?php
namespace GemOffload\Api;

use GemOffload\Backups\BackupException;
use GemOffload\Backups\Backups;
use GemOffload\Backups\Catalog;
use GemOffload\Backups\Config;
use GemOffload\Backups\Crypto;
use GemOffload\Backups\Destinations\Registry;
use GemOffload\Backups\Documents;
use GemOffload\Backups\Download;
use GemOffload\Backups\Exposure;
use GemOffload\Backups\Gate;
use GemOffload\Backups\Job;
use GemOffload\Backups\OAuth;
use GemOffload\Backups\Restore;
use GemOffload\Backups\Scheduler;
use GemOffload\Backups\Workspace;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for backups. Everything needs the backup capability, except the
 * OAuth return (state and cookie) and the restore's own steps (restore token).
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- chunked import of large files.
 */
final class BackupController {

	const NS = 'gemoffload/v1';

	public static function init(): void {
		add_action( 'rest_api_init', [ self::class, 'routes' ] );
	}

	public static function routes(): void {
		$routes = [
			'/backups'                  => [ 'GET', 'overview' ],
			'/backups/config'           => [ 'POST', 'save_config' ],
			'/backups/run'              => [ 'POST', 'run' ],
			'/backups/step'             => [ 'POST', 'step' ],
			'/backups/cancel'           => [ 'POST', 'cancel' ],
			'/backups/delete'           => [ 'POST', 'delete' ],
			'/backups/rescan'           => [ 'POST', 'rescan' ],
			'/backups/test'             => [ 'POST', 'test' ],
			'/backups/log'              => [ 'GET', 'log' ],
			'/backups/files'            => [ 'GET', 'files' ],
			'/backups/import'           => [ 'POST', 'import' ],
			'/backups/oauth/start'      => [ 'POST', 'oauth_start' ],
			'/backups/oauth/disconnect' => [ 'POST', 'oauth_disconnect' ],
			'/restore/start'            => [ 'POST', 'restore_start' ],
			'/restore/dismiss'          => [ 'POST', 'restore_dismiss' ],
		];
		foreach ( $routes as $route => $def ) {
			register_rest_route( self::NS, $route, [
				'methods'             => $def[0],
				'callback'            => self::wrap( $def[1] ),
				'permission_callback' => [ Backups::class, 'can' ],
			] );
		}
		foreach ( [ 'step', 'abort' ] as $action ) {
			register_rest_route( self::NS, '/restore/' . $action, [
				'methods'             => 'POST',
				'callback'            => self::wrap( 'restore_' . $action ),
				// A restore replaces the users table, so a login can't authorise it.
				'permission_callback' => function ( WP_REST_Request $request ) {
					return Restore::check_token( (string) $request->get_header( 'x_gemoffload_restore' ) );
				},
			] );
		}
		register_rest_route( self::NS, '/oauth', [
			'methods'             => 'GET',
			'callback'            => [ self::class, 'oauth_return' ],
			'permission_callback' => '__return_true', // Checked by one-time state and cookie.
		] );
	}

	private static function wrap( string $method ): callable {
		return function ( WP_REST_Request $request ) use ( $method ) {
			try {
				$result = self::$method( $request );
				return $result instanceof WP_REST_Response ? $result : new WP_REST_Response( $result );
			} catch ( BackupException $e ) {
				return new WP_Error( 'gemoffload_backup', $e->getMessage(), [ 'status' => 400 ] );
			}
		};
	}

	private static function ids( $value ): array {
		return array_values( array_filter( array_map( 'sanitize_key', (array) $value ) ) );
	}

	private static function backup_id( WP_REST_Request $request ): string {
		return preg_replace( '/[^a-z0-9-]/', '', (string) $request->get_param( 'id' ) );
	}

	public static function overview(): array {
		$list = [];
		foreach ( Catalog::all() as $id => $entry ) {
			$m      = $entry['manifest'];
			$list[] = [
				'id'           => (string) $id,
				'created_at'   => gmdate( 'c', (int) $m['created'] ),
				'trigger'      => $m['trigger'],
				'type'         => $m['type'],
				'encrypted'    => (bool) $m['encrypted'],
				'trusted'      => ! empty( $entry['trusted'] ),
				'components'   => $m['components'],
				'size'         => array_sum( array_column( $m['files'], 'size' ) ),
				'site'         => $m['site']['home'],
				'destinations' => $entry['destinations'],
				'failed'       => (object) ( $entry['failed'] ?? [] ),
				// Offloaded files that were gone from storage, so are not in this backup.
				'lost'         => (int) ( $m['stats']['lost'] ?? 0 ),
			];
		}

		$job      = Job::current();
		$progress = null;
		if ( $job ) {
			$current  = $job['db']['tables'][ $job['db']['i'] ?? 0 ] ?? '';
			$progress = [
				'id'         => $job['id'],
				'phase'      => $job['phase'],
				'components' => $job['components'],
				'table'      => $current,
				'rows'       => (int) ( $job['db']['rows'] ?? 0 ),
				'files'      => array_sum( array_column( $job['scan'], 'files' ) ),
				'archives'   => count( $job['files'] ),
				'uploading'  => $job['destinations'][ $job['upload']['d'] ] ?? '',
				'uploaded'   => (int) $job['upload']['f'],
				'error'      => $job['error'],
				'started_at' => gmdate( 'c', (int) $job['created'] ),
			];
		}

		$next = [];
		foreach ( [ 'database', 'files' ] as $kind ) {
			$time          = Scheduler::next( $kind );
			$next[ $kind ] = $time ? gmdate( 'c', $time ) : null;
		}

		return [
			'blocker'      => Backups::blocker(),
			'handled_by'   => Backups::handled_by(),
			'config'       => Config::for_display(),
			'types'        => Registry::catalog(),
			'redirect_uri' => OAuth::redirect_uri(),
			'encryption'   => Crypto::available(),
			// Whether a backup folder can be opened from the web (nginx ignores .htaccess).
			'exposure'     => Exposure::result(),
			// How many customer documents are kept outside the website folder.
			'documents'    => count( Documents::names() ),
			'restore_url'  => home_url( '/?rest_route=/' . self::NS . '/restore/' ),
			'running'      => $progress,
			'restore'      => Restore::for_display(),
			'last'         => Workspace::read( 'last' ),
			'next'         => $next,
			'backups'      => $list,
		];
	}

	public static function save_config( WP_REST_Request $request ): array {
		Config::save( (array) $request->get_json_params() );
		return self::overview();
	}

	public static function run( WP_REST_Request $request ): array {
		$args = [
			'trigger'     => 'manual',
			'incremental' => (bool) $request->get_param( 'incremental' ),
		];
		if ( $request->get_param( 'components' ) ) {
			$args['components'] = self::ids( $request->get_param( 'components' ) );
		}
		if ( $request->get_param( 'destinations' ) ) {
			$args['destinations'] = self::ids( $request->get_param( 'destinations' ) );
		}
		Backups::start( $args );
		return self::overview();
	}

	/** The open screen drives the job too, so it moves when cron doesn't. */
	public static function step(): array {
		if ( ! Restore::running() ) {
			Job::step();
		}
		return self::overview();
	}

	public static function cancel(): array {
		if ( Job::current() ) {
			Workspace::write( 'cancel', [ 'at' => time() ] );
			Job::step();
		}
		return self::overview();
	}

	public static function delete( WP_REST_Request $request ): array {
		Catalog::delete( self::backup_id( $request ), (bool) $request->get_param( 'with_dependents' ) );
		return self::overview();
	}

	public static function rescan( WP_REST_Request $request ): array {
		$result = Catalog::rescan( (string) $request->get_param( 'passphrase' ) );
		return $result + self::overview();
	}

	public static function test( WP_REST_Request $request ): array {
		Registry::make( sanitize_key( (string) $request->get_param( 'destination' ) ) )->test();
		return [ 'ok' => true ];
	}

	public static function log( WP_REST_Request $request ): array {
		$id = self::backup_id( $request );
		$id = '' !== $id ? $id : (string) ( Job::current()['id'] ?? ( Workspace::read( 'last' )['id'] ?? '' ) );
		$log = $request->get_param( 'restore' ) ? Workspace::read_log( 'restore-' . $id ) : Workspace::read_log( $id );
		return [ 'log' => substr( $log, -20000 ) ];
	}

	public static function files( WP_REST_Request $request ): array {
		$entry = Catalog::get( self::backup_id( $request ) );
		$files = [];
		foreach ( $entry['manifest']['files'] ?? [] as $file ) {
			$files[] = [
				'name'      => $file['name'],
				'component' => $file['component'],
				'size'      => $file['size'],
				'sha256'    => $file['sha256'],
				'url'       => Download::url( $entry['id'], $file['name'] ),
				'decrypt'   => Crypto::SUFFIX === substr( $file['name'], -4 ) ? Download::url( $entry['id'], $file['name'], true ) : null,
			];
		}
		return [ 'files' => $files ];
	}

	/**
	 * Receive a backup file in pieces into the server folder; "Rescan" then
	 * lists it.
	 */
	public static function import( WP_REST_Request $request ): array {
		$name   = (string) $request->get_param( 'name' );
		$offset = (int) $request->get_param( 'offset' );
		$total  = (int) $request->get_param( 'total' );
		if ( ! preg_match( '/^[a-z0-9.-]+--\d{8}-\d{6}-[a-z0-9]{6}--(manifest\.json|database\.sql\.gz|[a-z]+\.part\d+\.tar\.gz)(\.enc)?$/', $name ) ) {
			throw new BackupException( __( 'Choose the files of a GemOffload backup, with their original names.', 'gemoffload' ) );
		}
		$files = $request->get_file_params();
		$chunk = $files['chunk'] ?? null;
		if ( ! $chunk || ! empty( $chunk['error'] ) || ! is_uploaded_file( $chunk['tmp_name'] ) ) {
			throw new BackupException( __( 'The upload did not arrive.', 'gemoffload' ) );
		}
		$folder = Registry::make( '_local' )->folder();
		$part   = $folder . '/' . $name . '.upload';
		if ( file_exists( $folder . '/' . $name ) ) {
			throw new BackupException( __( 'That file is already on the server.', 'gemoffload' ) );
		}
		Workspace::resume_file( $part, $offset );
		$data = (string) file_get_contents( $chunk['tmp_name'] );
		if ( $offset + strlen( $data ) > $total || file_put_contents( $part, $data, FILE_APPEND ) !== strlen( $data ) ) {
			throw new BackupException( __( 'Could not store the upload.', 'gemoffload' ) );
		}
		$done = $offset + strlen( $data ) === $total;
		if ( $done ) {
			rename( $part, $folder . '/' . $name );
		}
		return [ 'done' => $done ];
	}

	public static function oauth_start( WP_REST_Request $request ): array {
		return [ 'url' => OAuth::start( sanitize_key( (string) $request->get_param( 'destination' ) ) ) ];
	}

	public static function oauth_disconnect( WP_REST_Request $request ): array {
		Config::set_secret( sanitize_key( (string) $request->get_param( 'destination' ) ), 'refresh_token', '' );
		return self::overview();
	}

	public static function oauth_return( WP_REST_Request $request ) {
		$result = 'connected';
		try {
			OAuth::complete( (string) $request->get_param( 'state' ), (string) $request->get_param( 'code' ) );
		} catch ( BackupException $e ) {
			$result = 'failed';
		}
		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', get_admin_url( get_main_site_id(), 'admin.php?page=gemoffload-settings&tab=backups&oauth=' . $result ) );
		return $response;
	}

	public static function restore_start( WP_REST_Request $request ): array {
		$started = Restore::start( [
			'id'               => self::backup_id( $request ),
			'components'       => self::ids( $request->get_param( 'components' ) ),
			'destination'      => sanitize_key( (string) $request->get_param( 'destination' ) ),
			'passphrase'       => (string) $request->get_param( 'passphrase' ),
			'verify'           => (bool) $request->get_param( 'verify' ),
			'safety'           => (bool) $request->get_param( 'safety' ),
			'allow_unverified' => (bool) $request->get_param( 'allow_unverified' ),
		] );
		if ( ! headers_sent() ) {
			setcookie( Gate::COOKIE, $started['token'], [
				'expires'  => time() + DAY_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Strict',
			] );
		}
		return $started;
	}

	public static function restore_step(): array {
		return [ 'restore' => Restore::step() ];
	}

	public static function restore_abort(): array {
		Restore::abort();
		return [ 'restore' => Restore::for_display() ];
	}

	/** Clear a finished result, or stop a restore whose browser tab was lost. */
	public static function restore_dismiss(): array {
		Restore::abort();
		return self::overview();
	}
}
