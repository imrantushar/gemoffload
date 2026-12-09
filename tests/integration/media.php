<?php
// Image edits, optimizer copies and the media library controls.
use GemOffload\Admin\MediaActions;
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Jobs\RemoveLocalJob;
use GemOffload\Jobs\Queue;
use GemOffload\Media\Optimizers;
use GemOffload\Settings;

require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/image-edit.php';
function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
function drain() { $r = ActionScheduler_QueueRunner::instance(); for ( $i = 0; $i < 300; $i++ ) { if ( ! $r->run() ) { break; } } ItemRepository::forget( '', 0 ); }
function items( int $id ): array { return ItemRepository::for_source( 'attachment', $id, true ); }
function stored( Item $item ): bool { return is_file( getenv( 'GO_MOCK' ) . "/{$item->bucket}/{$item->object_key}" ); }
function image( string $name ): int {
	$path = wp_upload_dir()['path'] . "/$name";
	$img  = imagecreatetruecolor( 800, 600 ); imagefilledrectangle( $img, 0, 0, 399, 599, imagecolorallocate( $img, 200, 30, 30 ) ); imagepng( $img, $path );
	$id = wp_insert_attachment( [ 'post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit' ], $path );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );
	return $id;
}
wp_set_current_user( 1 );
Settings::save( [ 'media' => [ 'local_files' => 'remove_all' ] ] ); GemOffload\Manager::reset_driver();

// ── Editing and restoring an image whose server copies are gone ────────────
$id = image( 'edit.png' ); drain(); RemoveLocalJob::run( $id );
$before = items( $id );
$keys   = array_map( function ( $i ) { return $i->object_key; }, $before );
check( 'edit: starts fully offloaded', count( $before ) > 2 && ! file_exists( $before['original']->local_path ) );
$_REQUEST = [ 'do' => 'save', 'history' => wp_slash( wp_json_encode( [ [ 'r' => 90 ] ] ) ), 'target' => 'all', 'context' => '' ];
$result   = wp_save_image( $id ); GemOffload\Media\MediaHooks::sync_replaced(); drain(); drain();
check( 'edit: WordPress saved the edit', empty( $result->error ), (string) ( $result->error ?? $result->msg ?? '' ) );
$edited = items( $id );
$all    = array_map( function ( $i ) { return $i->object_key; }, $edited );
check( 'edit: new file uploaded', $edited['original']->object_key !== $keys['original'] && $edited['original']->is_synced() );
check( 'edit: every earlier object is still recorded', ! array_diff( $keys, $all ), implode( ',', array_diff( $keys, $all ) ) );
check( 'edit: every earlier object is still in the bucket', ! array_filter( $edited, function ( $i ) { return $i->is_synced() && ! stored( $i ); } ) );
RemoveLocalJob::run( $id );
wp_restore_image( $id ); wp_cache_flush(); GemOffload\Media\MediaHooks::sync_replaced(); drain(); drain();
$restored = items( $id );
check( 'restore: original is current again', $restored['original']->object_key === $keys['original'] && $restored['original']->is_synced() && stored( $restored['original'] ), $restored['original']->object_key );
check( 'restore: sizes point at stored objects', ! array_filter( $restored, function ( $i ) { return ! $i->is_synced() || ! stored( $i ); } ) );
check( 'restore: edited version is kept too', in_array( $edited['original']->object_key, array_map( function ( $i ) { return $i->object_key; }, $restored ), true ) );

// ── Optimizer copies ───────────────────────────────────────────────────────
$on = true;
add_filter( 'gemoffload/optimizer_active', function () use ( &$on ) { return $on; } );
$id = image( 'photo.png' ); drain();
$original = items( $id )['original'];
RemoveLocalJob::run( $id );
check( 'optimizer: server copy waits', file_exists( $original->local_path ) );
check( 'optimizer: removal is tried again later', (bool) as_next_scheduled_action( Queue::REMOVE_LOCAL, [ $id ], Queue::GROUP ) );
file_put_contents( $original->local_path . '.webp', 'webp bytes' );
$thumb = items( $id )['thumbnail'];
file_put_contents( $thumb->local_path . '.avif', 'avif bytes' );
do_action( 'ewww_image_optimizer_after_optimize_attachment', $id, [] );
Optimizers::sync_finished(); drain();
$now = items( $id );
$w   = $now['original+webp'] ?? null; $a = $now['thumbnail+avif'] ?? null;
check( 'optimizer: WebP stored beside its image', $w && $w->is_synced() && $w->object_key === $original->object_key . '.webp', $w->object_key ?? 'missing' );
check( 'optimizer: AVIF stored beside its size', $a && $a->is_synced() && $a->object_key === $thumb->object_key . '.avif' );
check( 'optimizer: its type is right', $w && 'image/webp' === $w->mime_type );
RemoveLocalJob::run( $id );
check( 'optimizer: removed once finished', ! file_exists( $original->local_path ) && ! file_exists( $original->local_path . '.webp' ) );
GemOffload\Media\MediaHooks::sync_attachment( $id ); drain();
check( 'optimizer: removed copies are not deleted from the bucket', isset( items( $id )['original+webp'] ) && stored( items( $id )['original+webp'] ) );
wp_delete_attachment( $id, true ); drain();
check( 'optimizer: deleting the image deletes its copies', ! stored( $w ) && ! stored( $a ) );

Settings::save( [ 'media' => [ 'local_files' => 'keep' ] ] );
$other = image( 'twin.webp.png' ); drain();
check( 'optimizer: another upload is never taken as a copy', ! array_filter( array_keys( items( $other ) ), function ( $v ) { return false !== strpos( $v, '+' ); } ) );
$meta = wp_get_attachment_metadata( $other ); $path = items( $other )['original']->local_path;
file_put_contents( dirname( $path ) . '/twin-modern.webp', 'modern' );
$meta['sources'] = [ 'image/webp' => [ 'file' => 'twin-modern.webp', 'filesize' => 6 ] ];
wp_update_attachment_metadata( $other, $meta ); drain();
check( 'optimizer: Modern Image Formats files stored', isset( items( $other )['original+webp'] ) && items( $other )['original+webp']->is_synced() );
$on = false;

// ── Media library controls ─────────────────────────────────────────────────
remove_all_filters( 'wp_generate_attachment_metadata' ); remove_all_filters( 'wp_update_attachment_metadata' );
$late = image( 'late.png' );
\GemOffload\Media\MediaHooks::init();
MediaActions::init(); // Loaded only on admin screens.
check( 'controls: not offloaded to begin with', ! items( $late ) );
$actions = MediaActions::row_actions( [], get_post( $late ) );
check( 'controls: row offers Offload now', false !== strpos( $actions['gemoffload'] ?? '', 'Offload now' ) );
check( 'controls: offload queues it', MediaActions::offload( $late ) ); drain();
check( 'controls: it uploads', items( $late )['original']->is_synced() );
check( 'controls: no button once stored', ! isset( MediaActions::row_actions( [], get_post( $late ) )['gemoffload'] ) );
$item = items( $late )['original'];
ItemRepository::update( $item->id, [ 'status' => Item::FAILED, 'attempts' => 5, 'last_error' => '=HYPERLINK("x")' ] );
check( 'controls: row offers Retry', false !== strpos( MediaActions::row_actions( [], get_post( $late ) )['gemoffload'] ?? '', 'Retry upload' ) );
function filtered( string $status ): array { global $wp_the_query; $_GET['gemoffload_status'] = $status; set_current_screen( 'upload' ); $q = new WP_Query(); $wp_the_query = $q; $q->query( [ 'post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => 100, 'fields' => 'ids' ] ); unset( $_GET['gemoffload_status'] ); return array_map( 'intval', $q->posts ); }
$new = wp_insert_attachment( [ 'post_mime_type' => 'text/plain', 'post_title' => 'loose', 'post_status' => 'inherit' ] );
check( 'controls: failed filter', [ $late ] === filtered( 'failed' ), implode( ',', filtered( 'failed' ) ) );
check( 'controls: not offloaded filter', in_array( $new, filtered( 'local' ), true ) && ! in_array( $late, filtered( 'local' ), true ) );
check( 'controls: in the cloud filter', in_array( $other, filtered( 'synced' ), true ) && ! in_array( $late, filtered( 'synced' ), true ) );
$csv = wp_tempnam( 'csv' ); MediaActions::write_csv( $csv ); $text = file_get_contents( $csv );
check( 'export: lists the failed file', false !== strpos( $text, 'late.png' ) && false !== strpos( $text, 'attachment' ) );
check( 'export: formulas are defused', false !== strpos( $text, "'=HYPERLINK" ) );
MediaActions::offload( $late ); drain();
check( 'controls: retry succeeds', items( $late )['original']->is_synced() );

// ── ZenCommunity addresses in REST responses ───────────────────────────────
$rest = new GemOffload\Integrations\ZenCommunityRest(
	function ( $path ) { return 'http://cdn.test' . $path; },
	function ( $url ) { return str_replace( 'http://cdn.test', '', $url ); }
);
$p       = '/wp-content/uploads/zencommunity_uploads/a.jpg';
$request = new WP_REST_Request( 'GET', '/zencommunity/v1/feeds' );
$data    = $rest->outgoing( new WP_REST_Response( [ 'path' => $p, 'meta' => (object) [ 'list' => [ [ 'path' => $p ] ] ], 'avatar_url' => $p, 'avatar' => $p, 'site_logo' => [ 'path' => $p ], 'text' => "see $p here" ] ), null, $request )->get_data();
check( 'community: files get the cloud address', 'http://cdn.test' . $p === $data['path'] && 'http://cdn.test' . $p === $data['meta']->list[0]['path'] );
check( 'community: hand-joined fields stay as stored', $p === $data['avatar_url'] && $p === $data['avatar'] && $p === $data['site_logo']['path'] );
check( 'community: text is left alone', "see $p here" === $data['text'] );
$other = $rest->outgoing( new WP_REST_Response( [ 'path' => $p ] ), null, new WP_REST_Request( 'GET', '/wp/v2/posts' ) )->get_data();
check( 'community: other routes are untouched', $p === $other['path'] );
$post = new WP_REST_Request( 'POST', '/zencommunity/v1/feeds' ); $post->set_param( 'cover', 'http://cdn.test' . $p );
$rest->incoming( null, [], $post );
check( 'community: an address sent back becomes a path', $p === $post->get_param( 'cover' ) );
