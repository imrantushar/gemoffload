<?php
// Backup regressions found in the 1.0.0 test report: folders named "cache" inside
// plugin code were left out of the files backup (and removed by a restore), and
// a run of large database rows was read 500 at a time, exhausting PHP's memory.
// Also: a file offloaded to storage that is no longer there is left out and named,
// where it used to stop the whole backup.
use GemOffload\Backups\Backups;
use GemOffload\Backups\Catalog;
use GemOffload\Backups\Config;
use GemOffload\Backups\DbDumper;
use GemOffload\Backups\FileList;
use GemOffload\Backups\Job;
use GemOffload\Backups\Workspace;
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;

global $wpdb;
function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
function listed( string $component ): array {
	$list  = wp_tempnam( 'gemoffload-list' );
	$state = FileList::start( $component );
	for ( $i = 0; $i < 1000 && ! FileList::scan_step( $component, $list, $state, microtime( true ) + 30 ); $i++ ) {}
	$paths = [];
	foreach ( (array) file( $list, FILE_IGNORE_NEW_LINES ) as $line ) { $paths[] = FileList::parse( $line )[0]; }
	unlink( $list );
	return $paths;
}
function put( string $path, string $body = 'x' ): void { wp_mkdir_p( dirname( $path ) ); file_put_contents( $path, $body ); }
wp_set_current_user( 1 );

// ── Files: a folder called cache is code unless it is the site's own cache ──
$plugin = WP_PLUGIN_DIR . '/demo-shop';
$uploads = wp_get_upload_dir()['basedir'];
foreach ( [ 'includes/cache/class-cache.php', 'vendor/psr/cache/CacheItem.php', 'node_modules/dep/index.js', '.git/config', 'logs/debug.log', 'src/keep.php', 'skipme/a.php', 'src/skipme/b.php' ] as $file ) { put( "$plugin/$file" ); }
foreach ( [ 'cache/thumb.jpg', 'gallery/cache/kept.jpg', '2026/photo.jpg' ] as $file ) { put( "$uploads/$file" ); }

$plugins = listed( 'plugins' );
check( 'files: a cache folder in plugin code is backed up', in_array( 'demo-shop/includes/cache/class-cache.php', $plugins, true ) && in_array( 'demo-shop/vendor/psr/cache/CacheItem.php', $plugins, true ), implode( ' ', preg_grep( '#demo-shop#', $plugins ) ) );
check( 'files: node_modules, .git and logs are still left out', ! preg_grep( '#node_modules|/\.git/|debug\.log#', $plugins ) && in_array( 'demo-shop/src/keep.php', $plugins, true ) );
$media = listed( 'uploads' );
check( 'files: the uploads cache is left out, a cache folder deeper in is not', ! in_array( 'cache/thumb.jpg', $media, true ) && in_array( 'gallery/cache/kept.jpg', $media, true ) && in_array( '2026/photo.jpg', $media, true ), implode( ' ', $media ) );

Config::save( [ 'exclude' => [ '/demo-shop/skipme', '*.log' ] ] );
$plugins = listed( 'plugins' );
check( 'files: a leading / matches from the top only', ! in_array( 'demo-shop/skipme/a.php', $plugins, true ) && in_array( 'demo-shop/src/skipme/b.php', $plugins, true ) );

update_site_option( Config::OPTION, [ 'exclude' => [ 'cache', '*.log', 'node_modules' ] ] );
check( 'files: the old "cache" default is dropped from a saved list', [ '*.log', 'node_modules' ] === Config::get()['exclude'], implode( ' ', Config::get()['exclude'] ) );
check( 'files: and is no longer a default', ! in_array( 'cache', Config::defaults()['exclude'], true ) );
delete_site_option( Config::OPTION );

// ── Database: a run of large rows after many small ones ─────────────────────
$table = $wpdb->prefix . 'wide_rows';
$wpdb->query( "DROP TABLE IF EXISTS `$table`" );
$wpdb->query( "CREATE TABLE `$table` (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, v LONGTEXT) ENGINE=InnoDB" );
for ( $b = 0; $b < 20; $b++ ) {
	$rows = [];
	for ( $i = 0; $i < 1000; $i++ ) { $rows[] = $wpdb->prepare( '(%s)', "small $i" ); }
	$wpdb->query( "INSERT INTO `$table` (v) VALUES " . implode( ',', $rows ) );
}
for ( $i = 0; $i < 500; $i++ ) { $wpdb->query( "INSERT INTO `$table` (v) VALUES (REPEAT('b', 307200))" ); }
$wpdb->query( "ANALYZE TABLE `$table`" );
$average = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT AVG_ROW_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
check( 'database: the table looks small on average (500 rows per read in the old code), as in the report', $average > 0 && $average <= 8388, (string) $average );

$file  = wp_tempnam( 'gemoffload-dump' );
$state = DbDumper::start();
$state['tables'] = [ $table ];
$state['views']  = [];
gc_collect_cycles();
if ( function_exists( 'memory_reset_peak_usage' ) ) { memory_reset_peak_usage(); }
$before = memory_get_usage();
for ( $i = 0; $i < 2000 && ! DbDumper::step( $file, $state, microtime( true ) + 30 ); $i++ ) {}
$peak = memory_get_peak_usage() - $before;
check( 'database: every row is written', 20500 === (int) ( $state['counts'][ $table ] ?? 0 ), (string) ( $state['counts'][ $table ] ?? 0 ) );
check( 'database: memory stays small however large the rows are', $peak < 64 * MB_IN_BYTES, size_format( $peak ) . ' above the start' );

$rows = 0;
$gz = gzopen( $file, 'rb' );
while ( ! gzeof( $gz ) ) {
	$line = (string) gzgets( $gz );
	if ( 0 === strpos( $line, 'INSERT INTO `' . $table . '`' ) ) { $rows += substr_count( $line, '),(' ) + 1; }
}
gzclose( $gz );
check( 'database: the file holds them all', 20500 === $rows, (string) $rows );

// A row too big for the memory limit stops the backup with a message. The row
// stays under 4 MB: MySQL 5.7 allows no more than that in one packet by default,
// and REPEAT() gives NULL, not a long string, once its result passes the limit.
$wpdb->query( "TRUNCATE TABLE `$table`" );
$wpdb->query( "INSERT INTO `$table` (v) VALUES (REPEAT('c', 3145728))" );
check( 'database: the oversized row is really in the table', 3145728 === (int) $wpdb->get_var( "SELECT LENGTH(v) FROM `$table`" ) );
$state = DbDumper::start(); $state['tables'] = [ $table ]; $state['views'] = [];
$old = ini_get( 'memory_limit' );
ini_set( 'memory_limit', ( (int) ( memory_get_usage() / MB_IN_BYTES ) + 12 ) . 'M' );
$message = '';
try { for ( $i = 0; $i < 10 && ! DbDumper::step( $file, $state, microtime( true ) + 30 ); $i++ ) {} } catch ( \GemOffload\Backups\BackupException $e ) { $message = $e->getMessage(); }
ini_set( 'memory_limit', $old );
check( 'database: a row too big for PHP memory is named, not a fatal error', false !== strpos( $message, $table ) && false !== stripos( $message, 'memory' ), $message );

$wpdb->query( "DROP TABLE IF EXISTS `$table`" );
unlink( $file );
Workspace::remove_tree( $plugin );
Workspace::remove_tree( "$uploads/cache" );
Workspace::remove_tree( "$uploads/gallery" );
Workspace::remove_tree( "$uploads/2026" );

// ── Cloud files: one gone from storage is left out and named, the rest is kept ──
$store = dirname( untrailingslashit( ABSPATH ) ) . '/backup-store-lost';
Workspace::remove_tree( $store );
wp_mkdir_p( $store );
Config::save( [
	'destinations' => [ [ 'id' => 'disk', 'type' => 'local', 'label' => 'Disk', 'enabled' => true, 'settings' => [ 'path' => $store ] ] ],
	'components'   => [ 'uploads' ],
] );
put( "$uploads/2026/on-server.jpg", 'ON-SERVER' );
put( getenv( 'GO_MOCK' ) . '/priv/lost-test/here.jpg', 'CLOUD-HERE' );
foreach ( [ 'here' => 7001, 'gone' => 7002 ] as $name => $source ) {
	ItemRepository::upsert( [ 'source_type' => 'test', 'source_id' => $source, 'variant' => 'original', 'provider' => 'custom', 'bucket' => 'priv', 'object_key' => "lost-test/$name.jpg", 'local_path' => "$uploads/2026/$name.jpg", 'status' => Item::SYNCED, 'local_state' => 'removed', 'size_bytes' => 10 ] );
}
function run_to_end(): array { for ( $i = 0; $i < 500 && Job::current(); $i++ ) { Job::step(); } return (array) Workspace::read( 'last' ); }
function stored_files( string $store ): string { $all = ''; foreach ( (array) glob( "$store/*uploads*.tar.gz" ) as $part ) { $all .= (string) gzdecode( (string) file_get_contents( $part ) ); } return $all; }

Backups::start();
$last = run_to_end();
$log  = Workspace::read_log( (string) ( $last['id'] ?? '' ) );
check( 'cloud files: a missing object does not stop the backup', in_array( $last['status'] ?? '', [ 'partial', 'ok' ], true ), ( $last['status'] ?? '' ) . ' ' . ( $last['message'] ?? '' ) );
check( 'cloud files: it ends as partial and says how many were left out', 'partial' === ( $last['status'] ?? '' ) && false !== strpos( (string) $last['message'], '1 file' ) && false !== strpos( (string) $last['message'], 'cloud storage' ), (string) ( $last['message'] ?? '' ) );
check( 'cloud files: the log names the missing file', false !== strpos( $log, 'missing from cloud storage: uploads/2026/gone.jpg' ), $log );
$packed = stored_files( $store );
check( 'cloud files: the file on the server and the one fetched from storage are in the backup', false !== strpos( $packed, 'ON-SERVER' ) && false !== strpos( $packed, 'CLOUD-HERE' ) && false !== strpos( $packed, '2026/here.jpg' ) );
check( 'cloud files: the missing one is not', false === strpos( $packed, 'gone.jpg' ) );
$entry = Catalog::get( (string) ( $last['id'] ?? '' ) );
check( 'cloud files: the manifest counts it', 1 === (int) ( $entry['manifest']['stats']['lost'] ?? 0 ), wp_json_encode( $entry['manifest']['stats'] ?? null ) );

// A backup that left files out never stands in for an earlier scheduled one, and never starts an increment.
$entry['manifest']['trigger'] = 'scheduled';
Catalog::put( $entry );
$older = $entry;
$older['id'] = '20200101-000000-aaaaaa';
$older['manifest']['id'] = $older['id'];
$older['manifest']['created'] = time() - DAY_IN_SECONDS;
$older['manifest']['stats']['lost'] = 0;
Catalog::put( $older );
Config::save( [ 'schedule' => [ 'files' => [ 'frequency' => 'daily', 'replace' => true ] ] ] );
$kept = Catalog::apply_retention();
check( 'cloud files: the earlier scheduled backup is kept', null !== Catalog::get( $older['id'] ) && 0 === $kept, "removed $kept" );
check( 'cloud files: and it is not the base of an increment', null === Catalog::incremental_parent( [ 'uploads' ], false ) );
Catalog::forget( $older['id'] );
Catalog::delete( (string) $last['id'] );

// With storage switched off every cloud file would look missing. That must stop the backup, not thin it out.
update_option( 'gemoffload_settings', array_replace( (array) get_option( 'gemoffload_settings' ), [ 'enabled' => false ] ) );
Backups::start();
$last = run_to_end();
check( 'cloud files: storage switched off still stops the backup', 'failed' === ( $last['status'] ?? '' ) && false !== strpos( (string) ( $last['message'] ?? '' ), 'could not be fetched from storage' ), ( $last['status'] ?? '' ) . ' ' . ( $last['message'] ?? '' ) );
update_option( 'gemoffload_settings', array_replace( (array) get_option( 'gemoffload_settings' ), [ 'enabled' => true ] ) );

foreach ( [ 7001, 7002 ] as $source ) { ItemRepository::forget( 'test', $source ); }
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_type = %s', ItemRepository::table(), 'test' ) );
Workspace::remove_tree( $store );
Workspace::remove_tree( "$uploads/2026" );
