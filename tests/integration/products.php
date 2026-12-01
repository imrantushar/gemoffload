<?php
// Product folders and records, against stand-in tables.
use GemOffload\Contexts;
use GemOffload\Integrations\GemBoards;
use GemOffload\Items\ItemRepository;
use GemOffload\Settings;

function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
function drain() { $r = ActionScheduler_QueueRunner::instance(); for ( $i = 0; $i < 300; $i++ ) { if ( ! $r->run() ) { break; } } ItemRepository::forget( '', 0 ); }
function put( string $relative, string $content ): string { $path = wp_upload_dir()['basedir'] . "/$relative"; wp_mkdir_p( dirname( $path ) ); file_put_contents( $path, $content ); return $path; }
function url( string $relative ): string { return wp_upload_dir()['baseurl'] . "/$relative"; }
function switch_on( string $key, array $kinds = [] ) { Settings::save( [ 'contexts' => [ $key => [ 'enabled' => true, 'visibility' => 'private', 'kinds' => $kinds ] ] ] ); }
function found( string $key, int $id ) { ItemRepository::forget( $key, $id ); return ItemRepository::find_variant( $key, $id ); }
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
