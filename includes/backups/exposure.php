<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks the website for a test file placed in each backup folder that lies
 * inside it. The folders carry a rule that tells Apache and IIS not to serve
 * them; nginx ignores that rule, and then only the folder's name keeps its
 * backups private. A folder that answers is reported so the administrator can
 * move it or block it in the server's own settings.
 *
 * The check sees what this server answers to its own request. It cannot see
 * a CDN or a proxy in front of the site.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- a short-lived test file.
 */
final class Exposure {

	const OPTION = 'gemoffload_backup_folder_check';
	const HOOK   = 'gemoffload/backup_folder_check';

	const SAFE    = 'safe';
	const EXPOSED = 'exposed';
	const UNKNOWN = 'unknown';

	public static function init(): void {
		add_action( self::HOOK, [ self::class, 'refresh' ] );
	}

	/** The backup folders that may be inside the website. */
	public static function folders(): array {
		$folders = [ Workspace::base() ];
		foreach ( (array) ( Config::get()['destinations'] ?? [] ) as $row ) {
			$path = 'local' === ( $row['type'] ?? '' ) && ! empty( $row['enabled'] ) ? (string) ( $row['settings']['path'] ?? '' ) : '';
			if ( '' !== $path ) {
				$folders[] = untrailingslashit( wp_normalize_path( $path ) );
			}
		}
		return array_values( array_unique( $folders ) );
	}

	/**
	 * The last answer. Never asks the website itself: the page that shows it
	 * is a request to the same server, and waiting on yourself can stall a
	 * host with few workers. A missing or old answer is fetched in the background.
	 *
	 * @return array{state:string,folders:string[],checked_at:int}
	 */
	public static function result(): array {
		$id    = self::id();
		$saved = get_option( self::OPTION, [] );
		$known = is_array( $saved ) && ( $saved['id'] ?? '' ) === $id;

		if ( ( ! $known || (int) $saved['checked_at'] < time() - DAY_IN_SECONDS ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::HOOK );
		}

		return [
			'state'      => $known ? (string) $saved['state'] : self::UNKNOWN,
			'folders'    => $known ? array_values( (array) $saved['folders'] ) : [],
			'checked_at' => $known ? (int) $saved['checked_at'] : 0,
		];
	}

	public static function exposed(): bool {
		return self::EXPOSED === self::result()['state'];
	}

	/** Ask about every folder and remember the answer. */
	public static function refresh(): string {
		$state   = self::SAFE;
		$exposed = [];
		foreach ( self::folders() as $folder ) {
			$answer = self::probe( $folder );
			if ( self::EXPOSED === $answer ) {
				$exposed[] = $folder;
				$state     = self::EXPOSED;
			} elseif ( self::UNKNOWN === $answer && self::EXPOSED !== $state ) {
				$state = self::UNKNOWN;
			}
		}
		update_option( self::OPTION, [
			'id'         => self::id(),
			'state'      => $state,
			'folders'    => $exposed,
			'checked_at' => time(),
		], false );
		return $state;
	}

	/** Identifies the folders asked about, so an old answer never carries over. */
	private static function id(): string {
		return md5( wp_json_encode( self::folders() ) . home_url() );
	}

	/** The website address of a folder, or null for one outside the website. */
	public static function url_of( string $folder ): ?string {
		$folder = trailingslashit( wp_normalize_path( $folder ) );
		foreach ( [ [ WP_CONTENT_DIR, content_url() ], [ ABSPATH, site_url() ] ] as $pair ) {
			$root = trailingslashit( wp_normalize_path( $pair[0] ) );
			if ( 0 === strpos( $folder, $root ) ) {
				return trailingslashit( $pair[1] ) . ltrim( substr( $folder, strlen( $root ) ), '/' );
			}
		}
		return null;
	}

	/**
	 * Put a text file in the folder, ask for it over HTTP, and remove it.
	 *
	 * @return string One of the state constants.
	 */
	private static function probe( string $folder ): string {
		$url = self::url_of( $folder );
		if ( null === $url ) {
			return self::SAFE; // Outside the website: no address leads there.
		}
		// The plugin's own folder exists from the first backup; make it now so a new site is checked too.
		if ( Workspace::base() === $folder ) {
			try {
				Workspace::dir();
			} catch ( BackupException $e ) {
				return self::UNKNOWN;
			}
		}
		if ( ! is_dir( $folder ) || ! wp_is_writable( $folder ) ) {
			return self::UNKNOWN;
		}

		$name   = 'probe-' . wp_generate_password( 16, false ) . '.txt';
		$marker = wp_generate_password( 24, false );
		$file   = $folder . '/' . $name;
		if ( false === file_put_contents( $file, $marker ) ) {
			return self::UNKNOWN;
		}

		try {
			$response = wp_remote_get( $url . $name, [
				'timeout'     => 10,
				'redirection' => 0,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ),
			] );
		} finally {
			wp_delete_file( $file );
		}

		if ( is_wp_error( $response ) ) {
			return self::UNKNOWN;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code && false !== strpos( (string) wp_remote_retrieve_body( $response ), $marker ) ) {
			return self::EXPOSED;
		}
		// Refused, missing or answered by the site's own pages: not served as a file.
		return ( $code >= 400 && $code < 500 ) || 200 === $code ? self::SAFE : self::UNKNOWN;
	}
}
