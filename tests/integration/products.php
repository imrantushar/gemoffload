<?php
// Product folders and records, against stand-in tables.
use GemOffload\Contexts;
use GemOffload\Integrations\ABlocks;
use GemOffload\Integrations\GemBoards;
use GemOffload\Items\ItemRepository;
use GemOffload\Settings;

function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
function drain() { $r = ActionScheduler_QueueRunner::instance(); for ( $i = 0; $i < 300; $i++ ) { if ( ! $r->run() ) { break; } } ItemRepository::forget( '', 0 ); }
function put( string $relative, string $content ): string { $path = wp_upload_dir()['basedir'] . "/$relative"; wp_mkdir_p( dirname( $path ) ); file_put_contents( $path, $content ); return $path; }
function url( string $relative ): string { return wp_upload_dir()['baseurl'] . "/$relative"; }
function switch_on( string $key, array $kinds = [] ) { Settings::save( [ 'contexts' => [ $key => [ 'enabled' => true, 'visibility' => 'private', 'kinds' => $kinds ] ] ] ); }
function found( string $key, int $id ) { ItemRepository::forget( $key, $id ); return ItemRepository::find_variant( $key, $id ); }
function attach_photo(): int {
	Settings::save( [ 'buckets' => [ 'public' => [ 'name' => 'pub', 'public_url' => 'https://cdn.example.test/pub' ], 'private' => [ 'name' => 'priv' ] ] ] );
	GemOffload\Manager::reset_driver();
	$path = put( '2026/12/photo.jpg', 'jpeg' );
	$id   = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg', 'post_title' => 'photo', 'post_status' => 'inherit' ], $path );
	wp_update_attachment_metadata( $id, [ 'filesize' => 4 ] );
	drain();
	return $id;
}
global $wpdb;

// ── GemBoards ──────────────────────────────────────────────────────────────
$wpdb->query( "CREATE TABLE {$wpdb->prefix}gemboards_task_attachments ( id bigint unsigned AUTO_INCREMENT PRIMARY KEY, task_id bigint, file_url text NOT NULL )" );
$boards = new GemBoards(); $boards->register_context(); switch_on( $boards->key() );
put( '2026/12/card.txt', 'card file' );
$wpdb->insert( $wpdb->prefix . 'gemboards_task_attachments', [ 'task_id' => 5, 'file_url' => url( '2026/12/card.txt' ) ] );
$row = (int) $wpdb->insert_id;
check( 'GemBoards: an unannounced attachment is listed', [ [ 'own', $row ] ] === $boards->missing() );
$boards->pick_up( 20 ); drain();
check( 'GemBoards: stored privately', found( $boards->key(), $row ) && found( $boards->key(), $row )->is_synced() && found( $boards->key(), $row )->is_private() );
$wpdb->delete( $wpdb->prefix . 'gemboards_task_attachments', [ 'task_id' => 5 ] ); // What deleting a card does.
$boards->pick_up( 20 ); drain();
check( 'GemBoards: deleting the card removes the cloud file', ! found( $boards->key(), $row ) );

// ── aBlocks: earlier form entries ──────────────────────────────────────────
$wpdb->query( "CREATE TABLE {$wpdb->prefix}ablocks_form_meta ( meta_id bigint unsigned AUTO_INCREMENT PRIMARY KEY, entry_id bigint, meta_key varchar(255), meta_value text )" );
$forms = new ABlocks(); $forms->register_context(); switch_on( $forms->key() );
$old   = md5( 'old' ) . '.txt'; $media = md5( 'media' ) . '.txt'; $typed = md5( 'typed' ) . '.txt';
$path  = put( "2025/03/$old", 'old entry' );
$lib   = put( "2025/03/$media", 'library file' );
wp_insert_attachment( [ 'post_mime_type' => 'text/plain', 'post_title' => 'lib', 'post_status' => 'inherit' ], $lib ); drain();
put( "2025/03/$typed", 'not really' ); put( 'plain.css', 'css' );
$entry = function ( array $files ) use ( $wpdb ) { $wpdb->insert( $wpdb->prefix . 'ablocks_form_meta', [ 'entry_id' => 1, 'meta_key' => 'upload', 'meta_value' => wp_json_encode( $files ) ] ); };
$file  = function ( string $name, string $address ) { return [ 'type' => 'file', 'name' => $name, 'url' => $address ]; };
$entry( [ $file( $old, "/wp-content/uploads/2025/03/$old" ), $file( $media, "/wp-content/uploads/2025/03/$media" ) ] );
$entry( [ $file( 'plain.css', '/wp-content/uploads/plain.css' ), $file( $typed, "/wp-content/uploads/../$typed" ) ] );
$all = new ReflectionProperty( GemOffload\Integrations\Integrations::class, 'all' ); $all->setAccessible( true ); $all->setValue( null, [ $forms->key() => $forms ] );
$listed = $forms->missing();
check( 'aBlocks: only the entry\'s own upload is listed', 1 === count( $listed ), wp_json_encode( $listed ) );
$forms->start_move(); drain(); drain();
check( 'aBlocks: the earlier file is moved', 'done' === $forms->move_state()['status'] && $listed && found( $forms->key(), $listed[0][1] ) && found( $forms->key(), $listed[0][1] )->local_path === $path && found( $forms->key(), $listed[0][1] )->is_synced() );
check( 'aBlocks: only administrators open it', $forms->may_open( 0, 1 ) && ! $forms->may_open( 0, 0 ) );

// ── GemCRM: contact photos keep the uploads address ────────────────────────
$photo = attach_photo();
$remote = wp_get_attachment_url( $photo );
$during = function ( string $method, string $route ) use ( $photo ) {
	$request = new WP_REST_Request( $method, $route );
	apply_filters( 'rest_request_before_callbacks', null, [], $request );
	$url = wp_get_attachment_url( $photo );
	apply_filters( 'rest_request_after_callbacks', null, [], $request );
	return $url;
};
$local = wp_get_upload_dir()['baseurl'];
check( 'GemCRM: the photo is normally served from the bucket', 0 !== strpos( $remote, $local ), $remote );
check( 'GemCRM: saving a contact sees the uploads address', 0 === strpos( $during( 'POST', '/gemcrm/v1/contacts' ), $local ) );
check( 'GemCRM: reading is unchanged', $remote === $during( 'GET', '/gemcrm/v1/contacts' ) );
check( 'GemCRM: the cloud address returns afterwards', $remote === wp_get_attachment_url( $photo ) );

// ── Moving existing files includes the ones outside the media library ──────
final class Test_Own extends GemOffload\Integrations\Integration {
	public int $looked = 0;
	public function key(): string { return $this->forms; }
	public string $forms = 'test.own';
	public function label(): string { return 'Own'; }
	public function detected(): bool { return true; }
	public function register_context(): void { GemOffload\Contexts::register( 'test.own', [ 'visibility' => 'public' ] ); }
	public function hooks(): void {}
	public function kinds(): array { return []; }
	public function uses( int $attachment_id, bool $all_kinds = false ): array { return []; }
	public function grants( int $attachment_id ): bool { return false; }
	public function all_attachment_ids(): array { return []; }
	public function enabled(): bool { return true; }
	public function reconcile_own_files(): void { ++$this->looked; }
}
$own = new Test_Own(); $own->register_context(); $own->start_move();
check( 'move: the product\'s own folders are looked at too', 1 === $own->looked && 'done' === $own->move_state()['status'] );
