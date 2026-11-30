<?php
// Every job that queues its next step from inside its own run, driven by the real Action Scheduler runner.
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Jobs\CleanupJob;
use GemOffload\Jobs\DownloadBackJob;
use GemOffload\Jobs\MigrateJob;
use GemOffload\Jobs\Queue;

global $wpdb;
$table = ItemRepository::table();
function check( string $name, bool $ok, string $detail ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . "$name: $detail\n"; }
function drain() { $r = ActionScheduler_QueueRunner::instance(); for ( $i = 0; $i < 200; $i++ ) { if ( ! $r->run() ) { break; } } }
function waiting( string $hook, ?array $args = null ): int { $q = [ 'hook' => $hook, 'status' => 'pending', 'group' => Queue::GROUP, 'per_page' => 500 ]; if ( null !== $args ) { $q['args'] = $args; } return count( as_get_scheduled_actions( $q, 'ids' ) ); }
function reset_queue() { as_unschedule_all_actions( '', [], Queue::GROUP ); }
function count_status( string $s ): int { global $wpdb; return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', ItemRepository::table(), $s ) ); }
function make_file( string $name, int $bytes ): int {
	$u = wp_upload_dir(); $path = $u['path'] . "/$name"; $h = fopen( $path, 'wb' ); ftruncate( $h, $bytes ); fclose( $h );
	$id = wp_insert_attachment( [ 'post_mime_type' => 'text/plain', 'post_title' => $name, 'post_status' => 'inherit' ], $path );
	return $id;
}

// 1. Migration of existing media.
remove_all_actions( 'add_attachment' ); remove_all_filters( 'wp_update_attachment_metadata' ); remove_all_filters( 'update_attached_file' );
for ( $i = 0; $i < 130; $i++ ) { make_file( "m$i.txt", 10 + $i ); }
reset_queue(); $wpdb->query( "DELETE FROM $table" );
MigrateJob::start( true ); drain();
$s = MigrateJob::state();
check( 'migration', 'done' === $s['status'] && 130 === (int) $s['processed'], "status {$s['status']}, {$s['processed']} of {$s['total']}" );
check( 'migration uploads', 130 === count_status( Item::SYNCED ), count_status( Item::SYNCED ) . ' of 130 synced' );

// 2. Bring files back (batches of 20).
$wpdb->query( "UPDATE $table SET local_state = 'removed' WHERE id IN (SELECT id FROM (SELECT id FROM $table ORDER BY id LIMIT 45) x)" );
foreach ( $wpdb->get_col( "SELECT local_path FROM $table WHERE local_state = 'removed'" ) as $p ) { unlink( $p ); }
reset_queue(); DownloadBackJob::start(); drain();
$s = DownloadBackJob::state();
check( 'download back', 'done' === $s['status'] && 45 === (int) $s['processed'], "status {$s['status']}, {$s['processed']} of {$s['total']}" );

// 3. Temporary upload error must leave a delayed retry.
reset_queue();
$row = (int) $wpdb->get_var( "SELECT id FROM $table WHERE local_state = 'present' ORDER BY id DESC LIMIT 1" );
ItemRepository::update( $row, [ 'status' => Item::PENDING, 'attempts' => 0 ] );
$boom = function ( $pre, $args, $url ) { return 'PUT' === $args['method'] ? new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) : $pre; };
add_filter( 'pre_http_request', $boom, 10, 3 );
Queue::enqueue( Queue::UPLOAD, [ $row ] ); drain();
remove_filter( 'pre_http_request', $boom, 10 );
$item = ItemRepository::find( $row );
check( 'upload retry', Item::PENDING === $item->status && 1 === waiting( Queue::UPLOAD, [ $row ] ), "item {$item->status}, attempts {$item->attempts}, retries waiting " . waiting( Queue::UPLOAD, [ $row ] ) );
Queue::enqueue( Queue::UPLOAD, [ $row ] );
check( 'no duplicate', 1 === waiting( Queue::UPLOAD, [ $row ] ), waiting( Queue::UPLOAD, [ $row ] ) . ' waiting after asking again' );
ItemRepository::update( $row, [ 'status' => Item::SYNCED ] );

// 4. Large upload split over several runs (each part made slower than the 20 s budget).
reset_queue();
$big = make_file( 'big.bin', 40 * MB_IN_BYTES );
add_filter( 'gemoffload/multipart_threshold', function () { return MB_IN_BYTES; } );
$slow = function ( $response, $args, $url ) { if ( false !== strpos( $url, 'partNumber' ) ) { sleep( 21 ); } return $response; };
add_filter( 'http_response', $slow, 10, 3 );
\GemOffload\Media\MediaHooks::sync_attachment( $big ); drain();
remove_filter( 'http_response', $slow, 10 );
$item = ItemRepository::find_variant( 'attachment', $big );
check( 'large upload', $item && $item->is_synced(), 'status ' . ( $item->status ?? 'none' ) . ', parts ' . count( (array) ( $item->meta['parts'] ?? [] ) ) );

// 5. Deletes: more than one batch of 1000.
reset_queue();
for ( $i = 0; $i < 1100; $i++ ) { $wpdb->insert( $table, [ 'source_type' => 'test', 'source_id' => 1000 + $i, 'variant' => 'original', 'provider' => 'custom', 'bucket' => 'pub', 'object_key' => "del/$i", 'status' => Item::DELETING ] ); }
Queue::enqueue( Queue::DELETE ); drain();
check( 'delete batches', 0 === count_status( Item::DELETING ), count_status( Item::DELETING ) . ' rows left' );

// 6. A failed delete call must leave a retry.
reset_queue();
$wpdb->insert( $table, [ 'source_type' => 'test', 'source_id' => 9999, 'variant' => 'original', 'provider' => 'custom', 'bucket' => 'pub', 'object_key' => 'del/fail', 'status' => Item::DELETING ] );
$boom = function ( $pre, $args, $url ) { return false !== strpos( $url, 'delete' ) ? new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) : $pre; };
add_filter( 'pre_http_request', $boom, 10, 3 );
Queue::enqueue( Queue::DELETE ); drain();
remove_filter( 'pre_http_request', $boom, 10 );
check( 'delete retry', 1 === waiting( Queue::DELETE ), waiting( Queue::DELETE ) . ' waiting' );

// 7. Sites already stalled: work marked unfinished with nothing queued is picked up by the daily cleanup.
reset_queue();
$wpdb->query( "DELETE FROM $table WHERE source_type = 'test'" );
update_option( MigrateJob::OPTION, array_merge( MigrateJob::state(), [ 'status' => 'running', 'cursor' => 0, 'processed' => 0 ] ), false );
ItemRepository::update( $row, [ 'status' => Item::PENDING, 'attempts' => 1 ] );
$gone = (int) $wpdb->get_var( "SELECT id FROM $table WHERE local_state = 'present' AND id < $row ORDER BY id DESC LIMIT 1" );
unlink( ItemRepository::find( $gone )->local_path ); ItemRepository::update( $gone, [ 'local_state' => 'removed' ] );
update_option( DownloadBackJob::OPTION, array_merge( DownloadBackJob::state(), [ 'status' => 'running', 'cursor' => 0 ] ), false );
CleanupJob::run(); drain();
check( 'recover migration', 'done' === MigrateJob::state()['status'], MigrateJob::state()['status'] );
check( 'recover download', 'done' === DownloadBackJob::state()['status'], DownloadBackJob::state()['status'] );
check( 'recover upload', ItemRepository::find( $row )->is_synced(), ItemRepository::find( $row )->status );

// 8. Stopped or paused work stays that way.
reset_queue();
MigrateJob::start( true ); MigrateJob::stop(); CleanupJob::run(); drain();
check( 'stopped stays stopped', 'stopped' === MigrateJob::state()['status'], MigrateJob::state()['status'] );
reset_queue(); ItemRepository::update( $row, [ 'status' => Item::PENDING ] ); Queue::pause( 'manual', 'x' ); CleanupJob::run(); drain();
check( 'paused stays paused', Item::PENDING === ItemRepository::find( $row )->status && Queue::is_paused(), ItemRepository::find( $row )->status );
Queue::resume();

// 9. Claiming stays exclusive.
ItemRepository::update( $row, [ 'status' => Item::PENDING ] );
check( 'claim once', ItemRepository::claim( $row ) && ! ItemRepository::claim( $row ), 'second claim of the same row refused' );
check( 'continue same second', ItemRepository::claim( $row, [ Item::UPLOADING ] ), 'continuation accepted' );
ItemRepository::update( $row, [ 'status' => Item::SYNCED ] );
check( 'continue finished', ! ItemRepository::claim( $row, [ Item::UPLOADING ] ), 'continuation of a finished row refused' );
$obj = ItemRepository::find_variant( 'attachment', $big ); $copy = getenv( 'GO_MOCK' ) . '/' . $obj->bucket . '/' . $obj->object_key;
check( 'large upload content', is_file( $copy ) && md5_file( $copy ) === md5_file( $obj->local_path ), 'bucket copy matches the local file' );
