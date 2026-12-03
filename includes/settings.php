<?php
namespace GemOffload;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site-wide settings, one autoloaded option with no secrets in it. Secrets
 * live in Security\Credentials.
 */
class Settings {

	const OPTION = 'gemoffload_settings';

	const PROVIDERS = [ 'r2', 'aws', 'custom' ];

	const LOCAL_FILE_LEVELS = [ 'keep', 'remove_sizes', 'remove_all' ];

	/** Where the account ID and access keys are kept. */
	const KEYS_IN = [ 'database', 'wp_config' ];

	/** The wp-config.php constants of the connection. */
	const CONFIG_CONSTANTS = [
		'provider'          => 'GEMOFFLOAD_PROVIDER',
		'account_id'        => 'GEMOFFLOAD_ACCOUNT_ID',
		'access_key_id'     => 'GEMOFFLOAD_ACCESS_KEY_ID',
		'secret_access_key' => 'GEMOFFLOAD_SECRET_ACCESS_KEY',
	];

	public static function defaults(): array {
		return [
			'schema_version'   => 1,
			'enabled'          => false,
			'provider'         => 'r2',
			// 'database' or 'wp_config'. Chosen on the Connection screen.
			'keys_in'          => 'database',
			'endpoint'         => [
				'account_id'   => '',
				'jurisdiction' => '',
				'region'       => 'us-east-1',
				'url'          => '',
				'path_style'   => true,
			],
			'buckets'          => [
				'public'  => [
					'name'       => '',
					'public_url' => '',
				],
				'private' => [
					'name' => '',
				],
			],
			// Each provider's own endpoint and buckets, so switching provider
			// on the Connection screen doesn't carry R2 values over to S3.
			'profiles'         => [],
			'path_prefix'      => 'wp-content/uploads',
			// The folder public files start with, when chosen; '' follows the uploads folder.
			'custom_path_prefix' => '',
			'media'            => [
				'offload'       => true,
				'local_files'   => 'keep',
				// Deleting a media file also deletes its cloud copy.
				'mirror_delete' => true,
				// Every public upload gets a folder named after its contents.
				'version_files' => false,
			],
			'signed_url_ttl'   => 300,
			'private_delivery' => 'redirect',
			'contexts'         => [],
			'theme'            => [
				'default_mode' => 'light',
			],
		];
	}

	public static function ensure_defaults(): void {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, self::defaults(), '', true );
		}
	}

	public static function get(): array {
		$saved = get_option( self::OPTION, [] );
		if ( ! is_array( $saved ) ) {
			$saved = [];
		}

		$settings = self::merge( self::defaults(), $saved );

		// The folder in use: the chosen one, or where WordPress keeps uploads.
		$settings['path_prefix'] = self::prefix_for( (string) $settings['custom_path_prefix'] );

		$settings['keys_in'] = self::keys_in();

		// Where the details are kept in wp-config.php, its constants win over
		// stored values. Kept in the database, they are not looked at.
		if ( self::from_config() ) {
			if ( self::constant_present( 'provider' ) && in_array( GEMOFFLOAD_PROVIDER, self::PROVIDERS, true ) ) {
				$settings['provider'] = GEMOFFLOAD_PROVIDER;
			}
			if ( self::constant_present( 'account_id' ) ) {
				$settings['endpoint']['account_id'] = (string) GEMOFFLOAD_ACCOUNT_ID;
			}
		}

		return $settings;
	}

	/**
	 * Where the account ID and access keys are kept. A choice that was never
	 * saved follows the site: wp-config.php when any of its constants is set,
	 * so a site set up that way before this choice existed keeps working.
	 *
	 * Reads the option directly: get() and Credentials both ask this.
	 */
	public static function keys_in(): string {
		$saved = get_option( self::OPTION, [] );
		$value = is_array( $saved ) ? (string) ( $saved['keys_in'] ?? '' ) : '';
		if ( in_array( $value, self::KEYS_IN, true ) ) {
			return $value;
		}
		foreach ( array_keys( self::CONFIG_CONSTANTS ) as $field ) {
			if ( self::constant_present( $field ) ) {
				return 'wp_config';
			}
		}
		return 'database';
	}

	public static function from_config(): bool {
		return 'wp_config' === self::keys_in();
	}

	/**
	 * Whether one wp-config.php constant exists and is not empty, whichever
	 * way the details are kept: only PHP can see a constant, so the screen
	 * is told rather than left to guess.
	 *
	 * @param string $field A key of CONFIG_CONSTANTS.
	 */
	public static function constant_present( string $field ): bool {
		$name = self::CONFIG_CONSTANTS[ $field ] ?? '';
		return '' !== $name && defined( $name ) && '' !== trim( (string) constant( $name ) );
	}

	/**
	 * The constants the connection needs for a provider: the keys, and the
	 * account ID for Cloudflare R2.
	 *
	 * @return string[] Keys of CONFIG_CONSTANTS.
	 */
	public static function required_constants( string $provider ): array {
		return 'r2' === $provider ? [ 'account_id', 'access_key_id', 'secret_access_key' ] : [ 'access_key_id', 'secret_access_key' ];
	}

	public static function value( string $path, $default = null ) {
		$node = self::get();
		foreach ( explode( '.', $path ) as $segment ) {
			if ( ! is_array( $node ) || ! array_key_exists( $segment, $node ) ) {
				return $default;
			}
			$node = $node[ $segment ];
		}
		return $node;
	}

	/**
	 * Sanitize and store. Unknown keys are dropped.
	 */
	public static function save( array $data ): array {
		$current = self::get();
		$merged  = self::merge( $current, $data );

		$provider = in_array( $merged['provider'], self::PROVIDERS, true ) ? $merged['provider'] : 'r2';
		$keys_in  = in_array( $merged['keys_in'] ?? '', self::KEYS_IN, true ) ? $merged['keys_in'] : self::keys_in();

		// Every provider keeps its own connection; the active one is also
		// the top-level endpoint and buckets the rest of the plugin reads.
		$profiles = [];
		foreach ( self::PROVIDERS as $key ) {
			if ( $key === $provider ) {
				$profiles[ $key ] = self::sanitize_connection( $key, (array) $merged['endpoint'], (array) $merged['buckets'] );
			} elseif ( isset( $merged['profiles'][ $key ] ) && is_array( $merged['profiles'][ $key ] ) ) {
				$profiles[ $key ] = self::sanitize_connection( $key, (array) ( $merged['profiles'][ $key ]['endpoint'] ?? [] ), (array) ( $merged['profiles'][ $key ]['buckets'] ?? [] ) );
			}
		}

		// Kept in wp-config.php, the account ID is not also kept here.
		if ( 'wp_config' === $keys_in ) {
			$profiles[ $provider ]['endpoint']['account_id'] = '';
		}

		$clean = [
			'schema_version'   => 1,
			'enabled'          => ! empty( $merged['enabled'] ),
			'provider'         => $provider,
			'keys_in'          => $keys_in,
			'endpoint'         => $profiles[ $provider ]['endpoint'],
			'buckets'          => $profiles[ $provider ]['buckets'],
			'profiles'         => $profiles,
			'path_prefix'      => self::prefix_for( (string) $merged['custom_path_prefix'] ),
			'custom_path_prefix' => self::clean_prefix( (string) $merged['custom_path_prefix'] ),
			'media'            => [
				'offload'       => ! empty( $merged['media']['offload'] ),
				'local_files'   => in_array( $merged['media']['local_files'], self::LOCAL_FILE_LEVELS, true ) ? $merged['media']['local_files'] : 'keep',
				'mirror_delete' => ! empty( $merged['media']['mirror_delete'] ),
				'version_files' => ! empty( $merged['media']['version_files'] ),
			],
			'signed_url_ttl'   => max( 1, min( 604800, (int) $merged['signed_url_ttl'] ) ),
			'private_delivery' => in_array( $merged['private_delivery'], [ 'redirect', 'stream' ], true ) ? $merged['private_delivery'] : 'redirect',
			'contexts'         => self::sanitize_contexts( is_array( $merged['contexts'] ) ? $merged['contexts'] : [] ),
			'theme'            => [
				'default_mode' => 'dark' === ( $merged['theme']['default_mode'] ?? '' ) ? 'dark' : 'light',
			],
		];

		update_option( self::OPTION, $clean, true );

		/**
		 * Fires after the settings are saved.
		 *
		 * @param array $clean    New settings.
		 * @param array $current  Settings before the save.
		 */
		do_action( 'gemoffload/settings_saved', $clean, $current );

		return self::get();
	}

	/**
	 * The folder public media keys start with: the one chosen in the settings,
	 * or the uploads folder's path on this site.
	 */
	public static function path_prefix(): string {
		$saved = get_option( self::OPTION, [] );
		return self::prefix_for( is_array( $saved ) ? (string) ( $saved['custom_path_prefix'] ?? '' ) : '' );
	}

	/**
	 * The uploads folder's path on this site, so a file's cloud address mirrors
	 * its local one (wp-content/uploads/2026/10/photo.jpg). On a multisite
	 * subsite it includes sites/<id>, so subsites never overwrite each other's
	 * files. Files stored before a folder could be chosen are under this one.
	 */
	public static function automatic_path_prefix(): string {
		$uploads = wp_get_upload_dir();
		$path    = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
		$home    = (string) wp_parse_url( home_url(), PHP_URL_PATH );

		// A site installed in a subfolder (example.com/blog/) keeps its
		// uploads path without the subfolder.
		if ( '' !== trim( $home, '/' ) && 0 === strpos( $path, untrailingslashit( $home ) . '/' ) ) {
			$path = substr( $path, strlen( untrailingslashit( $home ) ) );
		}

		$prefix = self::clean_prefix( $path );

		return self::filtered_prefix( '' !== $prefix ? $prefix : 'wp-content/uploads' );
	}

	/** The folder in use for a chosen value ('' means automatic). */
	private static function prefix_for( string $custom ): string {
		$custom = self::clean_prefix( $custom );
		if ( '' === $custom ) {
			return self::automatic_path_prefix();
		}
		if ( is_multisite() && ! is_main_site() ) {
			$custom .= '/sites/' . get_current_blog_id();
		}
		return self::filtered_prefix( $custom );
	}

	private static function filtered_prefix( string $prefix ): string {
		/**
		 * Filters the folder public media keys start with. Changing it only
		 * affects files uploaded afterwards; stored files keep their keys.
		 *
		 * @param string $prefix For example "wp-content/uploads".
		 */
		return trim( (string) apply_filters( 'gemoffload/path_prefix', $prefix ), '/' );
	}

	/** A folder path safe to start a key with: no odd characters, no "." or "..". */
	public static function clean_prefix( string $prefix ): string {
		$prefix = (string) preg_replace( '#[^A-Za-z0-9/_.-]#', '', str_replace( '\\', '/', trim( $prefix ) ) );
		$parts  = array_filter( explode( '/', $prefix ), function ( $part ) {
			return '' !== trim( $part, '.' );
		} );
		return substr( implode( '/', $parts ), 0, 200 );
	}

	/** Whether deleting a media file deletes its cloud copy too. */
	public static function mirrors_delete(): bool {
		return (bool) self::value( 'media.mirror_delete', true );
	}

	/**
	 * Whether new public files get a folder named after their contents. Always
	 * when cloud copies are kept after a delete, so that a later upload with
	 * the same name never overwrites one.
	 */
	public static function versions_files(): bool {
		return (bool) self::value( 'media.version_files', false ) || ! self::mirrors_delete();
	}

	/**
	 * One provider's endpoint and buckets, cleaned.
	 *
	 * @return array{endpoint:array,buckets:array}
	 */
	private static function sanitize_connection( string $provider, array $endpoint, array $buckets ): array {
		$endpoint = self::merge( self::defaults()['endpoint'], $endpoint );
		$region   = preg_replace( '/[^a-z0-9-]/', '', strtolower( (string) $endpoint['region'] ) );

		return [
			'endpoint' => [
				'account_id'   => preg_replace( '/[^a-f0-9]/i', '', (string) $endpoint['account_id'] ),
				'jurisdiction' => in_array( $endpoint['jurisdiction'], [ '', 'eu', 'fedramp' ], true ) ? $endpoint['jurisdiction'] : '',
				'region'       => '' !== $region ? $region : ( 'r2' === $provider ? 'auto' : 'us-east-1' ),
				'url'          => esc_url_raw( untrailingslashit( (string) $endpoint['url'] ), [ 'https', 'http' ] ),
				'path_style'   => ! empty( $endpoint['path_style'] ),
			],
			'buckets'  => [
				'public'  => [
					'name'       => self::bucket_name( $buckets['public']['name'] ?? '' ),
					'public_url' => esc_url_raw( untrailingslashit( (string) ( $buckets['public']['public_url'] ?? '' ) ), [ 'https', 'http' ] ),
				],
				'private' => [
					'name' => self::bucket_name( $buckets['private']['name'] ?? '' ),
				],
			],
		];
	}

	/**
	 * A configured connection: provider, a bucket and both keys.
	 */
	public static function is_configured(): bool {
		$s = self::get();

		if ( '' === $s['buckets']['public']['name'] && '' === $s['buckets']['private']['name'] ) {
			return false;
		}
		if ( 'r2' === $s['provider'] && '' === $s['endpoint']['account_id'] ) {
			return false;
		}
		if ( 'custom' === $s['provider'] && '' === $s['endpoint']['url'] ) {
			return false;
		}

		return Security\Credentials::has_keys();
	}

	public static function bucket_for( string $visibility ): string {
		$s    = self::get();
		$name = 'private' === $visibility ? $s['buckets']['private']['name'] : $s['buckets']['public']['name'];

		// A private file never falls back to the public bucket: no usable
		// private bucket, no bucket at all.
		if ( 'private' === $visibility ) {
			return self::has_private_bucket() ? $name : '';
		}

		// Only a private bucket: it may hold public files too.
		return '' !== $name ? $name : $s['buckets']['private']['name'];
	}

	/**
	 * A private bucket of its own, not the public one under another role, and
	 * not found to be publicly readable.
	 */
	public static function has_private_bucket(): bool {
		$buckets = self::get()['buckets'];
		$name    = (string) $buckets['private']['name'];

		return '' !== $name && $name !== $buckets['public']['name'] && ! Security\BucketCheck::exposed();
	}

	private static function bucket_name( $name ): string {
		return substr( preg_replace( '/[^a-z0-9.-]/', '', strtolower( (string) $name ) ), 0, 63 );
	}

	private static function sanitize_contexts( array $contexts ): array {
		$clean = [];
		foreach ( $contexts as $key => $context ) {
			$key = preg_replace( '/[^a-z0-9._-]/', '', strtolower( (string) $key ) );
			if ( '' === $key || ! is_array( $context ) ) {
				continue;
			}
			$kinds = [];
			foreach ( (array) ( $context['kinds'] ?? [] ) as $kind => $on ) {
				$kind = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $kind ) );
				if ( '' !== $kind ) {
					$kinds[ $kind ] = (bool) $on;
				}
			}
			$clean[ $key ] = [
				'enabled'    => ! empty( $context['enabled'] ),
				'visibility' => 'private' === ( $context['visibility'] ?? '' ) ? 'private' : 'public',
				'kinds'      => $kinds,
			];
		}
		return $clean;
	}

	/**
	 * Recursive merge where associative arrays merge and lists replace.
	 */
	private static function merge( array $base, array $over ): array {
		foreach ( $over as $key => $value ) {
			if ( is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && self::is_assoc( $base[ $key ] ) ) {
				$base[ $key ] = self::merge( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}

	private static function is_assoc( array $arr ): bool {
		return [] === $arr || array_keys( $arr ) !== range( 0, count( $arr ) - 1 );
	}
}
