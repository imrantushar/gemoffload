<?php
namespace GemOffload\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A Cloud storage tab in the settings of Academy LMS, StoreEngine and
 * ZenCommunity. Each lists the tab itself, whether or not GemOffload is active,
 * and lets a plugin fill it through a filter; this loads the script that does
 * that on each product's settings screen, for people who manage the site.
 */
final class ProductSettings {

	/**
	 * Settings screens by `page` value: the constant that says the product is
	 * active, and the allow-list filter it uses (if any) to keep other plugins'
	 * scripts off its screens.
	 *
	 * @var array<string, array{constant:string, allow?:string}>
	 */
	const SCREENS = [
		'academy-settings'    => [
			'constant' => 'ACADEMY_VERSION',
			'allow'    => 'academy/allowed_third_party_plugins_assets',
		],
		'storeengine-settings' => [ 'constant' => 'STOREENGINE_VERSION' ],
		'zencommunity-general' => [ 'constant' => 'ZENCOMMUNITY_VERSION' ],
	];

	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ], 20 );
		foreach ( self::SCREENS as $screen ) {
			if ( ! empty( $screen['allow'] ) ) {
				add_filter( $screen['allow'], [ self::class, 'allow' ] );
			}
		}
	}

	/**
	 * @param string[] $slugs Plugin folders a product lets load its screens.
	 * @return string[]
	 */
	public static function allow( $slugs ): array {
		$slugs   = (array) $slugs;
		$slugs[] = GEMOFFLOAD_PLUGIN_SLUG;
		return $slugs;
	}

	public static function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads which screen this is.
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$screen = self::SCREENS[ $page ] ?? null;
		if ( ! $screen || ! defined( $screen['constant'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$asset_file = GEMOFFLOAD_ASSETS_DIR_PATH . sprintf( 'build/settings.%s.asset.php', GEMOFFLOAD_VERSION );
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = include $asset_file;

		wp_enqueue_style( 'gemoffload-settings', GEMOFFLOAD_ASSETS_URI . 'build/settings.css', [], $asset['version'] );
		// In the head, so the filters exist before a product draws its tab.
		wp_enqueue_script(
			'gemoffload-settings',
			GEMOFFLOAD_ASSETS_URI . sprintf( 'build/settings.%s.js', GEMOFFLOAD_VERSION ),
			array_merge( $asset['dependencies'], [ 'wp-api-fetch' ] ),
			$asset['version'],
			false
		);
		wp_localize_script( 'gemoffload-settings', 'GemOffloadProductSettings', [ 'adminUrl' => admin_url() ] );
		wp_set_script_translations( 'gemoffload-settings', 'gemoffload', GEMOFFLOAD_ROOT_DIR_PATH . 'languages/' );
	}
}
