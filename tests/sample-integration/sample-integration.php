<?php
/**
 * Plugin Name: GemOffload sample integration
 * Description: A stand-in third-party plugin. It uses only the public API (docs/public-api.md).
 */

use GemOffload\Manager;
use GemOffload\Ref;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'gemoffload/loaded', function () {
	Manager::register_context( 'sample.documents', [
		'label'        => 'Sample documents',
		'product'      => 'Sample plugin',
		'visibility'   => 'private',
		'locked'       => [ 'visibility' ],
		'path'         => 'private/sample/{id}/{uuid}/{filename}',
		'remove_local' => true,
		// Only the user the document belongs to.
		'can_access'   => function ( $item, $user_id ) {
			return $user_id > 0 && (int) get_option( 'sample_owner_' . $item->source_id ) === $user_id;
		},
	] );
} );

/** What a real plugin would call from its "file saved" hook. */
function sample_save_document( int $id, string $path, int $owner ) {
	update_option( 'sample_owner_' . $id, $owner, false );
	return Manager::upload( $path, Ref::of( 'sample.documents', $id ) );
}

/** Its "file deleted" hook. */
function sample_delete_document( int $id ) {
	delete_option( 'sample_owner_' . $id );
	Manager::delete( Ref::of( 'sample.documents', $id ) );
}
