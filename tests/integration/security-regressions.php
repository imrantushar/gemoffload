<?php
// Security regressions from the review of the backup branch:
//  1. the restore maintenance page could be skipped by putting restore/step in the address;
//  2. private TruePlayer files opened to everyone once TruePlayer Pro was not active;
//  3. nothing told the administrator when a web server hands out the backup folder.
use GemOffload\Backups\Config;
use GemOffload\Backups\Exposure;
use GemOffload\Backups\Gate;
use GemOffload\Backups\Restore;
use GemOffload\Backups\Workspace;
use GemOffload\Integrations\TruePlayer;
use GemOffload\Items\Item;

function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }

// ── 1. The restore gate ─────────────────────────────────────────────────────
$token = 'test-restore-token-0123456789';
$arm   = function ( array $over = [] ) use ( $token ) {
	Workspace::write( Restore::STATE, $over + [
		'status'  => 'running',
		'closed'  => true,
		'touched' => time(),
		'token'   => hash( 'sha256', $token ),
	] );
};
$visit = function ( string $uri, array $get = [], array $server = [], array $cookie = [] ) {
	$saved = [ $_SERVER, $_GET, $_COOKIE ];
	$_SERVER = array_merge( $_SERVER, [ 'REQUEST_URI' => $uri ], $server );
	$_GET    = $get;
	$_COOKIE = $cookie;
	$closed  = Gate::closed();
	list( $_SERVER, $_GET, $_COOKIE ) = $saved;
	return $closed;
};

$arm();
check( 'gate: an ordinary visit is turned away', true === $visit( '/' ) );
check( 'gate: restore/step in the query string does not get in', true === $visit( '/?gemoffload/v1/restore/step' ) );
check( 'gate: nor on another page', true === $visit( '/wp-comments-post.php?x=gemoffload/v1/restore/abort' ) );
check( 'gate: nor as a rest_route on another script', true === $visit( '/wp-comments-post.php', [ 'rest_route' => '/gemoffload/v1/restore/step' ] ) );
check( 'gate: the restore\'s own call with its token gets in', false === $visit( '/wp-json/gemoffload/v1/restore/step', [], [ 'HTTP_X_GEMOFFLOAD_RESTORE' => $token ] ) );
check( 'gate: a wrong token does not', true === $visit( '/wp-json/gemoffload/v1/restore/step', [], [ 'HTTP_X_GEMOFFLOAD_RESTORE' => 'guess' ] ) );
check( 'gate: the browser that started the restore gets in by its cookie', false === $visit( '/', [], [], [ Gate::COOKIE => $token ] ) );
check( 'gate: a wrong cookie does not', true === $visit( '/', [], [], [ Gate::COOKIE => 'guess' ] ) );
$arm( [ 'touched' => time() - Gate::IDLE_LIMIT - 60 ] );
check( 'gate: a restore left idle opens the site', false === $visit( '/' ) );
$arm( [ 'closed' => false ] );
check( 'gate: nothing is blocked before the restore starts replacing data', false === $visit( '/' ) );
$arm( [ 'status' => 'done' ] );
check( 'gate: nor after it is done', false === $visit( '/' ) );
Workspace::forget( Restore::STATE );

// ── 2. TruePlayer private files ─────────────────────────────────────────────
if ( class_exists( '\TruePlayer\Pro' ) ) {
	check( 'truePlayer: Pro is loaded here, so the without-Pro case cannot be tested', true );
} else {
	$admin      = (int) get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0];
	$subscriber = username_exists( 'sec-subscriber' ) ?: wp_create_user( 'sec-subscriber', wp_generate_password(), 'sec-subscriber@example.test' );
	( new WP_User( $subscriber ) )->set_role( 'subscriber' );
	$video = wp_insert_post( [ 'post_title' => 'A private video', 'post_status' => 'publish', 'post_author' => $admin ] );

	$integration = new TruePlayer();
	$allowed     = new ReflectionMethod( $integration, 'viewer_allowed' );
	$allowed->setAccessible( true );
	check( 'trueplayer: without Pro a guest cannot open a private video', false === $allowed->invoke( $integration, $video, 0 ) );
	check( 'trueplayer: nor a logged-in subscriber', false === $allowed->invoke( $integration, $video, (int) $subscriber ) );
	check( 'trueplayer: an editor of the video can', true === $allowed->invoke( $integration, $video, $admin ) );

	$item              = new Item();
	$item->source_type = TruePlayer::KEY;
	$item->source_id   = $video;
	wp_set_current_user( 0 );
	check( 'trueplayer: the /?gemoffload_file= link refuses a guest', false === $integration->own_file_access( false, $item ) );
	wp_set_current_user( $admin );
	check( 'trueplayer: and opens for the editor', true === $integration->own_file_access( false, $item ) );
	wp_set_current_user( 0 );
	wp_delete_post( $video, true );
}

// ── 3. A backup folder the web server hands out ─────────────────────────────
$store = WP_CONTENT_DIR . '/gemoffload-exposure-store';
wp_mkdir_p( $store );
Config::save( [ 'destinations' => [ [ 'id' => 'disk', 'type' => 'local', 'label' => 'Disk', 'enabled' => true, 'settings' => [ 'path' => $store ] ] ] ] );
$base = Workspace::base();
$mode  = 'static';
$asked = [];
$web   = function ( $pre, $args, $url ) use ( &$mode, &$asked ) {
	if ( false === strpos( $url, '/probe-' ) ) {
		return $pre;
	}
	$asked[] = $url;
	$empty = [ 'headers' => [], 'cookies' => [], 'filename' => null ];
	if ( 'error' === $mode ) {
		return new WP_Error( 'http_request_failed', 'Could not connect' );
	}
	if ( 'denied' === $mode ) {
		return $empty + [ 'body' => 'Forbidden', 'response' => [ 'code' => 403, 'message' => 'Forbidden' ] ];
	}
	// A server that hands out files: read the file the way it would.
	$path = WP_CONTENT_DIR . '/' . substr( $url, strlen( content_url( '/' ) ) );
	return $empty + [ 'body' => (string) @file_get_contents( $path ), 'response' => [ 'code' => 200, 'message' => 'OK' ] ];
};
add_filter( 'pre_http_request', $web, 10, 3 );

check( 'exposure: a folder in wp-content maps to its web address', 0 === strpos( (string) Exposure::url_of( $base ), content_url( '/' ) ), (string) Exposure::url_of( $base ) );
check( 'exposure: a folder outside the website has none', null === Exposure::url_of( sys_get_temp_dir() . '/gemoffload-elsewhere' ) );

check( 'exposure: a server that hands out files is reported', Exposure::EXPOSED === Exposure::refresh() );
$result = Exposure::result();
check( 'exposure: with both folders named', Exposure::EXPOSED === $result['state'] && in_array( $base, $result['folders'], true ) && in_array( wp_normalize_path( $store ), $result['folders'], true ), implode( ' ', $result['folders'] ) );
check( 'exposure: the test files are removed', ! glob( $base . '/probe-*.txt' ) && ! glob( $store . '/probe-*.txt' ) );

$mode = 'denied';
check( 'exposure: a server that refuses is fine', Exposure::SAFE === Exposure::refresh() && ! Exposure::exposed() );
$mode = 'error';
check( 'exposure: a request that fails is unknown, never "fine"', Exposure::UNKNOWN === Exposure::refresh() );

Config::save( [ 'destinations' => [ [ 'id' => 'disk', 'type' => 'local', 'label' => 'Disk', 'enabled' => true, 'settings' => [ 'path' => sys_get_temp_dir() . '/gemoffload-elsewhere' ] ] ] ] );
$mode = 'static';
check( 'exposure: an old answer does not carry over to a changed folder', Exposure::UNKNOWN === Exposure::result()['state'] );
Exposure::refresh();
check( 'exposure: a folder outside the website is not asked about', ! preg_grep( '#gemoffload-elsewhere#', $asked ) );

remove_filter( 'pre_http_request', $web, 10 );
delete_option( Exposure::OPTION );
Workspace::remove_tree( $store );
