<?php
namespace GemOffload\Media;

use GemOffload\Contexts;
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps a removed file's old address working. Products and old posts store the
 * uploads URL, and nothing rewrites their data. When the file is no longer on
 * this server, the web server hands the request to WordPress, which checks
 * access and sends the visitor to the cloud copy.
 *
 * That only happens on servers that pass missing files to WordPress, so it is
 * tested before any product's server copy is removed. A server that doesn't
 * keeps its copies.
 */
final class OldAddress {

	const PROBE  = 'gemoffload-address-probe-';
	const ANSWER = 'gemoffload-address-ok';
	const OPTION = 'gemoffload_old_address';

	public static function init(): void {
		add_action( 'init', [ self::class, 'handle' ], 99 );
	}

	public static function handle(): void {
		$relative = self::requested_upload();
		if ( null === $relative ) {
			return;
		}

		if ( 0 === strpos( $relative, self::PROBE ) ) {
			// Stray output from another plugin (a byte order mark) is dropped,
			// as it will be when a real file is served. If it has already been
			// sent, the test fails and server copies are kept.
			self::clear_output();
			status_header( 200 );
			nocache_headers();
			header( 'Content-Type: text/plain' );
			echo esc_html( self::ANSWER );
			exit;
		}

		$path = trailingslashit( wp_get_upload_dir()['basedir'] ) . $relative;
		if ( file_exists( $path ) || ! Manager::available() ) {
			return;
		}

		$item = ItemRepository::find_by_path( $path );
		if ( ! $item || 'removed' !== $item->local_state || ! $item->is_synced() ) {
			return;
		}

		// A file a product just made private counts as private straight away.
		$private = $item->is_private() || ( 'attachment' === $item->source_type && MediaHooks::is_private( $item->source_id ) );

		self::clear_output();

		if ( $private && ! self::allowed( $item ) ) {
			nocache_headers();
			status_header( 403 );
			wp_die( esc_html__( 'You do not have access to this file.', 'gemoffload' ), '', [ 'response' => 403 ] );
		}

		if ( $private ) {
			status_header( 200 ); // WordPress had already decided this was a 404.
			PrivateDelivery::serve( $item );
		}

		$url = Manager::public_url( $item );
		if ( $url ) {
			nocache_headers();
			wp_redirect( $url, 302 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the site's own bucket or CDN.
			exit;
		}
		status_header( 200 );
		PrivateDelivery::stream_item( $item, [ 'disposition' => 'inline' ] );
	}

	private static function clear_output(): void {
		while ( ob_get_level() > 0 && ob_end_clean() ) {
			continue;
		}
	}

	/**
	 * Some products protect a file only by its unguessable name (a visitor's
	 * chat attachment). For those, knowing the old address is the permission;
	 * the numbered /?gemoffload_file= link still runs the context's own check.
	 */
	private static function allowed( Item $item ): bool {
		if ( 'attachment' !== $item->source_type ) {
			$context = Contexts::get( $item->source_type );
			if ( $context && ! empty( $context['link_is_key'] ) ) {
				return true;
			}
		}
		return PrivateDelivery::can_access( $item );
	}

	/**
	 * The path, relative to uploads, this request asks for; null otherwise.
	 */
	private static function requested_upload(): ?string {
		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared against stored paths.
		$path = rawurldecode( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) );
		$base = trailingslashit( (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) );

		if ( 0 !== strpos( $path, $base ) || false !== strpos( $path, '..' ) || false !== strpos( $path, "\0" ) ) {
			return null;
		}
		$relative = substr( $path, strlen( $base ) );
		return '' !== $relative ? $relative : null;
	}

	/**
	 * Whether a missing file of this type reaches WordPress on this server.
	 * Asked once a day per type; web servers often treat types differently.
	 */
	public static function works( string $extension ): bool {
		$extension = strtolower( preg_replace( '/[^A-Za-z0-9]/', '', $extension ) );
		$extension = '' !== $extension ? $extension : 'bin';
		$saved     = get_option( self::OPTION, [] );
		$saved     = is_array( $saved ) ? $saved : [];
		$entry     = $saved[ $extension ] ?? null;

		if ( $entry && $entry['at'] > time() - ( $entry['ok'] ? DAY_IN_SECONDS : HOUR_IN_SECONDS ) ) {
			return $entry['ok'];
		}

		$url      = trailingslashit( wp_get_upload_dir()['baseurl'] ) . self::PROBE . wp_generate_password( 12, false ) . '.' . $extension;
		$response = wp_remote_get( $url, [
			'timeout'     => 15,
			'redirection' => 0,
			'sslverify'   => false, // This site asking itself; local certificates are common.
		] );
		$ok       = ! is_wp_error( $response )
			&& 200 === (int) wp_remote_retrieve_response_code( $response )
			&& self::ANSWER === trim( (string) wp_remote_retrieve_body( $response ) );

		/**
		 * Filters whether missing files of a type reach WordPress.
		 *
		 * @param bool   $ok        Result of the test.
		 * @param string $extension File extension.
		 */
		$ok = (bool) apply_filters( 'gemoffload/old_address_works', $ok, $extension );

		$saved[ $extension ] = [
			'ok' => $ok,
			'at' => time(),
		];
		update_option( self::OPTION, $saved, false );

		return $ok;
	}

	/**
	 * File types whose server copies are being kept because the test failed.
	 *
	 * @return string[]
	 */
	public static function failing(): array {
		$saved = get_option( self::OPTION, [] );
		return array_keys( array_filter( is_array( $saved ) ? $saved : [], function ( $entry ) {
			return empty( $entry['ok'] );
		} ) );
	}
}
