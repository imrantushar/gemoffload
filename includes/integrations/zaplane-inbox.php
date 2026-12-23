<?php
namespace GemOffload\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Files visitors attach to Zaplane inbox messages. Zaplane protects them with
 * an unguessable name; the same stays true once they are in the private bucket.
 */
final class ZaplaneInbox extends FolderIntegration {

	const FOLDER = 'zaplane-inbox';

	public function key(): string {
		return 'zaplane.inbox';
	}

	public function label(): string {
		return __( 'Inbox attachments', 'gemoffload' );
	}

	/**
	 * No page of its own: the switches live in Zaplane's settings, on the Cloud storage tab.
	 */
	public function menu_slug(): string {
		return '';
	}

	public function request_marker(): string {
		return 'zaplane';
	}

	protected function product(): string {
		return 'Zaplane';
	}

	protected function description(): string {
		return __( 'Files visitors attach to chat messages. Moved to the private bucket; the original link, with its random name, keeps working for whoever has it.', 'gemoffload' );
	}

	public function detected(): bool {
		return defined( 'ZAPLANE_VERSION' );
	}

	protected function link_is_key(): bool {
		return true;
	}

	public function hooks(): void {
		add_filter( 'wp_handle_upload', [ $this, 'on_upload' ], 99, 1 );
	}

	/**
	 * @param mixed $upload WordPress's result: file, url, type.
	 * @return mixed The result, unchanged.
	 */
	public function on_upload( $upload ) {
		if ( is_array( $upload ) && ! empty( $upload['file'] ) && self::is_inbox_file( (string) $upload['file'] ) ) {
			$this->store( self::id_for_path( (string) $upload['file'] ), (string) $upload['file'] );
		}
		return $upload;
	}

	public function may_open( int $source_id, int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'manage_options' );
	}

	protected function own_files(): array {
		$root = trailingslashit( wp_get_upload_dir()['basedir'] ) . self::FOLDER;
		if ( ! is_dir( $root ) ) {
			return [];
		}
		$out = [];
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$path = wp_normalize_path( $file->getPathname() );
			if ( $file->isFile() && self::is_inbox_file( $path ) ) {
				$out[ self::id_for_path( $path ) ] = $path;
			}
		}
		return $out;
	}

	private static function is_inbox_file( string $path ): bool {
		$root = trailingslashit( wp_normalize_path( wp_get_upload_dir()['basedir'] ) ) . self::FOLDER . '/';
		$path = wp_normalize_path( $path );
		return 0 === strpos( $path, $root ) && 'php' !== strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
	}
}
