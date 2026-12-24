<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customer identity documents StoreEngine Pro's point of sale keeps in a folder
 * above the WordPress folder, where no other backup part reaches.
 *
 * Only files this site's own tables list are taken: neighbouring installs can
 * share that folder. Documents StoreEngine keeps under uploads instead are part
 * of the uploads backup already.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 */
final class Documents {

	const COMPONENT = 'documents';
	const TABLE     = 'storeengine_pos_customer_documents';

	/** The folder outside the website folder, as StoreEngine Pro chooses it. */
	public static function dir(): string {
		// StoreEngine Pro's own filter, so a moved folder is followed.
		$outside = (string) apply_filters( 'storeengine_pos_private_dir', trailingslashit( dirname( untrailingslashit( ABSPATH ) ) ) . 'storeengine-pos-private' );
		return wp_normalize_path( untrailingslashit( $outside ) . '/customers' );
	}

	/** @return string[] Names of this site's documents that are in that folder. */
	public static function names(): array {
		global $wpdb;
		$names = [];
		$sites = is_multisite() ? get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) : [ get_current_blog_id() ];
		$dir   = self::dir();
		foreach ( $sites as $site ) {
			$table = $wpdb->get_blog_prefix( (int) $site ) . self::TABLE;
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				continue;
			}
			foreach ( (array) $wpdb->get_col( "SELECT file_path FROM `{$table}`" ) as $name ) {
				$name = basename( (string) $name );
				if ( '' !== $name && is_file( "{$dir}/{$name}" ) ) {
					$names[ $name ] = true;
				}
			}
		}
		return array_map( 'strval', array_keys( $names ) );
	}

	/** Whether a restore can put documents back where StoreEngine looks first. */
	public static function restorable(): bool {
		$dir = self::dir();
		return ( is_dir( $dir ) || wp_mkdir_p( $dir ) ) && wp_is_writable( $dir );
	}
}
