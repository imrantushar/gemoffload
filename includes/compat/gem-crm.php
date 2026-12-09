<?php
namespace GemOffload\Compat;

use GemOffload\Media\UrlRewriter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GemCRM saves a contact's photo as the path part of the address WordPress
 * gives, and shows it from this site. While it saves, hand it the uploads
 * address: that one keeps working after the file moves, and a cloud address
 * (which may carry the bucket's name in its path) would not.
 */
final class GemCrm {

	public static function init(): void {
		add_filter( 'rest_request_before_callbacks', [ self::class, 'before' ], 10, 3 );
		add_filter( 'rest_request_after_callbacks', [ self::class, 'after' ], 10, 3 );
	}

	public static function before( $response, $handler, $request ) {
		if ( self::saves( $request ) ) {
			remove_filter( 'wp_get_attachment_url', [ UrlRewriter::class, 'attachment_url' ], 99 );
		}
		return $response;
	}

	public static function after( $response, $handler, $request ) {
		// Only put back what is normally there.
		if ( self::saves( $request ) && has_filter( 'wp_get_attachment_image_src', [ UrlRewriter::class, 'image_src' ] ) ) {
			add_filter( 'wp_get_attachment_url', [ UrlRewriter::class, 'attachment_url' ], 99, 2 );
		}
		return $response;
	}

	private static function saves( $request ): bool {
		return $request instanceof \WP_REST_Request && 'GET' !== $request->get_method() && 0 === strpos( $request->get_route(), '/gemcrm/' );
	}
}
