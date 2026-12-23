<?php
// StoreEngine Pro supplier documents: private, and open to store staff only.
use GemOffload\Integrations\Integrations;
use GemOffload\Integrations\StoreEngine;
use GemOffload\Items\ItemRepository;
use GemOffload\Media\MediaHooks;
use GemOffload\Media\PrivateDelivery;
use GemOffload\Settings;

function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
function drain() { $r = ActionScheduler_QueueRunner::instance(); for ( $i = 0; $i < 300; $i++ ) { if ( ! $r->run() ) { break; } } ItemRepository::forget( '', 0 ); }
function text( string $name ): int {
	$path = wp_upload_dir()['path'] . "/$name";
	file_put_contents( $path, "content of $name" );
	$id = wp_insert_attachment( [ 'post_mime_type' => 'text/plain', 'post_title' => $name, 'post_status' => 'private' ], $path );
	wp_update_attachment_metadata( $id, [ 'filesize' => filesize( $path ) ] );
	return $id;
}
function item( int $id ) { ItemRepository::forget( 'attachment', $id ); return ItemRepository::find_variant( 'attachment', $id ); }
function switch_kind( bool $on ) {
	Settings::save( [ 'contexts' => [ StoreEngine::KEY => [ 'enabled' => true, 'visibility' => 'private', 'kinds' => [ 'supplier_documents' => $on ] ] ] ] );
	Integrations::forget();
}

global $wpdb;
$documents = $wpdb->prefix . 'storeengine_supplier_documents';
$lines     = $wpdb->prefix . 'storeengine_po_shipment_lines';
$wpdb->query( "DROP TABLE IF EXISTS `$documents`, `$lines`" );

$manager  = wp_insert_user( [ 'user_login' => 'shop-manager-x', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
( new WP_User( $manager ) )->add_cap( 'manage_storeengine_shop_manager' );
$supplier = wp_insert_user( [ 'user_login' => 'a-supplier', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
$other    = wp_insert_user( [ 'user_login' => 'other-user', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
$admin    = (int) get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0];

$store = new StoreEngine();
$store->register_context();
$store->hooks();
$all = new ReflectionProperty( Integrations::class, 'all' );
$all->setAccessible( true );
$all->setValue( null, [ StoreEngine::KEY => $store ] );
$cache = new ReflectionProperty( StoreEngine::class, 'supplier_files' );
$cache->setAccessible( true );
$fresh = function () use ( $cache, $store ) { $cache->setValue( $store, null ); Integrations::forget(); };
$can   = function ( int $user, int $file ) use ( $fresh ) { wp_set_current_user( $user ); $fresh(); return PrivateDelivery::can_access( item( $file ) ); };

check( 'off until switched on', ! \GemOffload\Contexts::kind_enabled( StoreEngine::KEY, 'supplier_documents' ) );
switch_kind( true );
check( 'without StoreEngine Pro\'s tables nothing is listed and nothing breaks', [] === $store->missing() );

$wpdb->query( "CREATE TABLE `$documents` ( id BIGINT AUTO_INCREMENT PRIMARY KEY, supplier_id BIGINT, doc_type VARCHAR(40), attachment_id BIGINT NULL )" );
$wpdb->query( "CREATE TABLE `$lines` ( id BIGINT AUTO_INCREMENT PRIMARY KEY, shipment_id BIGINT, cert_attachment_id BIGINT NULL )" );

$licence = text( 'supplier-licence.txt' );
$cert    = text( 'shipment-certificate.txt' );
$unrelated = text( 'unrelated-private-note.txt' );
drain();
switch_kind( false );
$wpdb->insert( $documents, [ 'supplier_id' => 7, 'doc_type' => 'licence', 'attachment_id' => $licence ] );
$wpdb->insert( $lines, [ 'shipment_id' => 3, 'cert_attachment_id' => $cert ] );
$fresh();
check( 'switched off: the files stay as they are', ! item( $licence )->is_private() && ! item( $cert )->is_private() );
check( 'switched off: there is nothing to move', [] === $store->missing() );

switch_kind( true );
$fresh();
$listed = array_map( function ( $row ) { return $row[1]; }, $store->missing() );
sort( $listed );
check( 'switched on: the documents and the shipment certificates are listed', [ min( $licence, $cert ), max( $licence, $cert ) ] === $listed, implode( ',', $listed ) );
check( 'a private note nobody uses is not', ! in_array( $unrelated, $listed, true ) );

$store->pick_up( 20 ); drain(); drain();
check( 'a document is made private', item( $licence )->is_private() && item( $licence )->is_synced() );
check( 'a shipment certificate is made private', item( $cert )->is_private() && item( $cert )->is_synced() );
check( 'other files are left alone', ! item( $unrelated )->is_private() );
check( 'the reason says what the file is', [ 'Supplier document' ] === $store->uses( $licence ) && [] === $store->uses( $unrelated ) );
check( 'the admin screen gets a checked link', false !== strpos( wp_get_attachment_url( $licence ), 'gemoffload_file=' ), wp_get_attachment_url( $licence ) );

check( 'store staff open a document and a certificate', $can( $manager, $licence ) && $can( $manager, $cert ) );
check( 'an administrator does', $can( $admin, $licence ) );
check( 'the supplier\'s own login does not', ! $can( $supplier, $licence ) && ! $can( $supplier, $cert ) );
check( 'another logged-in user does not', ! $can( $other, $licence ) );
check( 'a visitor does not', ! $can( 0, $licence ) && ! $can( 0, $cert ) );

// StoreEngine Pro fires nothing on upload: the REST route that saved it is the signal.
$added = text( 'portal-upload.txt' );
$wpdb->insert( $documents, [ 'supplier_id' => 7, 'doc_type' => 'insurance', 'attachment_id' => $added ] );
$store->after_rest( null, [], new WP_REST_Request( 'GET', '/storeengine/v1/portal/documents' ) );
$store->after_rest( null, [], new WP_REST_Request( 'POST', '/storeengine/v1/products' ) );
drain();
check( 'reading the list, or saving something else, moves nothing', ! item( $added )->is_private() );
$store->after_rest( null, [], new WP_REST_Request( 'POST', '/storeengine/v1/portal/documents/upload' ) );
drain(); drain();
check( 'the shop saving a supplier\'s document protects it at once', item( $added )->is_private() && item( $added )->is_synced() );

$shipped = text( 'shipped-certificate.txt' );
$wpdb->insert( $lines, [ 'shipment_id' => 9, 'cert_attachment_id' => $shipped ] );
$store->after_rest( null, [], new WP_REST_Request( 'POST', '/storeengine/v1/supplier-portal/purchase-orders/12/shipments' ) );
drain(); drain();
check( 'a supplier shipping with a certificate protects it at once', item( $shipped )->is_private() );
$uploaded = text( 'supplier-upload.txt' );
$wpdb->insert( $documents, [ 'supplier_id' => 7, 'doc_type' => 'tax', 'attachment_id' => $uploaded ] );
$store->after_rest( null, [], new WP_REST_Request( 'POST', '/storeengine/v1/supplier-portal/documents' ) );
drain(); drain();
check( 'a supplier uploading in the portal protects it at once', item( $uploaded )->is_private() );

switch_kind( false );
check( 'switched off later: staff still open it, others still do not', $can( $manager, $licence ) && ! $can( $other, $licence ) );
switch_kind( true );

$wpdb->delete( $documents, [ 'attachment_id' => $licence ] );
check( 'a document taken off the list stays private and closes to staff', MediaHooks::is_private( $licence ) && ! $can( $manager, $licence ) );

$wpdb->query( "DROP TABLE IF EXISTS `$documents`, `$lines`" );
