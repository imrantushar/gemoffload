<?php
// StoreEngine membership plan files, against a stand-in for its access check.
namespace StoreEngine\Addons\Membership {
	class Access {
		public static array $members = []; // plan => user ids
		public static bool $broken   = false;
		public static function user_has_group_access( int $user, int $plan ): bool {
			if ( self::$broken ) { throw new \RuntimeException( 'broken' ); }
			return in_array( $user, self::$members[ $plan ] ?? [], true );
		}
	}
}

namespace {
	use GemOffload\Integrations\Integrations;
	use GemOffload\Integrations\StoreEngine;
	use GemOffload\Items\ItemRepository;
	use GemOffload\Media\MediaHooks;
	use GemOffload\Media\PrivateDelivery;
	use GemOffload\Settings;
	use StoreEngine\Addons\Membership\Access;

	function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
	function drain() { $r = ActionScheduler_QueueRunner::instance(); for ( $i = 0; $i < 300; $i++ ) { if ( ! $r->run() ) { break; } } ItemRepository::forget( '', 0 ); }
	function text( string $name ): int {
		$path = wp_upload_dir()['path'] . "/$name";
		file_put_contents( $path, "content of $name" );
		$id = wp_insert_attachment( [ 'post_mime_type' => 'text/plain', 'post_title' => $name, 'post_status' => 'inherit' ], $path );
		wp_update_attachment_metadata( $id, [ 'filesize' => filesize( $path ) ] );
		return $id;
	}
	function item( int $id ) { ItemRepository::forget( 'attachment', $id ); return ItemRepository::find_variant( 'attachment', $id ); }
	function switch_files( bool $on ) { Settings::save( [ 'contexts' => [ StoreEngine::KEY => [ 'enabled' => true, 'visibility' => 'private', 'kinds' => [ 'membership_files' => $on ] ] ] ] ); Integrations::forget(); }

	$member   = wp_insert_user( [ 'user_login' => 'member', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
	$outsider = wp_insert_user( [ 'user_login' => 'outsider', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
	$store    = new StoreEngine();
	$store->register_context();
	$store->hooks();
	$all = new ReflectionProperty( Integrations::class, 'all' );
	$all->setAccessible( true );
	$all->setValue( null, [ StoreEngine::KEY => $store ] );

	check( 'off until switched on', ! \GemOffload\Contexts::kind_enabled( StoreEngine::KEY, 'membership_files' ) );
	$first  = text( 'plan-one.txt' );
	$second = text( 'plan-two.txt' ); drain();
	$plan   = wp_insert_post( [ 'post_type' => 'post', 'post_title' => 'Gold', 'post_status' => 'publish' ] );
	update_post_meta( $plan, StoreEngine::PLAN_META, [ $first ] ); drain();
	check( 'switched off: the file stays public', ! item( $first )->is_private() );

	switch_files( true );
	check( 'an existing plan file is listed', [ [ 'attachment', $first ] ] === $store->missing() );
	$store->pick_up( 20 ); drain(); drain();
	check( 'an existing plan file is made private', item( $first )->is_private() && item( $first )->is_synced() );
	update_post_meta( $plan, StoreEngine::PLAN_META, [ $first, [ 'id' => $second ] ] ); drain(); drain();
	check( 'saving the plan protects a new file at once', item( $second )->is_private() );
	check( 'the reason names the plan', [ 'Download of membership plan "Gold"' ] === $store->uses( $second ) );
	check( 'the plan page gets a checked link', false !== strpos( wp_get_attachment_url( $second ), 'gemoffload_file=' ), wp_get_attachment_url( $second ) );

	Access::$members = [ $plan => [ $member ] ];
	$can = function ( int $user, int $file ) { wp_set_current_user( $user ); Integrations::forget(); return PrivateDelivery::can_access( item( $file ) ); };
	check( 'a member opens the file', $can( $member, $first ) && $can( $member, $second ) );
	check( 'others do not', ! $can( $outsider, $first ) && ! $can( 0, $first ) );
	Access::$broken = true;
	check( 'a broken check opens nothing', ! $can( $member, $first ) );
	Access::$broken  = false;
	Access::$members = [];
	check( 'an ended membership closes the file', ! $can( $member, $first ) );
	Access::$members = [ $plan => [ $member ] ];
	switch_files( false );
	check( 'switched off later: members still open it', $can( $member, $first ) );
	switch_files( true );
	delete_post_meta( $plan, StoreEngine::PLAN_META ); Integrations::forget();
	check( 'removed from the plan: stays private and closed to members', MediaHooks::is_private( $first ) && ! $can( $member, $first ) );
}
