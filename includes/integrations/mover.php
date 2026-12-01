<?php
namespace GemOffload\Integrations;

use GemOffload\Jobs\Queue;
use GemOffload\Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moves a product's existing files in the background and keeps count, so the
 * product's "Cloud storage" page can show progress.
 */
final class Mover {

	const HOOK  = 'gemoffload/integration_move';
	const BATCH = 50;

	private static function option( string $key ): string {
		return 'gemoffload_move_' . str_replace( '.', '_', $key );
	}

	/**
	 * @return array{status:string,done:int,total:int,files:array}
	 */
	public static function state( string $key ): array {
		$state = get_option( self::option( $key ), [] );
		return wp_parse_args( is_array( $state ) ? $state : [], [
			'status' => 'idle',
			'done'   => 0,
			'total'  => 0,
			'files'  => [],
		] );
	}

	public static function start( Integration $integration ): void {
		if ( ! $integration->enabled() || ! Manager::available() ) {
			return;
		}
		$key = $integration->key();
		// Files kept outside the media library, and server copies still to remove.
		$integration->reconcile_own_files();
		if ( 'running' !== self::state( $key )['status'] ) {
			$files = $integration->missing();
			update_option( self::option( $key ), [
				'status' => $files ? 'running' : 'done',
				'done'   => 0,
				'total'  => count( $files ),
				'files'  => $files,
			], false );
		}
		self::resume( $key );
	}

	/** Queue the next batch of a run that isn't waiting for one. */
	public static function resume( string $key ): void {
		if ( 'running' !== self::state( $key )['status'] ) {
			return;
		}
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, [ $key ], Queue::GROUP ) ) {
			return;
		}
		Queue::enqueue( self::HOOK, [ $key ] );
	}

	public static function run( $key = '' ): void {
		$integration = Integrations::get( (string) $key );
		$state       = self::state( (string) $key );
		// A paused queue or a switched-off product waits; the check every few
		// minutes carries on later.
		if ( ! $integration || 'running' !== $state['status'] || Queue::is_paused() || ! Manager::available() || ! $integration->enabled() ) {
			return;
		}
		foreach ( array_splice( $state['files'], 0, self::BATCH ) as $file ) {
			$integration->move_file( $file );
			++$state['done'];
		}
		if ( ! $state['files'] ) {
			$state['status'] = 'done';
		}
		update_option( self::option( (string) $key ), $state, false );
		if ( 'running' === $state['status'] ) {
			Queue::enqueue( self::HOOK, [ (string) $key ] );
		}
	}
}
