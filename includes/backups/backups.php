<?php
namespace GemOffload\Backups;

use GemOffload\Jobs\Queue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The backup feature's entry point: permissions, schedules and the queue.
 */
final class Backups {

	const CHECK_HOOK = 'gemoffload/backup_check';

	public static function init(): void {
		Exposure::init();
		add_action( self::CHECK_HOOK, [ self::class, 'tick' ] );
		add_action( 'action_scheduler_init', [ self::class, 'schedule_check' ] );
		add_filter( 'upgrader_pre_install', [ self::class, 'before_update' ], 5, 2 );
		add_action( 'admin_post_gemoffload_backup_download', [ Download::class, 'handle' ] );
	}

	/**
	 * Who may see, make and restore backups. They hold the whole database, so
	 * on a network only a super admin may.
	 */
	public static function can(): bool {
		return current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' );
	}

	public static function schedule_check(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && is_main_site() && ! as_has_scheduled_action( self::CHECK_HOOK, [], Queue::GROUP ) ) {
			as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS, self::CHECK_HOOK, [], Queue::GROUP );
		}
	}

	/** The plugin that already backs up this site, or ''. */
	public static function handled_by(): string {
		/**
		 * Filters which plugin owns scheduled backups. A backup plugin returns
		 * its name, and scheduled backups here pause.
		 *
		 * @param string $owner Plugin name, or '' when backups run here.
		 */
		return (string) apply_filters( 'gemoffload/backups/handled_by', '' );
	}

	/** Why a backup can't run, or ''. */
	public static function blocker(): string {
		if ( is_multisite() && ! is_main_site() ) {
			return __( 'Network backups are managed from the main site.', 'gemoffload' );
		}
		if ( ! function_exists( 'gzopen' ) ) {
			return __( 'This server\'s PHP has no zlib extension, which backups need.', 'gemoffload' );
		}
		if ( Restore::running() ) {
			return __( 'A restore is running.', 'gemoffload' );
		}
		return '';
	}

	/**
	 * @param array $args components, destinations, incremental, trigger.
	 * @throws BackupException
	 */
	public static function start( array $args = [] ): array {
		$blocker = self::blocker();
		if ( '' !== $blocker ) {
			throw new BackupException( $blocker );
		}
		$state = Workspace::locked( 'start', function () use ( $args ) {
			if ( Job::current() ) {
				throw new BackupException( __( 'A backup is already running.', 'gemoffload' ) );
			}
			$config = Config::get();
			return Job::create( [
				'components'   => $args['components'] ?? $config['components'],
				'destinations' => isset( $args['destinations'] ) && $args['destinations'] ? array_values( array_intersect( $args['destinations'], array_keys( $config['destinations'] ) ) ) : Config::enabled_destinations(),
				'incremental'  => ! empty( $args['incremental'] ),
				'trigger'      => $args['trigger'] ?? 'manual',
			] );
		} );
		if ( ! $state ) {
			throw new BackupException( __( 'A backup is starting.', 'gemoffload' ) );
		}
		self::queue();
		return $state;
	}

	/**
	 * Queue the next slice. Only a waiting action counts as "already queued":
	 * this is called while the current one is still running.
	 */
	public static function queue(): void {
		Queue::enqueue( Queue::BACKUP );
	}

	public static function run_slice(): void {
		if ( ! Restore::running() && Job::step() ) {
			self::queue();
		}
	}

	/** Every few minutes: resume a stalled job, or start one that is due. */
	public static function tick(): void {
		if ( '' !== self::blocker() ) {
			return;
		}
		if ( Job::current() ) {
			self::queue();
			return;
		}
		if ( '' !== self::handled_by() ) {
			return;
		}
		$due = Scheduler::due();
		if ( ! $due ) {
			return;
		}
		// Marked first: a schedule that can't start waits for its next turn.
		Scheduler::ran( $due['kinds'] );
		try {
			self::start( [
				'components'  => $due['components'],
				'incremental' => $due['incremental'],
				'trigger'     => 'scheduled',
			] );
		} catch ( BackupException $e ) {
			Workspace::write( 'last', [
				'id'          => '',
				'status'      => 'failed',
				'message'     => $e->getMessage(),
				'trigger'     => 'scheduled',
				'finished_at' => time(),
			] );
			if ( Config::get()['notify']['on_failure'] ) {
				Notifier::send( __( 'Backup FAILED to start', 'gemoffload' ), $e->getMessage(), 'failed' );
			}
		}
	}

	/**
	 * Optional database backup before WordPress, a plugin or a theme updates.
	 * Never blocks the update.
	 */
	public static function before_update( $response, $extra = [] ) {
		static $done = false;
		if ( $done || is_wp_error( $response ) || ! Config::get()['before_updates'] ) {
			return $response;
		}
		$done = true;
		try {
			self::start( [
				'components' => [ 'database' ],
				'trigger'    => 'pre-update',
			] );
			$stop = time() + 60;
			while ( Job::step() && time() < $stop ) {
				continue;
			}
		} catch ( \Throwable $e ) {
			Workspace::log( 'pre-update', $e->getMessage() );
		}
		return $response;
	}
}
