<?php
// Skipping files, keeping cloud copies on delete, versioned names and a chosen folder.
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Keys;
use GemOffload\Manager;
use GemOffload\Media\MediaHooks;
use GemOffload\Ref;
use GemOffload\Settings;

require_once ABSPATH . 'wp-admin/includes/image.php';
function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
function drain() { $r = ActionScheduler_QueueRunner::instance(); for ( $i = 0; $i < 300; $i++ ) { if ( ! $r->run() ) { break; } } ItemRepository::forget( '', 0 ); }
function items( int $id ): array { ItemRepository::forget( 'attachment', $id ); return ItemRepository::for_source( 'attachment', $id, true ); }
function in_bucket( Item $item ): bool { return is_file( getenv( 'GO_MOCK' ) . "/{$item->bucket}/{$item->object_key}" ); }
function image( string $name, int $shade = 30 ): int {
	$path = wp_upload_dir()['path'] . "/$name";
	$img  = imagecreatetruecolor( 800, 600 );
	imagefilledrectangle( $img, 0, 0, 399, 599, imagecolorallocate( $img, 200, $shade, 30 ) );
	imagepng( $img, $path );
	$id = wp_insert_attachment( [ 'post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit' ], $path );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );
	return $id;
}
function resync( int $id ): void { MediaHooks::sync_attachment( $id ); drain(); }
function keys_of( int $id ): array { $out = array_map( function ( $i ) { return $i->object_key; }, items( $id ) ); ksort( $out ); return $out; }
const VERSIONED = '#/[a-f0-9]{10}/[^/]+$#';
wp_set_current_user( 1 );

// ── Defaults ───────────────────────────────────────────────────────────────
check( 'defaults: deleting mirrors, no versioning, automatic folder', Settings::mirrors_delete() && ! Settings::versions_files() && Settings::path_prefix() === Settings::automatic_path_prefix() );
$legacy = image( 'legacy.png' ); drain();
$legacy_keys = keys_of( $legacy );
check( 'defaults: a name mirrors the uploads folder', 0 === strpos( $legacy_keys['original'], 'wp-content/uploads/' ) && ! preg_match( VERSIONED, $legacy_keys['original'] ), $legacy_keys['original'] );

// ── The skip hook ──────────────────────────────────────────────────────────
$asked = [];
$skip  = function ( $offload, $id, $path ) use ( &$asked ) {
	$asked[ $id ] = $path;
	return false !== strpos( $path, 'skipme' ) ? false : $offload;
};
add_filter( 'gemoffload/should_offload', $skip, 10, 3 );
$left = image( 'skipme.png' ); drain();
$took = image( 'takeme.png' ); drain();
check( 'skip: a refused file is not offloaded', ! items( $left ) );
check( 'skip: its address stays local', false !== strpos( wp_get_attachment_url( $left ), '/wp-content/uploads/' ) && file_exists( get_attached_file( $left ) ) );
check( 'skip: other files are offloaded', (bool) items( $took ) && items( $took )['original']->is_synced() );
check( 'skip: the hook gets the file and its path', isset( $asked[ $left ] ) && substr( $asked[ $left ], -10 ) === 'skipme.png', $asked[ $left ] ?? '' );
add_filter( 'gemoffload/should_offload', '__return_false', 20 );
$before = keys_of( $took ); resync( $took );
check( 'skip: a stored file is not dropped by a later refusal', keys_of( $took ) === $before );
$secret = wp_upload_dir()['path'] . '/skipme-private.txt';
file_put_contents( $secret, 'secret' );
$private = wp_insert_attachment( [ 'post_mime_type' => 'text/plain', 'post_title' => 'private', 'post_status' => 'inherit' ], $secret );
update_post_meta( $private, MediaHooks::PRIVATE_META, 1 );
resync( $private );
check( 'skip: a private file is protected whatever the hook says', (bool) items( $private ) && items( $private )['original']->is_private() );
remove_all_filters( 'gemoffload/should_offload' );
resync( $left );
check( 'skip: without the refusal it is offloaded', (bool) items( $left ) );

// ── Deleting mirrors by default ────────────────────────────────────────────
$gone = image( 'gone.png' ); drain();
$stored = items( $gone );
wp_delete_attachment( $gone, true ); drain();
check( 'delete: the cloud copies go too', ! array_filter( $stored, 'in_bucket' ) );

// ── Keeping cloud copies ───────────────────────────────────────────────────
Settings::save( [ 'media' => [ 'mirror_delete' => false ] ] );
check( 'keep: keeping copies turns versioned names on', ! Settings::mirrors_delete() && Settings::versions_files() );
$kept = image( 'kept.png', 40 ); drain();
$first = items( $kept );
wp_delete_attachment( $kept, true ); drain();
check( 'keep: every cloud copy stays', count( $first ) > 2 && count( array_filter( $first, 'in_bucket' ) ) === count( $first ) );
check( 'keep: nothing is listed for the deleted file', ! items( $kept ) );
$copy = getenv( 'GO_MOCK' ) . "/{$first['original']->bucket}/{$first['original']->object_key}";
$sum  = md5_file( $copy );
$again = image( 'kept.png', 90 ); drain();
$second = items( $again );
check( 'keep: the same name uploaded again gets another cloud name', $second['original']->object_key !== $first['original']->object_key, $second['original']->object_key );
check( 'keep: so the kept copy is not overwritten', md5_file( $copy ) === $sum );
wp_delete_attachment( $legacy, true ); drain();
check( 'keep: files stored before the switch are kept too', is_file( getenv( 'GO_MOCK' ) . '/pub/' . $legacy_keys['original'] ) );
$waiting = image( 'waiting.png' );
wp_delete_attachment( $waiting, true ); drain();
check( 'keep: deleting before the upload leaves nothing behind', ! items( $waiting ) && ! glob( getenv( 'GO_MOCK' ) . '/pub/wp-content/uploads/*/*/*/waiting*' ) );
Settings::save( [ 'media' => [ 'mirror_delete' => true ] ] );

// ── Versioning every upload ────────────────────────────────────────────────
$plain = image( 'plain.png' ); drain();
$plain_keys = keys_of( $plain );
Settings::save( [ 'media' => [ 'version_files' => true ] ] );
resync( $plain );
check( 'version: switching it on renames nothing stored', keys_of( $plain ) === $plain_keys );
$v = image( 'versioned.png' ); drain();
$vi = items( $v );
check( 'version: every size of a new upload is versioned', count( $vi ) > 2 && ! array_filter( $vi, function ( $i ) { return ! preg_match( VERSIONED, $i->object_key ) || ! $i->is_synced(); } ), implode( ' ', keys_of( $v ) ) );
check( 'version: its address carries the version', false !== strpos( wp_get_attachment_url( $v ), $vi['original']->object_key ), wp_get_attachment_url( $v ) );
$v_keys = keys_of( $v );
Settings::save( [ 'media' => [ 'version_files' => false ] ] );
resync( $v );
check( 'version: switching it off renames nothing stored', keys_of( $v ) === $v_keys );

// ── A chosen folder ────────────────────────────────────────────────────────
$cleaned = Settings::clean_prefix( ' /../a//./b-c_d.1/<script>/..' );
check( 'folder: unsafe parts are removed', 'a/b-c_d.1/script' === $cleaned, $cleaned );
$auto_keys = keys_of( $plain );
Settings::save( [ 'custom_path_prefix' => '/site-media/files/' ] );
check( 'folder: the chosen folder is in use', 'site-media/files' === Settings::path_prefix() && 'site-media/files' === Settings::get()['path_prefix'] );
$c = image( 'custom.png' ); drain();
check( 'folder: new uploads go there', 0 === strpos( items( $c )['original']->object_key, 'site-media/files/' ) && in_bucket( items( $c )['original'] ), items( $c )['original']->object_key );
resync( $plain );
check( 'folder: stored files stay where they are', keys_of( $plain ) === $auto_keys );
// A file stored before the folder was recorded with it.
foreach ( items( $plain ) as $i ) {
	$meta = $i->meta; unset( $meta['prefix'] );
	ItemRepository::update( $i->id, [ 'meta' => $meta ] );
}
resync( $plain );
check( 'folder: older files without a recorded folder stay too', keys_of( $plain ) === $auto_keys, implode( ' ', keys_of( $plain ) ) );
Settings::save( [ 'custom_path_prefix' => 'other-folder' ] );
$meta = wp_get_attachment_metadata( $c );
$dir  = dirname( get_attached_file( $c ) );
copy( get_attached_file( $c ), "$dir/custom-extra.png" );
$meta['sizes']['extra'] = [ 'file' => 'custom-extra.png', 'width' => 800, 'height' => 600, 'mime-type' => 'image/png' ];
wp_update_attachment_metadata( $c, $meta ); drain();
check( 'folder: a size added later joins its file', isset( items( $c )['extra'] ) && 0 === strpos( items( $c )['extra']->object_key, 'site-media/files/' ), isset( items( $c )['extra'] ) ? items( $c )['extra']->object_key : 'missing' );
Manager::register_context( 'test.folder', [ 'label' => 'Folder test', 'visibility' => 'public', 'path' => '{prefix}/test/{filename}' ] );
$f = wp_upload_dir()['path'] . '/own.txt'; file_put_contents( $f, 'one' );
Manager::upload( $f, Ref::of( 'test.folder', 1 ) ); drain();
$own = ItemRepository::find_variant( 'test.folder', 1 );
check( 'folder: other plugins\' public files use it', $own && 0 === strpos( $own->object_key, 'other-folder/test/' ), $own ? $own->object_key : 'missing' );
Settings::save( [ 'custom_path_prefix' => 'third' ] );
file_put_contents( $f, 'two!' ); touch( $f, time() + 5 ); clearstatcache();
Manager::upload( $f, Ref::of( 'test.folder', 1 ) ); drain(); drain();
$own = ItemRepository::find_variant( 'test.folder', 1 );
check( 'folder: a changed file keeps its folder under a new name', $own && 0 === strpos( $own->object_key, 'other-folder/test/' ) && (bool) preg_match( VERSIONED, $own->object_key ), $own ? $own->object_key : 'missing' );
Settings::save( [ 'custom_path_prefix' => '' ] );
check( 'folder: empty goes back to automatic', Settings::path_prefix() === Settings::automatic_path_prefix() );
