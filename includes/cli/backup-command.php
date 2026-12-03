<?php
namespace GemOffload\Cli;

use GemOffload\Backups\BackupException;
use GemOffload\Backups\Backups;
use GemOffload\Backups\Catalog;
use GemOffload\Backups\Destinations\Registry;
use GemOffload\Backups\Job;
use GemOffload\Backups\Restore;
use GemOffload\Backups\Workspace;
use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Back up, verify and restore this site.
 */
final class BackupCommand {

	private function attempt( callable $work ) {
		try {
			return $work();
		} catch ( BackupException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
	}

	private static function csv( array $assoc, string $key ): array {
		return isset( $assoc[ $key ] ) ? array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc[ $key ] ) ) ) ) : [];
	}

	/**
	 * Back up now, running every step inside this command.
	 *
	 * ## OPTIONS
	 *
	 * [--components=<list>]
	 * : database,plugins,themes,uploads,others,core,config,documents. Default: as set in the admin.
	 *
	 * [--destinations=<ids>]
	 * : Destination IDs. Default: every destination switched on.
	 *
	 * [--incremental]
	 * : Only files changed since the last backup.
	 *
	 * [--queue]
	 * : Leave the work to the background queue.
	 *
	 * ## EXAMPLES
	 *
	 *     wp gemoffload backup create --components=database,uploads
	 */
	public function create( array $args, array $assoc ): void {
		$job = $this->attempt( function () use ( $assoc ) {
			$options = [
				'trigger'     => 'cli',
				'incremental' => ! empty( $assoc['incremental'] ),
			];
			foreach ( [ 'components', 'destinations' ] as $key ) {
				if ( isset( $assoc[ $key ] ) ) {
					$options[ $key ] = self::csv( $assoc, $key );
				}
			}
			return Backups::start( $options );
		} );
		if ( ! empty( $assoc['queue'] ) ) {
			WP_CLI::success( "Backup {$job['id']} queued." );
			return;
		}
		$this->finish( $job['id'] );
	}

	/**
	 * Run an unfinished backup to its end.
	 */
	public function resume(): void {
		$job = Job::current();
		if ( ! $job ) {
			WP_CLI::error( 'No backup is running.' );
		}
		$this->finish( $job['id'] );
	}

	private function finish( string $id ): void {
		$phase = '';
		while ( $job = Job::step() ) {
			if ( $job['phase'] !== $phase ) {
				$phase = $job['phase'];
				WP_CLI::log( ucfirst( $phase ) . '…' );
			}
			if ( '' !== $job['error'] ) {
				WP_CLI::warning( $job['error'] );
				sleep( 2 );
			}
		}
		$last = Workspace::read( 'last' );
		if ( ( $last['id'] ?? '' ) !== $id ) {
			WP_CLI::error( 'The backup did not finish. Another process may be running it.' );
		}
		if ( 'ok' === $last['status'] ) {
			WP_CLI::success( "Backup {$id} stored." );
		} elseif ( 'partial' === $last['status'] ) {
			WP_CLI::warning( "Backup {$id} stored, but a destination failed: {$last['message']}" );
		} else {
			WP_CLI::error( "Backup {$id} failed: {$last['message']}" );
		}
	}

	/**
	 * Cancel the running backup.
	 */
	public function cancel(): void {
		if ( ! Job::current() ) {
			WP_CLI::error( 'No backup is running.' );
		}
		Workspace::write( 'cancel', [ 'at' => time() ] );
		Job::step();
		WP_CLI::success( 'Cancel requested.' );
	}

	/**
	 * List stored backups.
	 *
	 * @subcommand list
	 */
	public function list_(): void {
		$rows = [];
		foreach ( Catalog::all() as $id => $entry ) {
			$m      = $entry['manifest'];
			$rows[] = [
				'id'           => $id,
				'created'      => gmdate( 'Y-m-d H:i', $m['created'] ) . ' UTC',
				'type'         => $m['type'],
				'encrypted'    => $m['encrypted'] ? 'yes' : 'no',
				'parts'        => implode( ',', $m['components'] ),
				'size'         => size_format( array_sum( array_column( $m['files'], 'size' ) ), 1 ),
				'destinations' => implode( ',', $entry['destinations'] ),
			];
		}
		if ( ! $rows ) {
			WP_CLI::log( 'No backups listed. Run "wp gemoffload backup rescan" to look in the destinations.' );
			return;
		}
		WP_CLI\Utils\format_items( 'table', $rows, array_keys( $rows[0] ) );
	}

	/**
	 * Find backups in the destinations, for example on a new server.
	 *
	 * ## OPTIONS
	 *
	 * [--passphrase=<passphrase>]
	 * : To read encrypted backups. Default: the saved one.
	 */
	public function rescan( array $args, array $assoc ): void {
		$result = Catalog::rescan( (string) ( $assoc['passphrase'] ?? '' ) );
		foreach ( $result['problems'] as $problem ) {
			WP_CLI::warning( $problem );
		}
		WP_CLI::success( sprintf( '%d backups added to the list.', $result['found'] ) );
	}

	/**
	 * Download a backup and check every file, changing nothing.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Backup ID.
	 *
	 * [--destination=<id>]
	 * : Read from this destination.
	 *
	 * [--passphrase=<passphrase>]
	 * : Default: the saved one.
	 */
	public function verify( array $args, array $assoc ): void {
		$this->replay( $args[0], $assoc, true );
	}

	/**
	 * Restore a backup. Replaces the chosen parts of this site.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Backup ID from "backup list".
	 *
	 * [--components=<list>]
	 * : Restore only these parts.
	 *
	 * [--destination=<id>]
	 * : Read from this destination.
	 *
	 * [--passphrase=<passphrase>]
	 * : Default: the saved one.
	 *
	 * [--safety]
	 * : Back up the current database first. On by default; --no-safety skips it.
	 *
	 * [--allow-unverified]
	 * : Restore an unencrypted backup found by rescan.
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 */
	public function restore( array $args, array $assoc ): void {
		WP_CLI::confirm( sprintf( 'Restore backup %s over this site? Changes made since then are lost.', $args[0] ), $assoc );
		$this->replay( $args[0], $assoc, false );
	}

	private function replay( string $id, array $assoc, bool $verify ): void {
		$this->attempt( function () use ( $id, $assoc, $verify ) {
			Restore::start( [
				'id'               => $id,
				'components'       => self::csv( $assoc, 'components' ),
				'destination'      => (string) ( $assoc['destination'] ?? '' ),
				'passphrase'       => (string) ( $assoc['passphrase'] ?? '' ),
				'verify'           => $verify,
				// --no-safety arrives as safety=false.
				'safety'           => WP_CLI\Utils\get_flag_value( $assoc, 'safety', true ),
				'allow_unverified' => ! empty( $assoc['allow-unverified'] ),
			] );
		} );
		$phase = '';
		do {
			$state = Restore::step();
			if ( $state && $state['phase'] !== $phase ) {
				$phase = $state['phase'];
				WP_CLI::log( ucfirst( $phase ) . '…' );
			}
		} while ( $state && 'running' === $state['status'] );

		foreach ( (array) ( $state['warnings'] ?? [] ) as $warning ) {
			WP_CLI::warning( $warning );
		}
		'done' === ( $state['status'] ?? '' ) ? WP_CLI::success( $state['message'] ) : WP_CLI::error( $state['message'] ?? 'The restore stopped.' );
	}

	/**
	 * Delete a backup from every destination.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Backup ID.
	 *
	 * [--with-dependents]
	 * : Also delete incremental backups built on it.
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 */
	public function delete( array $args, array $assoc ): void {
		WP_CLI::confirm( sprintf( 'Delete backup %s for good?', $args[0] ), $assoc );
		$this->attempt( function () use ( $args, $assoc ) {
			Catalog::delete( $args[0], ! empty( $assoc['with-dependents'] ) );
		} );
		WP_CLI::success( 'Deleted.' );
	}

	/**
	 * Check that a destination can be written, read and cleared.
	 *
	 * ## OPTIONS
	 *
	 * <destination>
	 * : Destination ID.
	 */
	public function test( array $args ): void {
		$this->attempt( function () use ( $args ) {
			Registry::make( $args[0] )->test();
		} );
		WP_CLI::success( 'The destination works.' );
	}
}
