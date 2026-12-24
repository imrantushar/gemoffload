<?php
namespace GemOffload\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hands out cloud addresses in ZenCommunity's REST responses, and turns them
 * back into stored paths when a client sends them in. It only uses WordPress's
 * own REST filters, so ZenCommunity needs no change. The database always keeps
 * the stored path.
 *
 * Some ZenCommunity screens put the site address in front of certain pictures
 * themselves. Those fields are left as stored; their old address still works.
 */
final class ZenCommunityRest {

	/** Folders under uploads that hold community files. */
	const FOLDERS = [ '/zencommunity_uploads/', '/zencommunity/avatars/' ];

	/** Fields (and everything under them) the app joins to the site address. */
	const KEEP = [ 'avatar_url', 'featured_img', 'site_logo', 'site_logo_dark', 'logo', 'logo_dark', 'logoDark' ];

	/** @var callable( string ): string stored path to address */
	private $address;

	/** @var callable( string ): string address to stored path */
	private $stored_path;

	public function __construct( callable $address, callable $stored_path ) {
		$this->address     = $address;
		$this->stored_path = $stored_path;
	}

	public function register(): void {
		add_filter( 'rest_request_before_callbacks', [ $this, 'incoming' ], 5, 3 );
		add_filter( 'rest_post_dispatch', [ $this, 'outgoing' ], 50, 3 );
	}

	public function outgoing( $response, $server, $request ) {
		if ( self::is_ours( $request ) && $response instanceof \WP_HTTP_Response ) {
			$response->set_data( $this->rewrite( $response->get_data() ) );
		}
		return $response;
	}

	public function incoming( $response, $handler, $request ) {
		if ( ! self::is_ours( $request ) || 'GET' === $request->get_method() ) {
			return $response;
		}
		foreach ( $request->get_params() as $key => $value ) {
			$restored = $this->restore( $value );
			if ( $restored !== $value ) {
				$request->set_param( $key, $restored );
			}
		}
		return $response;
	}

	private static function is_ours( $request ): bool {
		return $request instanceof \WP_REST_Request && 0 === strpos( ltrim( $request->get_route(), '/' ), 'zencommunity' );
	}

	private function rewrite( $data, string $field = '' ) {
		if ( in_array( $field, self::KEEP, true ) ) {
			return $data;
		}
		if ( $data instanceof \JsonSerializable ) {
			$data = $data->jsonSerialize();
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $value ) {
				$data[ $key ] = $this->rewrite( $value, is_string( $key ) ? $key : '' );
			}
			return $data;
		}
		if ( $data instanceof \stdClass ) {
			$copy = clone $data;
			foreach ( get_object_vars( $copy ) as $key => $value ) {
				$copy->$key = $this->rewrite( $value, (string) $key );
			}
			return $copy;
		}
		if ( is_string( $data ) && self::is_media_address( $data ) ) {
			$address = (string) call_user_func( $this->address, $data );
			// The live chat screens recognise only https addresses as complete.
			return 'avatar' === $field && 0 !== strpos( $address, 'https://' ) ? $data : $address;
		}
		return $data;
	}

	private function restore( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $inner ) {
				$value[ $key ] = $this->restore( $inner );
			}
			return $value;
		}
		if ( is_string( $value ) && 0 === strpos( $value, 'http' ) && strlen( $value ) < 2000 && ! preg_match( '/\s/', $value ) ) {
			return (string) call_user_func( $this->stored_path, $value );
		}
		return $value;
	}

	/** A whole value that is a community file's path or address, not text mentioning one. */
	private static function is_media_address( string $value ): bool {
		if ( strlen( $value ) > 2000 || ( '/' !== ( $value[0] ?? '' ) && 0 !== strpos( $value, 'http' ) ) || preg_match( '/[\s<>"]/', $value ) ) {
			return false;
		}
		foreach ( self::FOLDERS as $folder ) {
			if ( false !== strpos( $value, $folder ) ) {
				return true;
			}
		}
		return false;
	}
}
