<?php
// The platform rules every product integration depends on.
use GemOffload\Contexts;
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Items\LocalCopy;
use GemOffload\Jobs\DownloadBackJob;
use GemOffload\Jobs\Queue;
use GemOffload\Jobs\RemoveLocalJob;
use GemOffload\Jobs\UploadJob;
use GemOffload\Manager;
use GemOffload\Media\MediaHooks;
use GemOffload\Media\PrivateDelivery;
use GemOffload\Ref;
use GemOffload\Security\BucketCheck;
use GemOffload\Settings;

global $wpdb;
function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
function drain() { $r = ActionScheduler_QueueRunner::instance(); for ( $i = 0; $i < 200; $i++ ) { if ( ! $r->run() ) { break; } } ItemRepository::forget( '', 0 ); }
function reset_queue() { as_unschedule_all_actions( '', [], Queue::GROUP ); }
function stored( string $bucket, string $key ): string { return getenv( 'GO_MOCK' ) . "/$bucket/$key"; }
function buckets( string $public, string $private ) { Settings::save( [ 'buckets' => [ 'public' => [ 'name' => $public ], 'private' => [ 'name' => $private ] ] ] ); Manager::reset_driver(); reset_queue(); }
function in_bucket( string $bucket ): array { $out = []; $base = getenv( 'GO_MOCK' ) . "/$bucket/"; if ( is_dir( $base ) ) { foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) ) as $f ) { $out[] = substr( $f->getPathname(), strlen( $base ) ); } } return $out; }
function item( int $id ) { global $wpdb; $wpdb->flush(); ItemRepository::forget( 'attachment', $id ); return ItemRepository::find_variant( 'attachment', $id ); }
function doc( int $id, string $context = 'sample.documents' ) { ItemRepository::forget( $context, $id ); return ItemRepository::find_variant( $context, $id ); }
function make_file( string $name, string $content ): string { $path = wp_upload_dir()['path'] . "/$name"; file_put_contents( $path, $content ); return $path; }
function attach( string $path ): int { $id = wp_insert_attachment( [ 'post_mime_type' => 'text/plain', 'post_title' => basename( $path ), 'post_status' => 'inherit' ], $path ); wp_update_attachment_metadata( $id, [ 'filesize' => filesize( $path ) ] ); return $id; }
function rewrite( string $path, string $content ) { file_put_contents( $path, $content ); touch( $path, time() + 5 ); clearstatcache(); }

// ── P0.2: no private file without a private bucket ─────────────────────────
foreach ( [ 'none' => '', 'same as public' => 'pub' ] as $label => $private ) {
	buckets( 'pub', $private );
	$path = make_file( 'p2-' . md5( $label ) . '.txt', "secret $label" );
	$id   = attach( $path ); drain();
	$before = item( $id )->object_key;
	check( "P0.2 manual Private refused ($label)", false === MediaHooks::set_private( $id, true ) && ! MediaHooks::is_private( $id ) );
	MediaHooks::claim( $id, 'x' );
	check( "P0.2 claim ignored ($label)", ! MediaHooks::is_private( $id ) && item( $id )->object_key === $before );
	$r = Manager::upload( $path, Ref::of( 'sample.documents', 1 ) );
	check( "P0.2 private upload refused ($label)", is_wp_error( $r ) && 'gemoffload_no_private_bucket' === $r->get_error_code() );
	check( "P0.2 bucket_for private is empty ($label)", '' === Settings::bucket_for( 'private' ) );
}
buckets( 'pub', 'priv' );
$path = make_file( 'p2-queued.txt', 'queued secret' );
sample_save_document( 2, $path, 1 );
buckets( 'pub', '' );
UploadJob::run( doc( 2 )->id );
check( 'P0.2 waiting private upload does not go elsewhere', ! doc( 2 )->is_synced() && ! preg_grep( '/p2-queued/', in_bucket( 'pub' ) ), doc( 2 )->status );
$request = new WP_REST_Request( 'POST' ); $request['id'] = attach( make_file( 'p2-rest.txt', 'r' ) ); $request->set_param( 'private', true );
wp_set_current_user( 1 );
$r = \GemOffload\Api\RestController::attachment_save( $request );
check( 'P0.2 REST explains the refusal', is_wp_error( $r ) && 409 === $r->get_error_data()['status'] );
wp_set_current_user( 0 );

// ── P0.3: a public "private" bucket is not used ────────────────────────────
buckets( 'pub', 'open' );
check( 'P0.3 public bucket detected', BucketCheck::exposed() && ! Settings::has_private_bucket() );
check( 'P0.3 upload refused', is_wp_error( Manager::upload( $path, Ref::of( 'sample.documents', 3 ) ) ) );
check( 'P0.3 probe removed', ! preg_grep( '/gemoffload-probe/', in_bucket( 'open' ) ) );
$test = new WP_REST_Request( 'POST' ); $test->set_header( 'content-type', 'application/json' ); $test->set_body( wp_json_encode( [ 'settings' => Settings::get() ] ) );
$data = \GemOffload\Api\RestController::test_connection( $test )->get_data();
$last = end( $data['results'] );
check( 'P0.3 connection test fails', false === $data['ok'] && 'PublicBucket' === ( $last['report']['error']['code'] ?? '' ) );
buckets( 'pub', 'priv' );
check( 'P0.3 private bucket passes', BucketCheck::SECURE === BucketCheck::result()['state'] && Settings::has_private_bucket() );

// ── P0.4: changed files get a new object ───────────────────────────────────
$path = make_file( 'p4.txt', 'version one' );
$id   = attach( $path ); drain();
$old  = item( $id );
check( 'P0.4 first upload', $old->is_synced() );
rewrite( $path, 'version two' ); // Same size on purpose.
wp_update_attachment_metadata( $id, [ 'filesize' => filesize( $path ), 'optimised' => true ] ); drain(); drain();
$new = item( $id );
check( 'P0.4 media: new key', $new->object_key !== $old->object_key && basename( $new->object_key ) === 'p4.txt', $new->object_key );
check( 'P0.4 media: new content served', 'version two' === @file_get_contents( stored( 'pub', $new->object_key ) ) );
check( 'P0.4 media: old object deleted', ! is_file( stored( 'pub', $old->object_key ) ) );
$key = $new->object_key;
wp_update_attachment_metadata( $id, [ 'filesize' => filesize( $path ), 'again' => true ] ); drain();
check( 'P0.4 unchanged file keeps its key', item( $id )->object_key === $key );
touch( $path, time() + 60 ); clearstatcache(); MediaHooks::sync_attachment( $id ); drain();
check( 'P0.4 touched but identical keeps its key', item( $id )->object_key === $key );
$meta = item( $id )->meta; unset( $meta['source'], $meta['revision'] ); ItemRepository::update( item( $id )->id, [ 'meta' => $meta ] );
rewrite( $path, 'version 3!!' ); MediaHooks::sync_attachment( $id ); drain(); drain();
check( 'P0.4 older uploads are compared too', 'version 3!!' === @file_get_contents( stored( 'pub', item( $id )->object_key ) ) );

Contexts::register( 'test.public', [ 'visibility' => 'public', 'path' => 'files/{id}/{filename}' ] );
$f = make_file( 'p4-own.txt', 'aaaa' );
Manager::upload( $f, Ref::of( 'test.public', 4 ) ); drain();
$a = doc( 4, 'test.public' );
rewrite( $f, 'bbbb' ); Manager::upload( $f, Ref::of( 'test.public', 4 ) ); drain(); drain();
$b = doc( 4, 'test.public' );
check( 'P0.4 product file: new key without {uuid}', $a->object_key !== $b->object_key && 'bbbb' === file_get_contents( stored( 'pub', $b->object_key ) ) && ! is_file( stored( 'pub', $a->object_key ) ), "{$a->object_key} -> {$b->object_key}" );
Manager::upload( $f, Ref::of( 'test.public', 4 ) ); drain();
check( 'P0.4 product file: same content is a no-op', doc( 4, 'test.public' )->object_key === $b->object_key );

// ── P0.5 and P0.6: local copies ────────────────────────────────────────────
Settings::save( [ 'media' => [ 'local_files' => 'remove_all' ] ] ); reset_queue();
$path = make_file( 'p5.txt', 'original bytes' );
$id   = attach( $path ); drain();
RemoveLocalJob::run( $id );
check( 'P0.5 local copy removed after upload', ! file_exists( $path ) && 'removed' === item( $id )->local_state );
DownloadBackJob::restore( item( $id ), true );
rewrite( $path, 'edited after restore' );
reset_queue(); RemoveLocalJob::run( $id );
check( 'P0.5 changed file is not deleted', file_exists( $path ) );
drain(); drain();
check( 'P0.5 changed file uploaded first', 'edited after restore' === @file_get_contents( stored( 'pub', item( $id )->object_key ) ) );
RemoveLocalJob::run( $id );
check( 'P0.5 then removed', ! file_exists( $path ) );

check( 'P0.6 test runs as a front-end request', ! is_admin() && ! wp_doing_cron() );
$copy = Manager::local_copy( Ref::attachment( $id ) );
check( 'P0.6 public file comes back', ! is_wp_error( $copy ) && 'edited after restore' === file_get_contents( $copy ) );

MediaHooks::set_private( $id, true ); drain(); drain();
RemoveLocalJob::run( $id );
$copy    = Manager::local_copy( Ref::attachment( $id ) );
$uploads = wp_normalize_path( wp_upload_dir()['basedir'] );
check( 'P0.6 private copy readable', ! is_wp_error( $copy ) && 'edited after restore' === file_get_contents( $copy ) );
check( 'P0.6 private copy stays out of uploads', ! is_wp_error( $copy ) && 0 !== strpos( wp_normalize_path( $copy ), $uploads ) && ! file_exists( $path ) );
LocalCopy::purge( -1 );
check( 'P0.6 temporary copies are purged', ! is_wp_error( $copy ) && ! file_exists( $copy ) );
Settings::save( [ 'media' => [ 'local_files' => 'keep' ] ] ); reset_queue();

// ── P0.7: private product files ────────────────────────────────────────────
Contexts::register( 'test.keep', [ 'visibility' => 'private' ] );
$secret = make_file( 'p7.txt', 'product secret' );
$kept   = make_file( 'p7-keep.txt', 'kept secret' );
sample_save_document( 7, $secret, 5 );
Manager::upload( $kept, Ref::of( 'test.keep', 7 ) );
drain();
check( 'P0.7 removal is queued', (bool) as_next_scheduled_action( Queue::REMOVE_ITEM, [ doc( 7 )->id ], Queue::GROUP ) );
RemoveLocalJob::run_item( doc( 7 )->id );
RemoveLocalJob::run_item( doc( 7, 'test.keep' )->id );
check( 'P0.7 private server copy removed', ! file_exists( $secret ) && 'removed' === doc( 7 )->local_state && is_file( stored( 'priv', doc( 7 )->object_key ) ) );
check( 'P0.7 other contexts keep theirs', file_exists( $kept ) );
$again = Manager::upload( $secret, Ref::of( 'sample.documents', 7 ) );
check( 'P0.7 saving again is harmless', ! is_wp_error( $again ) && $again->object_key === doc( 7 )->object_key );
DownloadBackJob::start(); drain();
check( 'P0.7 download back restores it', 'product secret' === @file_get_contents( $secret ) && 'present' === doc( 7 )->local_state );

$outside = trailingslashit( get_temp_dir() ) . 'gemoffload-outside-' . wp_rand() . '.txt';
file_put_contents( $outside, 'outside uploads' );
sample_save_document( 8, $outside, 5 ); drain();
RemoveLocalJob::run_item( doc( 8 )->id );
check( 'P0.7 never deletes outside uploads', file_exists( $outside ) );
unlink( $outside );

$f = make_file( 'p7-changed.txt', 'before' );
sample_save_document( 9, $f, 5 ); drain();
rewrite( $f, 'after!' ); RemoveLocalJob::run_item( doc( 9 )->id );
check( 'P0.7 changed file is kept and re-uploaded', file_exists( $f ) ); drain(); drain();
check( 'P0.7 new content stored', 'after!' === @file_get_contents( stored( 'priv', doc( 9 )->object_key ) ) );

$f = make_file( 'p7-off.txt', 'off' );
sample_save_document( 10, $f, 5 ); drain();
Settings::save( [ 'contexts' => [ 'sample.documents' => [ 'enabled' => false ] ] ] );
RemoveLocalJob::run_item( doc( 10 )->id );
check( 'P0.7 switched off keeps the file', file_exists( $f ) && doc( 10 )->is_private() );
Settings::save( [ 'contexts' => [ 'sample.documents' => [ 'enabled' => true ] ] ] ); reset_queue();

// ── P0.8: public API ───────────────────────────────────────────────────────
$owner = wp_create_user( 'owner', wp_generate_password(), 'owner@example.com' );
$other = wp_create_user( 'other', wp_generate_password(), 'other@example.com' );
update_option( 'sample_owner_7', $owner, false );
$item = doc( 7 );
foreach ( [ 'owner' => [ $owner, true ], 'another user' => [ $other, false ], 'a visitor' => [ 0, false ] ] as $who => $case ) {
	wp_set_current_user( $case[0] );
	check( "P0.8 private link for $who", PrivateDelivery::can_access( $item ) === $case[1] );
}
Contexts::register( 'test.broken', [ 'visibility' => 'private', 'can_access' => function () { throw new RuntimeException( 'x' ); } ] );
$broken = clone $item; $broken->source_type = 'test.broken';
check( 'P0.8 a broken check refuses', false === PrivateDelivery::can_access( $broken ) );
$none = clone $item; $none->source_type = 'test.keep';
check( 'P0.8 no check refuses', false === PrivateDelivery::can_access( $none ) );
check( 'P0.8 find_by_path', Manager::find_by_path( $secret )->id === $item->id && null === Manager::find_by_path( '/nowhere' ) );
check( 'P0.8 url_for_path is the checked link', false !== strpos( (string) Manager::url_for_path( $secret ), '?gemoffload_file=' . $item->id ) );
check( 'P0.8 access_url', Manager::access_url( Ref::of( 'sample.documents', 7 ) ) === PrivateDelivery::url( $item ) );
$list = Manager::items( [ 'context' => 'sample.documents', 'per_page' => 2 ] );
check( 'P0.8 item listing', 2 === count( $list['items'] ) && $list['total'] >= 4, $list['total'] . ' items' );
sample_delete_document( 7 ); drain();
check( 'P0.8 delete', 'none' === Manager::status( Ref::of( 'sample.documents', 7 ) ) && ! is_file( stored( 'priv', $item->object_key ) ) );

// ── P0.10: what the Plugins screen is built from ───────────────────────────
Contexts::register( 'test.optin', [ 'source' => 'Opt', 'opt_in' => true ] );
check( 'P0.10 opt-in starts off', false === Contexts::enabled( 'test.optin' ) );
Settings::save( [ 'contexts' => [ 'test.optin' => [ 'enabled' => true ] ] ] );
check( 'P0.10 opt-in can be switched on', Contexts::enabled( 'test.optin' ) );
$all = array_column( Contexts::all(), null, 'key' );
check( 'P0.10 grouped by product', 'Sample plugin' === $all['sample.documents']['product'] && 'Opt' === $all['test.optin']['product'] && 'GemOffload' === $all['media']['product'] );
check( 'P0.10 screen data has no code in it', ! array_key_exists( 'can_access', $all['sample.documents'] ) && false !== wp_json_encode( $all ) );

// ── Old addresses: server copies of product files ──────────────────────────
Contexts::register( 'test.address', [ 'visibility' => 'private', 'remove_local' => true, 'keep_address' => true ] );
$works = false;
add_filter( 'gemoffload/old_address_works', function () use ( &$works ) { return $works; } );
delete_option( \GemOffload\Media\OldAddress::OPTION );
$f = make_file( 'address.txt', 'linked' );
Manager::upload( $f, Ref::of( 'test.address', 1 ) ); drain();
RemoveLocalJob::run_item( doc( 1, 'test.address' )->id );
check( 'Old address: copy kept when the server would not answer', file_exists( $f ) );
check( 'Old address: the failure is reported', in_array( 'txt', \GemOffload\Media\OldAddress::failing(), true ) );
$works = true; delete_option( \GemOffload\Media\OldAddress::OPTION );
RemoveLocalJob::run_item( doc( 1, 'test.address' )->id );
check( 'Old address: copy removed once it works', ! file_exists( $f ) );
DownloadBackJob::start(); drain();
RemoveLocalJob::run_item( doc( 1, 'test.address' )->id );
check( 'Old address: a restored file is left in place', file_exists( $f ) && ! empty( doc( 1, 'test.address' )->meta['kept_local'] ) );
