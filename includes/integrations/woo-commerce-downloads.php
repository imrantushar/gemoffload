<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;
use GemOffload\Manager;
use GemOffload\Ref;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce downloadable product files.
 *
 * WooCommerce checks the order, the download limit and the expiry itself and
 * only then serves the file. GemOffload copies each file in the uploads folder
 * to the private bucket; when WooCommerce is about to serve one that is stored,
 * the download method becomes a redirect to a short-lived signed link. Any
 * file that is not stored yet is served by WooCommerce exactly as before, and
 * the copy on this server is never removed.
 *
 * Off until an administrator switches it on. Listed as a third-party
 * integration: it is not made by Kodezen.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce keeps the file list in post meta.
 */
final class WooCommerceDownloads extends FolderIntegration {

	const KEY    = 'woocommerce.downloads';
	const META   = '_downloadable_files';
	const METHOD = 'gemoffload';

	public function key(): string {
		return self::KEY;
	}

	public function label(): string {
		return __( 'Downloadable product files', 'gemoffload' );
	}

	protected function product(): string {
		return 'WooCommerce';
	}

	protected function description(): string {
		return __( 'Files customers download after buying. Copied to the private bucket and served through a short-lived link once WooCommerce has checked the order. The files on this server stay where they are.', 'gemoffload' );
	}

	public function detected(): bool {
		return defined( 'WC_VERSION' ) && class_exists( 'WC_Download_Handler' );
	}

	public function request_marker(): string {
		return 'woocommerce';
	}

	public function register_context(): void {
		Contexts::register( $this->key(), [
			'label'       => $this->label(),
			'product'     => $this->product(),
			'source'      => $this->product(),
			'description' => $this->description(),
			'visibility'  => 'private',
			'path'        => 'private/{context}/{Y}/{m}/{uuid}/{filename}',
			'locked'      => [ 'visibility' ],
			'opt_in'      => true,
			'third_party' => true,
		] );
	}

	public function hooks(): void {
		add_filter( 'woocommerce_file_download_method', [ $this, 'method' ], 10, 3 );
		add_action( 'woocommerce_download_file_' . self::METHOD, [ $this, 'serve' ], 10, 2 );
		// A file added to a product is copied as soon as the product is saved.
		add_action( 'woocommerce_process_product_meta', [ $this, 'on_product_saved' ], 20 );
	}

	/**
	 * @param mixed $method    The download method WooCommerce chose.
	 * @param mixed $file_path The file's address.
	 * @return mixed
	 */
	public function method( $method, $product_id = 0, $file_path = '' ) {
		return $this->enabled() && is_string( $file_path ) && $this->item_for( $file_path ) ? self::METHOD : $method;
	}

	/**
	 * Hand the customer over to the signed link. WooCommerce has already
	 * checked the order, and counted the download.
	 */
	public function serve( $file_path, $filename = '' ): void {
		$item = is_string( $file_path ) ? $this->item_for( $file_path ) : null;
		$url  = $item ? Manager::temporary_url( Ref::of( self::KEY, (int) $item->source_id ), [
			'filename'    => (string) $filename,
			'disposition' => 'attachment',
		] ) : null;
		if ( ! $url || is_wp_error( $url ) ) {
			// Not ready: let WooCommerce serve its own copy.
			do_action( 'woocommerce_download_file_force', $file_path, $filename );
			return;
		}
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- a signed link on the bucket's host.
		wp_redirect( $url );
		exit;
	}

	/** The stored copy of a download's file, when there is one. */
	private function item_for( string $file_path ) {
		$path = self::path_for_url( $file_path );
		if ( '' === $path ) {
			$parsed = \WC_Download_Handler::parse_file_path( $file_path );
			$path   = ! empty( $parsed['remote_file'] ) ? '' : (string) $parsed['file_path'];
		}
		if ( '' === $path || ! self::inside_uploads( $path ) ) {
			return null;
		}
		$item = Manager::find_by_path( $path );
		return $item && $item->is_synced() && self::KEY === $item->source_type ? $item : null;
	}

	public function on_product_saved( $product_id ): void {
		foreach ( $this->files_of( (int) $product_id ) as $id => $path ) {
			$this->store( $id, $path );
		}
	}

	/**
	 * @return array<int,string> source ID => path, for one product
	 */
	private function files_of( int $product_id ): array {
		$out   = [];
		$files = get_post_meta( $product_id, self::META, true );
		foreach ( is_array( $files ) ? $files : [] as $file ) {
			$path = is_array( $file ) && is_string( $file['file'] ?? null ) ? self::path_for_url( $file['file'] ) : '';
			if ( '' !== $path && is_file( $path ) ) {
				$out[ self::id_for_path( $path ) ] = $path;
			}
		}
		return $out;
	}

	protected function own_files(): array {
		global $wpdb;
		$out  = [];
		$rows = (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id", self::META ) );
		foreach ( $rows as $product_id ) {
			$out += $this->files_of( (int) $product_id );
		}
		return $out;
	}

	/** Server copies are never removed. */
	protected function retry_removals(): void {}

	/** WooCommerce decides who may download; GemOffload only stores. */
	public function may_open( int $source_id, int $user_id ): bool {
		return false;
	}
}
