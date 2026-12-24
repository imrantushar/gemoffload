<?php
// Built-in products: what each one still needs, and who is offered which step.
use GemOffload\Integrations\ProductCatalog;

require_once ABSPATH . 'wp-admin/includes/plugin.php';
function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
function row( string $product ): array { wp_clean_plugins_cache(); foreach ( ProductCatalog::status() as $r ) { if ( $r['product'] === $product ) { return $r; } } return []; }
function stub( string $file, string $name ) { $path = WP_PLUGIN_DIR . "/$file"; wp_mkdir_p( dirname( $path ) ); file_put_contents( $path, "<?php\n/**\n * Plugin Name: $name\n */\n" ); }
function forget() { global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%gemoffload_offered_%'" ); wp_cache_flush(); }
function call( string $method, string $route, array $params = [] ) { $r = new WP_REST_Request( $method, $route ); foreach ( $params as $k => $v ) { $r->set_param( $k, $v ); } return rest_do_request( $r ); }
wp_set_current_user( 1 );

// Stands in for WordPress.org: two listings are closed.
add_filter( 'plugins_api', function ( $result, $action, $args ) {
	return in_array( $args->slug, [ 'academy', 'quizpress' ], true ) ? new WP_Error( 'plugins_api_failed', 'closed' ) : (object) [ 'slug' => $args->slug, 'download_link' => 'https://downloads.wordpress.org/plugin/x.zip' ];
}, 10, 3 );
forget();

$products = array_column( ProductCatalog::status(), 'product' );
// Our own products first, then the third-party plugins GemOffload works with.
$expected = [ 'Academy LMS', 'StoreEngine', 'ZenCommunity', 'aBlocks', 'Zaplane', 'TruePlayer', 'QuizPress', 'GemBoards', 'Tutor LMS', 'WooCommerce', 'BuddyPress', 'Fluent Community' ];
check( 'catalog: every built-in product is listed', count( $expected ) === count( $products ) && ! array_diff( $expected, $products ) && ! array_diff( $products, $expected ), implode( ', ', $products ) );
$r = row( 'StoreEngine' );
check( 'missing: offered for install', 'missing' === $r['state'] && $r['can_install'] && 'storeengine' === $r['slug'] && ! $r['can_activate'] );
$r = row( 'Academy LMS' );
check( 'missing: a closed listing gets its website instead', 'missing' === $r['state'] && ! $r['can_install'] && 'https://academylms.net/' === $r['url'] );

stub( 'storeengine/storeengine.php', 'StoreEngine' );
$r = row( 'StoreEngine' );
check( 'installed: offered for activation', 'inactive' === $r['state'] && $r['can_activate'] && ! $r['can_install'] && 'storeengine/storeengine' === $r['plugin'], $r['plugin'] );
$res = call( 'POST', '/wp/v2/plugins/' . $r['plugin'], [ 'status' => 'active' ] );
check( 'activate: WordPress\'s endpoint takes that name', 200 === $res->get_status(), (string) $res->get_status() );
check( 'activated: the product is in use', 'active' === row( 'StoreEngine' )['state'] );

stub( 'ablocks/ablocks.php', 'aBlocks' ); wp_clean_plugins_cache(); activate_plugin( 'ablocks/ablocks.php' );
$r = row( 'aBlocks' );
check( 'needs two: with the free plugin on, the Pro one is asked for', 'missing' === $r['state'] && 'aBlocks Pro' === $r['label'] && ! $r['can_install'] );
stub( 'ablocks-pro/ablocks-pro.php', 'aBlocks Pro' );
$r = row( 'aBlocks' );
check( 'needs two: then activating Pro', 'inactive' === $r['state'] && 'ablocks-pro/ablocks-pro' === $r['plugin'] );

check( 'rest: administrators read the list', 200 === call( 'GET', '/gemoffload/v1/products' )->get_status() );
$editor = wp_insert_user( [ 'user_login' => 'cat-editor', 'user_pass' => wp_generate_password( 24 ), 'role' => 'editor' ] );
wp_set_current_user( $editor );
check( 'rest: others may not', in_array( call( 'GET', '/gemoffload/v1/products' )->get_status(), [ 401, 403 ], true ) );
$r = row( 'GemBoards' );
check( 'permissions: no install button without the right to install', ! $r['can_install'] && ! row( 'aBlocks' )['can_activate'] );

wp_set_current_user( 1 );
deactivate_plugins( [ 'storeengine/storeengine.php', 'ablocks/ablocks.php' ] );
foreach ( [ 'storeengine', 'ablocks', 'ablocks-pro' ] as $dir ) { array_map( 'unlink', glob( WP_PLUGIN_DIR . "/$dir/*" ) ); rmdir( WP_PLUGIN_DIR . "/$dir" ); }
forget();
