<?php
// Point-of-sale customer documents: kept outside the website folder, so backed up on their own.
use GemOffload\Backups\Backups;
use GemOffload\Backups\BackupException;
use GemOffload\Backups\Catalog;
use GemOffload\Backups\Config;
use GemOffload\Backups\Documents;
use GemOffload\Backups\Job;
use GemOffload\Backups\Restore;
use GemOffload\Backups\Workspace;

global $wpdb;
function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
function refused( callable $do ): string { try { $do(); } catch ( BackupException $e ) { return $e->getMessage(); } return ''; }
function finish_backup(): void { for ( $i = 0; $i < 500 && Job::current(); $i++ ) { Job::step(); } }
function finish_restore(): array { for ( $i = 0; $i < 500; $i++ ) { $s = Restore::step(); if ( ! $s || 'running' !== $s['status'] ) { break; } } return (array) Restore::state(); }
function tree_has( string $dir, string $needle ): bool { if ( ! is_dir( $dir ) ) { return false; } foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) { if ( $f->isFile() && false !== strpos( (string) file_get_contents( $f->getPathname() ), $needle ) ) { return true; } } return false; }
wp_set_current_user( 1 );

// A folder beside the throwaway site, standing in for the one above WordPress.
$private = dirname( untrailingslashit( ABSPATH ) ) . '/pos-private-test';
add_filter( 'storeengine_pos_private_dir', function () use ( $private ) { return $private; } );
Workspace::remove_tree( $private );
wp_mkdir_p( "$private/customers" );
file_put_contents( "$private/customers/aaaa.pdf", 'ID-PAPER-ONE' );
file_put_contents( "$private/customers/bbbb.jpg", 'ID-PAPER-TWO' );
file_put_contents( "$private/customers/neighbour.pdf", 'ANOTHER-SITES-PAPER' );
$table = $wpdb->prefix . Documents::TABLE;

check( 'documents: nothing is claimed without the point of sale tables', ! Documents::names() );
$wpdb->query( "CREATE TABLE `$table` (id INT AUTO_INCREMENT PRIMARY KEY, file_path VARCHAR(190))" );
foreach ( [ 'aaaa.pdf', 'bbbb.jpg', 'missing.pdf', '../customers/aaaa.pdf' ] as $name ) { $wpdb->insert( $table, [ 'file_path' => $name ] ); }
$names = Documents::names(); sort( $names );
check( 'documents: only this site\'s files that exist are listed', [ 'aaaa.pdf', 'bbbb.jpg' ] === $names, implode( ' ', $names ) );

$store = dirname( untrailingslashit( ABSPATH ) ) . '/backup-store-test';
Workspace::remove_tree( $store ); wp_mkdir_p( $store );
$destination = [ 'id' => 'disk', 'type' => 'local', 'label' => 'Disk', 'enabled' => true, 'settings' => [ 'path' => $store ] ];
Config::save( [ 'destinations' => [ $destination ] ] );
$id = Config::enabled_destinations()[0] ?? '';

check( 'documents: not chosen by default', ! in_array( 'documents', Config::get()['components'], true ) );
check( 'documents: can\'t be chosen without encryption', false !== stripos( refused( function () { Config::save( [ 'components' => [ 'database', 'documents' ] ] ); } ), 'encryption' ) );
check( 'documents: nor backed up without it', false !== stripos( refused( function () { Backups::start( [ 'components' => [ 'documents' ] ] ); } ), 'encryption' ) );

Config::save( [ 'encryption' => [ 'enabled' => true, 'passphrase' => bin2hex( random_bytes( 12 ) ) ] ] );
Config::save( [ 'components' => [ 'database', 'documents' ] ] );
Backups::start(); finish_backup();
$entry = null; foreach ( Catalog::all() as $e ) { if ( in_array( 'documents', $e['manifest']['components'], true ) ) { $entry = $e; break; } }
check( 'documents: an encrypted backup holds them', $entry && in_array( 'documents', array_column( $entry['manifest']['files'], 'component' ), true ) );
$index = $entry ? (array) ( Catalog::index( $entry['id'] )['documents'] ?? [] ) : [];
check( 'documents: and nothing of the neighbour\'s', array_keys( $index ) === [ 'aaaa.pdf', 'bbbb.jpg' ] || [ 'bbbb.jpg', 'aaaa.pdf' ] === array_keys( $index ), implode( ' ', array_keys( $index ) ) );
check( 'documents: the stored copy is not readable', ! tree_has( $store, 'ID-PAPER' ) );

unlink( "$private/customers/aaaa.pdf" );
file_put_contents( "$private/customers/bbbb.jpg", 'CHANGED' );
Restore::start( [ 'id' => $entry['id'], 'components' => [ 'documents' ] ] );
$done = finish_restore();
check( 'restore: it completes', 'done' === ( $done['status'] ?? '' ), ( $done['status'] ?? '' ) . ' ' . ( $done['message'] ?? '' ) );
check( 'restore: a lost document comes back', 'ID-PAPER-ONE' === @file_get_contents( "$private/customers/aaaa.pdf" ) );
check( 'restore: a changed one is put back', 'ID-PAPER-TWO' === file_get_contents( "$private/customers/bbbb.jpg" ) );
check( 'restore: other files in the folder stay', 'ANOTHER-SITES-PAPER' === file_get_contents( "$private/customers/neighbour.pdf" ) );
check( 'restore: no copy is left inside the website folder', ! tree_has( Workspace::base() . '/restore', 'ID-PAPER' ) && ! tree_has( Workspace::base() . '/restore', 'CHANGED' ) );

Restore::abort();
add_filter( 'storeengine_pos_private_dir', function () { return '/dev/null/nowhere'; }, 20 );
check( 'restore: refused when the folder can\'t be written', false !== strpos( refused( function () use ( $entry ) { Restore::start( [ 'id' => $entry['id'], 'components' => [ 'documents' ] ] ); } ), 'customer documents' ) );

$wpdb->query( "DROP TABLE `$table`" );
Workspace::remove_tree( $private ); Workspace::remove_tree( $store );
