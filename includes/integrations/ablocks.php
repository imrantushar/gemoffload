<?php
namespace GemOffload\Integrations;

use GemOffload\Items\ItemRepository;
use GemOffload\Keys;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * aBlocks Pro form uploads: private, opened by administrators.
 */
final class ABlocks extends FolderIntegration {

	public function key(): string {
		return 'ablocks.form_uploads';
	}

	public function label(): string {
		return __( 'Form uploads', 'gemoffload' );
	}

	/**
	 * No page of its own: the switches live in aBlocks's settings, on the Cloud storage tab.
	 */
	public function menu_slug(): string {
		return '';
	}

	public function request_marker(): string {
		return 'ablocks';
	}

	protected function product(): string {
		return 'aBlocks';
	}

	protected function description(): string {
		return __( 'Files visitors send through aBlocks forms. Kept in the private bucket and opened only by administrators, including from links in form emails. Includes the files of earlier saved entries.', 'gemoffload' );
	}

	public function detected(): bool {
		return defined( 'ABLOCKS_PRO_VERSION' );
	}

	public function hooks(): void {
		// After aBlocks Pro has saved the files and described them in the data.
		add_filter( 'ablocks/form_builder/filtered_data', [ $this, 'on_submission' ], 99, 1 );
	}

	/**
	 * @param mixed $data Form fields; file fields hold a JSON list of files.
	 * @return mixed The data, unchanged.
	 */
	public function on_submission( $data ) {
		if ( ! is_array( $data ) || ! $this->enabled() ) {
			return $data;
		}
		$uploads = wp_get_upload_dir();
		foreach ( $data as $field ) {
			$files = is_array( $field ) && is_string( $field['value'] ?? null ) ? json_decode( $field['value'], true ) : null;
			foreach ( is_array( $files ) ? $files : [] as $file ) {
				if ( ! is_array( $file ) || 'file' !== ( $file['type'] ?? '' ) || empty( $file['name'] ) ) {
					continue;
				}
				// aBlocks saves into the current month's folder under this random name.
				$name = (string) $file['name'];
				$path = trailingslashit( $uploads['path'] ) . $name;
				// Only a file aBlocks itself just wrote: a typed value can't name another.
				if ( preg_match( '/^[a-f0-9]{32}\.[A-Za-z0-9]+$/', $name ) && is_file( $path ) && filemtime( $path ) > time() - HOUR_IN_SECONDS ) {
					$this->store( self::id_for_path( $path ), $path );
				}
			}
		}
		return $data;
	}

	/** Files named by saved form entries; each entry records the file's address. */
	protected function own_files(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'ablocks_form_meta';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aBlocks' own table.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return [];
		}
		$values = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE meta_value LIKE %s ORDER BY meta_id', $table, '%' . $wpdb->esc_like( '"file"' ) . '%' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$basedir = trailingslashit( wp_get_upload_dir()['basedir'] );
		$out     = [];
		foreach ( $values as $value ) {
			$files = json_decode( (string) $value, true );
			foreach ( is_array( $files ) ? $files : [] as $file ) {
				if ( ! is_array( $file ) || 'file' !== ( $file['type'] ?? '' ) ) {
					continue;
				}
				$name = (string) ( $file['name'] ?? '' );
				// The month folder from the address, and only the random name aBlocks gives.
				if ( ! preg_match( '/^[a-f0-9]{32}\.[A-Za-z0-9]+$/', $name ) || ! preg_match( '#/uploads/((?:\d{4}/\d{2}/)?)' . preg_quote( $name, '#' ) . '$#', (string) ( $file['url'] ?? '' ), $m ) ) {
					continue;
				}
				$path = $basedir . $m[1] . $name;
				if ( $this->may_take( $path ) ) {
					$out[ self::id_for_path( $path ) ] = $path;
				}
			}
		}
		return $out;
	}

	/**
	 * A form value is typed by a visitor, so a file that belongs to the media
	 * library or to something else already stored is left alone.
	 */
	private function may_take( string $path ): bool {
		global $wpdb;
		$item = ItemRepository::find_by_path( $path );
		if ( $item ) {
			return $item->source_type === $this->key();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one lookup by file.
		return ! $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", Keys::relative_to_uploads( $path ) ) );
	}

	public function may_open( int $source_id, int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'manage_options' );
	}
}
