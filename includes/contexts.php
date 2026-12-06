<?php
namespace GemOffload;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A context is a kind of file a plugin stores: the media library, paid
 * downloads, course materials, chat attachments. It sets the default bucket
 * (public or private) and the object key layout. The admin can switch it off
 * on Settings → Plugins, where contexts are grouped by product.
 */
final class Contexts {

	const MEDIA         = 'media';
	const MEDIA_PRIVATE = 'media.private';

	/** @var array<string,array> */
	private static array $contexts = [];

	public static function register_defaults(): void {
		self::register( self::MEDIA, [
			'label'       => __( 'Media library', 'gemoffload' ),
			'description' => __( 'Images and every generated size, video, audio and documents uploaded to the media library.', 'gemoffload' ),
			'visibility'  => 'public',
			'path'        => '{prefix}/{file}',
			'source'      => 'GemOffload',
			'locked'      => [ 'visibility' ],
		] );

		self::register( self::MEDIA_PRIVATE, [
			'label'       => __( 'Private media files', 'gemoffload' ),
			'description' => __( 'Media library files marked "Private". Served through a signed URL after an access check.', 'gemoffload' ),
			'visibility'  => 'private',
			'path'        => 'private/media/{Y}/{m}/{uuid}/{filename}',
			'source'      => 'GemOffload',
			'locked'      => [ 'visibility' ],
		] );
	}

	/**
	 * @param array $args label, description, visibility (public|private), path
	 *                    template ({prefix} {file} {Y} {m} {uuid} {filename}
	 *                    {context} {id}), max_size in bytes, source.
	 */
	public static function register( string $key, array $args ): void {
		$key = strtolower( preg_replace( '/[^A-Za-z0-9._-]/', '', $key ) );
		if ( '' === $key ) {
			return;
		}

		self::$contexts[ $key ] = wp_parse_args( $args, [
			'key'         => $key,
			'label'       => $key,
			'description' => '',
			'visibility'  => 'public',
			'path'        => 'public' === ( $args['visibility'] ?? 'public' ) ? '{prefix}/{context}/{Y}/{m}/{filename}' : 'private/{context}/{Y}/{m}/{uuid}/{filename}',
			'max_size'    => 0,
			'source'      => '',
			'locked'      => [],
			'kinds'       => [],
			// Which card it appears under; contexts of one product share it.
			'product'     => '',
			// Registered by another plugin, not one of the built-in products.
			'third_party' => false,
			// New protections for existing sites start switched off.
			'opt_in'      => false,
			// Private files only: delete the local copy once it is verified.
			'remove_local' => false,
			// With remove_local: public files lose their server copy too.
			'remove_public' => false,
			// With remove_local: only remove once the file's old address keeps
			// working through WordPress.
			'keep_address' => false,
			// The unguessable old address itself opens the file.
			'link_is_key'  => false,
			// callable( Item $item, int $user_id ): bool, for private links.
			'can_access'  => null,
		] );
		if ( '' === self::$contexts[ $key ]['product'] ) {
			self::$contexts[ $key ]['product'] = '' !== self::$contexts[ $key ]['source'] ? self::$contexts[ $key ]['source'] : self::$contexts[ $key ]['label'];
		}
		self::$contexts[ $key ]['key'] = $key;
	}

	/** Change one registration value that depends on a setting. */
	public static function set_arg( string $key, string $name, $value ): void {
		if ( isset( self::$contexts[ $key ] ) ) {
			self::$contexts[ $key ][ $name ] = $value;
		}
	}

	public static function exists( string $key ): bool {
		return isset( self::$contexts[ $key ] );
	}

	/**
	 * The registered context with the admin's overrides applied.
	 */
	public static function get( string $key ): ?array {
		if ( ! isset( self::$contexts[ $key ] ) ) {
			return null;
		}

		$context   = self::$contexts[ $key ];
		// Keys contain dots ("media.private"), so not Settings::value()'s dotted path.
		$overrides = Settings::get()['contexts'][ $key ] ?? [];
		$overrides = is_array( $overrides ) ? $overrides : [];

		$context['enabled'] = isset( $overrides['enabled'] ) ? (bool) $overrides['enabled'] : empty( $context['opt_in'] );

		// Kinds of file inside the context, each on unless switched off.
		foreach ( (array) $context['kinds'] as $kind => $info ) {
			// A kind added to a product that was already protected can start off.
			$context['kinds'][ $kind ]['enabled'] = isset( $overrides['kinds'][ $kind ] ) ? (bool) $overrides['kinds'][ $kind ] : empty( $info['opt_in'] );
		}
		if ( isset( $overrides['visibility'] ) && ! in_array( 'visibility', $context['locked'], true ) ) {
			$context['visibility'] = 'private' === $overrides['visibility'] ? 'private' : 'public';
		}

		return $context;
	}

	public static function enabled( string $key ): bool {
		$context = self::get( $key );
		return $context ? $context['enabled'] : false;
	}

	/**
	 * Whether one kind of file in a context is switched on (and the context).
	 */
	public static function kind_enabled( string $key, string $kind ): bool {
		$context = self::get( $key );
		return $context && $context['enabled'] && ! empty( $context['kinds'][ $kind ]['enabled'] );
	}

	/**
	 * @param bool $internal Include contexts managed on their own screen
	 *                       (such as plugin-internal ones).
	 */
	public static function all( bool $internal = false ): array {
		$out = [];
		foreach ( array_keys( self::$contexts ) as $key ) {
			$context = self::get( $key );
			if ( $internal || empty( $context['internal'] ) ) {
				unset( $context['can_access'] ); // Code, not data for a screen.
				$out[] = $context;
			}
		}
		return $out;
	}
}
