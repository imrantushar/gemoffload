<?php
namespace GemOffload\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A Cloud storage tab in Academy LMS's settings. Academy lets a plugin add a
 * settings tab through its own filters; this loads the script that does that
 * on Academy's settings screen, for people who manage the site.
 */
final class AcademySettings {

	/** Academy's settings screen. */
	const PAGE = 'academy-settings';

	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ], 20 );
		// Academy keeps other plugins' scripts off its own screens unless they are listed.
		add_filter( 'academy/allowed_third_party_plugins_assets', [ self::class, 'allow' ] );
	}

	/**
	 * @param string[] $slugs Plugin folders Academy lets load its screens.
	 * @return string[]
	 */
	public static function allow( $slugs ): array {
		$slugs   = (array) $slugs;
		$slugs[] = GEMOFFLOAD_PLUGIN_SLUG;
		return $slugs;
	}

	public static function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads which screen this is.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::PAGE !== $page || ! defined( 'ACADEMY_VERSION' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$asset_file = GEMOFFLOAD_ASSETS_DIR_PATH . sprintf( 'build/academy.%s.asset.php', GEMOFFLOAD_VERSION );
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = include $asset_file;

		wp_enqueue_style( 'gemoffload-academy', GEMOFFLOAD_ASSETS_URI . 'build/academy.css', [], $asset['version'] );
		wp_enqueue_script(
			'gemoffload-academy',
			GEMOFFLOAD_ASSETS_URI . sprintf( 'build/academy.%s.js', GEMOFFLOAD_VERSION ),
			array_merge( $asset['dependencies'], [ 'wp-api-fetch' ] ),
			$asset['version'],
			true
		);
		wp_localize_script( 'gemoffload-academy', 'GemOffloadAcademy', [ 'adminUrl' => admin_url() ] );
		wp_set_script_translations( 'gemoffload-academy', 'gemoffload', GEMOFFLOAD_ROOT_DIR_PATH . 'languages/' );
	}
}
