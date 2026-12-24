<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;
use GemOffload\Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * BuddyPress member and group pictures.
 *
 * BuddyPress keeps avatars in uploads/avatars and uploads/group-avatars. GemOffload
 * copies them to the public bucket and, once a copy is stored, prints its
 * address in place of the one on this server. The files stay where
 * BuddyPress put them, so switching this off, or removing GemOffload, changes
 * nothing there. Cover images and files other plugins add to BuddyPress are
 * not touched.
 *
 * Off until an administrator switches it on. Listed as a third-party
 * integration: it is not made by Kodezen.
 */
final class BuddyPress extends FolderIntegration {

	const KEY = 'buddypress.avatars';

	/** Folders under uploads that hold avatars. */
	const FOLDERS = [ 'avatars', 'group-avatars' ];

	private const IMAGES = [ 'jpg', 'jpeg', 'png', 'gif', 'webp' ];

	public function key(): string {
		return self::KEY;
	}

	public function label(): string {
		return __( 'Member and group pictures', 'gemoffload' );
	}

	protected function product(): string {
		return 'BuddyPress';
	}

	protected function description(): string {
		return __( 'Profile and group pictures. Copied to the public bucket and served from there; the files on this server stay as they are. Cover images are not moved.', 'gemoffload' );
	}

	public function detected(): bool {
		return defined( 'BP_VERSION' ) && function_exists( 'buddypress' );
	}

	public function request_marker(): string {
		return 'buddypress';
	}

	/** Public files need no private bucket. */
	public function enabled(): bool {
		return $this->switched_on() && Manager::available();
	}

	public function register_context(): void {
		Contexts::register( $this->key(), [
			'label'       => $this->label(),
			'product'     => $this->product(),
			'source'      => $this->product(),
			'description' => $this->description(),
			'visibility'  => 'public',
			'path'        => '{prefix}/{file}',
			'locked'      => [ 'visibility' ],
			'opt_in'      => true,
			'third_party' => true,
		] );
	}

	public function hooks(): void {
		add_filter( 'bp_core_fetch_avatar_url', [ $this, 'avatar_url' ] );
		add_filter( 'bp_core_fetch_avatar', [ $this, 'avatar_html' ] );
		// Picked up within minutes anyway; these make it immediate.
		add_action( 'xprofile_avatar_uploaded', [ $this, 'on_avatar' ] );
		add_action( 'groups_avatar_uploaded', [ $this, 'on_avatar' ] );
	}

	/**
	 * @param mixed $url An avatar address.
	 * @return mixed
	 */
	public function avatar_url( $url ) {
		if ( ! $this->enabled() || ! is_string( $url ) ) {
			return $url;
		}
		$path = self::path_for_url( $url );
		return '' !== $path ? ( Manager::url_for_path( $path ) ?? $url ) : $url;
	}

	/**
	 * @param mixed $html An <img> element.
	 * @return mixed
	 */
	public function avatar_html( $html ) {
		if ( ! $this->enabled() || ! is_string( $html ) || false === strpos( $html, 'src="' ) ) {
			return $html;
		}
		return preg_replace_callback( '/\ssrc="([^"]+)"/', function ( $m ) {
			$url = html_entity_decode( $m[1] );
			$new = $this->avatar_url( $url );
			return $new === $url ? $m[0] : ' src="' . esc_url( $new ) . '"';
		}, $html, 1 );
	}

	/** Copy the pictures of whoever just changed theirs. */
	public function on_avatar(): void {
		if ( ! $this->enabled() ) {
			return;
		}
		$this->pick_up( self::RECENT );
	}

	/** How many new files one look takes. */
	const RECENT = 20;

	/** @return array<int,string> source ID => path */
	protected function own_files(): array {
		$base = trailingslashit( wp_get_upload_dir()['basedir'] );
		$out  = [];
		foreach ( self::FOLDERS as $folder ) {
			$dir = $base . $folder;
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				$path = $file->getPathname();
				if ( $file->isFile() && in_array( strtolower( $file->getExtension() ), self::IMAGES, true ) && self::inside_uploads( $path ) ) {
					$out[ self::id_for_path( $path ) ] = $path;
				}
			}
		}
		return $out;
	}

	/** Server copies are never removed. */
	protected function retry_removals(): void {}

	/** Nobody is asked: the pictures are public. */
	public function may_open( int $source_id, int $user_id ): bool {
		return true;
	}
}
