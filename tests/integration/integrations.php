<?php
// The parts every product integration shares: conflicts, pickup, moving
// existing files and the "Cloud storage" screen.
use GemOffload\Contexts;
use GemOffload\Integrations\FolderIntegration;
use GemOffload\Integrations\Integration;
use GemOffload\Integrations\IntegrationScreen;
use GemOffload\Integrations\Integrations;
use GemOffload\Integrations\Mover;
use GemOffload\Items\ItemRepository;
use GemOffload\Jobs\Queue;
use GemOffload\Media\MediaHooks;
use GemOffload\Settings;

function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
function drain() { $r = ActionScheduler_QueueRunner::instance(); for ( $i = 0; $i < 300; $i++ ) { if ( ! $r->run() ) { break; } } ItemRepository::forget( '', 0 ); }
function text( string $name ): int {
	$path = wp_upload_dir()['path'] . "/$name";
	file_put_contents( $path, "content of $name" );
	$id = wp_insert_attachment( [ 'post_mime_type' => 'text/plain', 'post_title' => $name, 'post_status' => 'inherit' ], $path );
	wp_update_attachment_metadata( $id, [ 'filesize' => filesize( $path ) ] );
	return $id;
}

final class Test_Media_Product extends Integration {
	public array $ids = [];
	public function key(): string { return 'test.media'; }
	public function label(): string { return 'Media product'; }
	public function detected(): bool { return true; }
	public function menu_slug(): string { return 'test-product'; }
	public function request_marker(): string { return 'test-product'; }
	public function register_context(): void { Contexts::register( $this->key(), [ 'label' => 'Media product', 'visibility' => 'private', 'locked' => [ 'visibility' ], 'kinds' => $this->kinds() ] ); }
	public function hooks(): void {}
	public function kinds(): array { return [ 'lessons' => [ 'label' => 'Lesson files', 'description' => 'Files of lessons.' ] ]; }
	public function uses( int $attachment_id, bool $all_kinds = false ): array { return in_array( $attachment_id, $this->ids, true ) ? [ 'Used' ] : []; }
	public function grants( int $attachment_id ): bool { return false; }
	public function all_attachment_ids(): array { return $this->kind_on( 'lessons' ) ? $this->ids : []; }
}

final class Test_Folder_Product extends FolderIntegration {
	public array $paths = [];
	public function key(): string { return 'test.folder'; }
	public function label(): string { return 'Folder product'; }
	public function detected(): bool { return true; }
	public function menu_slug(): string { return 'test-product'; }
	public function hooks(): void {}
	protected function product(): string { return 'Test'; }
	protected function description(): string { return 'Files in a folder.'; }
	public function may_open( int $source_id, int $user_id ): bool { return false; }
	protected function own_files(): array { return $this->paths; }
}

wp_set_current_user( 1 );
$media  = new Test_Media_Product();
$folder = new Test_Folder_Product();
$media->register_context();
$folder->register_context();
$all = new ReflectionProperty( Integrations::class, 'all' );
$all->setAccessible( true );
$all->setValue( null, [ 'test.media' => $media, 'test.folder' => $folder ] );

// ── The screen's switches ──────────────────────────────────────────────────
$screen = new IntegrationScreen( 'test-product', [ $media, $folder ] );
$screen->save( [ 'test.media:lessons', 'test.folder' ] );
check( 'screen: ticked parts are on', $media->enabled() && $folder->enabled() && Contexts::kind_enabled( 'test.media', 'lessons' ) );
$screen->save( [] );
check( 'screen: unticked parts are off', ! $media->switched_on() && ! $folder->switched_on() );
$screen->save( [ 'test.media:lessons', 'test.folder' ] );

Contexts::register( 'test.mirror', [ 'label' => 'Internal part', 'visibility' => 'private', 'internal' => true ] );
final class Test_Two_Contexts extends Integration {
	public function key(): string { return 'test.media'; }
	public function label(): string { return 'Two'; }
	public function detected(): bool { return true; }
	public function register_context(): void {}
	public function hooks(): void {}
	public function kinds(): array { return [ 'lessons' => [] ]; }
	public function uses( int $attachment_id, bool $all_kinds = false ): array { return []; }
	public function grants( int $attachment_id ): bool { return false; }
	public function all_attachment_ids(): array { return []; }
	public function contexts(): array { return [ 'test.media', 'test.mirror' ]; }
}
$two = new IntegrationScreen( 'test-two', [ new Test_Two_Contexts() ] );
$two->save( [ 'test.media:lessons' ] );
ob_start(); $two->render(); $html = ob_get_clean();
check( 'screen: an internal part is neither shown nor switched', Contexts::enabled( 'test.mirror' ) && false === strpos( $html, 'Internal part' ) );

// ── Another offload plugin owns the media library ──────────────────────────
$id         = text( 'conflict.txt' ); drain();
$media->ids = [ $id ];
$block      = function () { return [ 'Other Offload' ]; };
add_filter( 'gemoffload/conflicts', $block );
check( 'conflict: nothing is missing to move', [] === $media->missing() );
$media->protect( [ $id ] ); MediaHooks::claim( $id, 'test.media' ); drain();
check( 'conflict: media file stays as it is', ! MediaHooks::is_private( $id ) && ! ItemRepository::find_variant( 'attachment', $id )->is_private() );
ob_start(); $screen->render(); $html = ob_get_clean();
check( 'conflict: screen says why', false !== strpos( $html, 'Other Offload' ) );
remove_filter( 'gemoffload/conflicts', $block );

// ── Files no hook announced ────────────────────────────────────────────────
$path          = wp_upload_dir()['path'] . '/late.txt'; file_put_contents( $path, 'late' );
$folder->paths = [ 7 => $path, 8 => $path . '.gone' ];
check( 'pickup: both kinds are listed', [ [ 'attachment', $id ] ] === $media->missing() && [ [ 'own', 7 ] ] === $folder->missing(), wp_json_encode( [ $media->missing(), $folder->missing() ] ) );
$media->ids[] = 999999;
check( 'pickup: a missing record is ignored', 1 === count( $media->missing() ) );
Integrations::pick_up(); drain(); drain();
check( 'pickup: media file is private now', ItemRepository::find_variant( 'attachment', $id )->is_private() );
check( 'pickup: folder file is stored', ItemRepository::find_variant( 'test.folder', 7 ) && ItemRepository::find_variant( 'test.folder', 7 )->is_synced() );
check( 'pickup: nothing left', [] === $media->missing() && [] === $folder->missing() );
check( 'counts: both are counted', 1 === $media->counts()['stored'] && 1 === $folder->counts()['stored'], wp_json_encode( [ $media->counts(), $folder->counts() ] ) );

Integrations::schedule_pickup();
check( 'pickup: scheduled while on', false !== as_next_scheduled_action( Integrations::PICKUP_HOOK, [], Queue::GROUP ) );

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI']    = '/wp-json/test-product/v1/save';
$second        = text( 'second.txt' ); drain();
$media->ids[]  = $second;
Integrations::watch_writes();
check( 'request end: waits for the request to finish', ! MediaHooks::is_private( $second ) );
do_action( 'shutdown' ); drain(); drain();
check( 'request end: new file handled', ItemRepository::find_variant( 'attachment', $second )->is_private() );

$third        = text( 'third.txt' ); drain();
$media->ids[] = $third;
Integrations::watch_writes();
do_action( 'shutdown' ); drain();
check( 'request end: not repeated within half a minute', ! MediaHooks::is_private( $third ) );

// ── Moving existing files, with progress ───────────────────────────────────
$media->ids = [];
for ( $i = 0; $i < 53; $i++ ) { $media->ids[] = text( "old-$i.txt" ); }
drain();
$media->start_move();
$state = $media->move_state();
check( 'move: counts the files', 'running' === $state['status'] && 53 === $state['total'] && 0 === $state['done'], wp_json_encode( [ $state['status'], $state['total'] ] ) );
Mover::run( 'test.media' );
check( 'move: one batch at a time', 50 === $media->move_state()['done'] );
drain(); drain();
$state = $media->move_state();
check( 'move: finishes', 'done' === $state['status'] && 53 === $state['done'] );
check( 'move: files are private', 53 === count( array_filter( $media->ids, function ( $i ) { return ItemRepository::find_variant( 'attachment', $i )->is_private(); } ) ) );
$media->start_move();
check( 'move: nothing to do the second time', 'done' === $media->move_state()['status'] && 0 === $media->move_state()['total'] );
ob_start(); $screen->render(); $html = ob_get_clean();
check( 'screen: shows both products', false !== strpos( $html, 'Media product' ) && false !== strpos( $html, 'Folder product' ) && false !== strpos( $html, 'Move existing files' ) );

// ── The Cloud storage tab in a product's settings ──────────────────────────
$call = function ( string $method, string $route, array $params ) {
	$request = new WP_REST_Request( $method, '/gemoffload/v1/integrations/' . $route );
	foreach ( $params as $name => $value ) { $request->set_param( $name, $value ); }
	return rest_do_request( $request );
};
$response = $call( 'GET', 'files', [ 'product' => 'Media product' ] );
$listed   = $response->get_data()['integrations'] ?? [];
check( 'tab: lists the product\'s files and move progress', 200 === $response->get_status() && 1 === count( $listed ) && 'test.media' === $listed[0]['key'] && $listed[0]['counts']['stored'] >= 53 && 'done' === $listed[0]['move']['status'], wp_json_encode( $listed ) );
check( 'tab: nothing listed for another product', [] === ( $call( 'GET', 'files', [ 'product' => 'Nobody' ] )->get_data()['integrations'] ?? null ) );
$response = $call( 'POST', 'move', [ 'product' => 'Media product', 'key' => 'test.media' ] );
check( 'tab: moving needs a recent backup', 409 === $response->get_status() && 'gemoffload_backup_needed' === ( $response->get_data()['code'] ?? '' ) );
$response = $call( 'POST', 'move', [ 'product' => 'Media product', 'key' => 'test.media', 'acknowledge_backup' => true ] );
check( 'tab: moving starts once they have a backup of their own', 200 === $response->get_status() );
check( 'tab: an unknown product is refused', 404 === $call( 'POST', 'move', [ 'product' => 'Media product', 'key' => 'nope' ] )->get_status() );
wp_set_current_user( 0 );
check( 'tab: visitors are refused', 401 === $call( 'GET', 'files', [ 'product' => 'Media product' ] )->get_status() );
wp_set_current_user( 1 );

ob_start(); $screen->keep_in_menu(); $script = ob_get_clean();
check( 'menu: the link is kept in the sidebar', false !== strpos( $script, 'toplevel_page_test-product' ) && false !== strpos( $script, 'cloud-storage-test-product' ) && false !== strpos( $script, 'MutationObserver' ) );
wp_set_current_user( 0 );
ob_start(); $screen->keep_in_menu();
check( 'menu: nothing for visitors', '' === ob_get_clean() );
wp_set_current_user( 1 );

$screen->save( [] );
Integrations::schedule_pickup();
check( 'pickup: unscheduled when off', false === as_next_scheduled_action( Integrations::PICKUP_HOOK, [], Queue::GROUP ) );
