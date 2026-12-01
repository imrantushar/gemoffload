<?php
namespace GemOffload\Integrations;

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

	public function menu_slug(): string {
		return 'ablocks';
	}

	public function request_marker(): string {
		return 'ablocks';
	}

	protected function product(): string {
		return 'aBlocks';
	}

	protected function description(): string {
		return __( 'Files visitors send through aBlocks forms. Kept in the private bucket and opened only by administrators, including from links in form emails. Applies to new submissions.', 'gemoffload' );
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

	public function may_open( int $source_id, int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'manage_options' );
	}
}
