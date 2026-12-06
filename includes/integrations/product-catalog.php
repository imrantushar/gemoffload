<?php
namespace GemOffload\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The products GemOffload supports (Kodezen's own, and a few by other makers), and what each one
 * still needs on this site: nothing, switching on, or installing.
 */
final class ProductCatalog {

	/** How long WordPress.org's answer about offering a plugin is remembered. */
	const OFFERED_FOR = 12 * HOUR_IN_SECONDS;
	const REFUSED_FOR = HOUR_IN_SECONDS;

	/**
	 * Product name (as its contexts use it) => the plugins it needs, in order.
	 * An empty slug means the plugin is not on WordPress.org.
	 */
	private static function products(): array {
		$plugin = function ( string $file, string $name, string $slug, string $url ): array {
			return compact( 'file', 'name', 'slug', 'url' );
		};

		return [
			'Academy LMS'  => [ $plugin( 'academy/academy.php', 'Academy LMS', 'academy', 'https://academylms.net/' ) ],
			'StoreEngine'  => [ $plugin( 'storeengine/storeengine.php', 'StoreEngine', 'storeengine', 'https://storeengine.pro/' ) ],
			'ZenCommunity' => [ $plugin( 'zencommunity/zencommunity.php', 'ZenCommunity', 'zencommunity', 'https://zencommunity.pro/' ) ],
			'aBlocks'      => [
				$plugin( 'ablocks/ablocks.php', 'aBlocks', 'ablocks', 'https://ablocks.pro/' ),
				$plugin( 'ablocks-pro/ablocks-pro.php', 'aBlocks Pro', '', 'https://ablocks.pro/' ),
			],
			'Zaplane'      => [ $plugin( 'zaplane/zaplane.php', 'Zaplane', 'zaplane', 'https://zaplane.app/' ) ],
			'TruePlayer'   => [ $plugin( 'trueplayer/trueplayer.php', 'TruePlayer', 'trueplayer', 'https://true-player.net/' ) ],
			'QuizPress'    => [ $plugin( 'quizpress/quizpress.php', 'QuizPress', 'quizpress', 'https://quizpress.pro/' ) ],
			'GemBoards'    => [ $plugin( 'gemboards/gemboards.php', 'GemBoards', 'gemboards', 'https://gemboards.com/' ) ],
			// Made by others; GemOffload supports them without their involvement.
			'Tutor LMS'        => [ $plugin( 'tutor/tutor.php', 'Tutor LMS', 'tutor', 'https://tutorlms.com/' ) ],
			'WooCommerce'      => [ $plugin( 'woocommerce/woocommerce.php', 'WooCommerce', 'woocommerce', 'https://woocommerce.com/' ) ],
			'BuddyPress'       => [ $plugin( 'buddypress/bp-loader.php', 'BuddyPress', 'buddypress', 'https://wordpress.org/plugins/buddypress/' ) ],
			'Fluent Community' => [ $plugin( 'fluent-community/fluent-community.php', 'Fluent Community', 'fluent-community', 'https://wordpress.org/plugins/fluent-community/' ) ],
		];
	}

	/** Products in products() that other makers publish. */
	const THIRD_PARTY = [ 'Tutor LMS', 'WooCommerce', 'Fluent Community', 'BuddyPress' ];

	/**
	 * One row per product. state is active, inactive (installed, switched off)
	 * or missing; plugin, label, slug and url describe the plugin it needs next.
	 *
	 * @return array<int,array{product:string,third_party:bool,state:string,plugin:string,label:string,slug:string,url:string,can_install:bool,can_activate:bool}>
	 */
	public static function status(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = get_plugins();
		$rows      = [];

		foreach ( self::products() as $product => $plugins ) {
			$row = [
				'product'      => $product,
				'third_party'  => in_array( $product, self::THIRD_PARTY, true ),
				'state'        => 'active',
				'plugin'       => '',
				'label'        => $product,
				'slug'         => '',
				'url'          => $plugins[0]['url'],
				'can_install'  => false,
				'can_activate' => false,
			];
			foreach ( $plugins as $needed ) {
				if ( is_plugin_active( $needed['file'] ) ) {
					continue;
				}
				$there               = isset( $installed[ $needed['file'] ] );
				$row['state']        = $there ? 'inactive' : 'missing';
				// The name WordPress's plugins endpoint knows it by.
				$row['plugin']       = substr( $needed['file'], 0, -4 );
				$row['label']        = $needed['name'];
				$row['slug']         = $needed['slug'];
				$row['url']          = $needed['url'];
				$row['can_activate'] = $there && current_user_can( 'activate_plugin', $needed['file'] );
				$row['can_install']  = ! $there && '' !== $needed['slug'] && current_user_can( 'install_plugins' ) && self::offered( $needed['slug'] );
				break;
			}
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Whether WordPress.org hands this plugin out right now. A listing can be
	 * closed for a while, and an Install button would only fail then.
	 */
	private static function offered( string $slug ): bool {
		$key   = 'gemoffload_offered_' . $slug;
		$known = get_site_transient( $key );
		if ( false !== $known ) {
			return 'yes' === $known;
		}
		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		$info = plugins_api( 'plugin_information', [
			'slug'   => $slug,
			'fields' => [ 'sections' => false ],
		] );
		$yes  = ! is_wp_error( $info ) && ! empty( $info->download_link );
		set_site_transient( $key, $yes ? 'yes' : 'no', $yes ? self::OFFERED_FOR : self::REFUSED_FOR );

		return $yes;
	}
}
