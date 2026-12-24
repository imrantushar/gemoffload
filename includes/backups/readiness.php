<?php
namespace GemOffload\Backups;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether this site can be put back if offloading goes wrong.
 *
 * Offloading moves files off this server, switches their addresses in the
 * database and can remove the server copy. A recent backup of the database
 * and of the uploads is what lets someone recover, so the actions that move
 * or remove data ask for one first. This only reads what the backup system
 * already records; it never starts a backup.
 */
final class Readiness {

	/** A backup counts as recent for this long. */
	const RECENT = DAY_IN_SECONDS;

	/** What a backup has to hold to bring the site back. */
	const NEEDS = [ 'database', 'uploads' ];

	/**
	 * set_up says whether backups are in place at all: storage is chosen and a
	 * schedule or a backup exists, or another plugin makes them. That is what
	 * the standing warning looks at. ok says whether a backup is recent enough
	 * to recover from right now, which is what an action that moves data asks.
	 *
	 * @return array{
	 *   state:string, ok:bool, set_up:bool, reason:string, recent_seconds:int, has_destination:bool,
	 *   scheduled:bool, handled_by:string, blocker:string, last:?array
	 * } state is ready, stale, none or external.
	 */
	public static function status(): array {
		/**
		 * Filters how old a backup may be, in seconds, and still count as
		 * recent before data is moved off the server.
		 *
		 * @param int $seconds Default one day.
		 */
		$recent = max( HOUR_IN_SECONDS, (int) apply_filters( 'gemoffload/backups/recent_seconds', self::RECENT ) );
		$now    = time();

		$best     = null; // A recent backup that holds everything needed.
		$complete = null; // The newest one that holds everything needed, however old.
		$newest   = null; // The newest stored backup, whatever it holds.
		foreach ( Catalog::all() as $entry ) {
			// One that reached no destination can't be restored from.
			if ( empty( $entry['destinations'] ) ) {
				continue;
			}
			$summary = self::summary( $entry, $now );
			$newest   = $newest ?? $summary;
			$complete = $complete ?? ( $summary['complete'] ? $summary : null );
			if ( $summary['age_seconds'] <= $recent && $summary['complete'] ) {
				$best = $summary;
				break;
			}
		}

		$owner       = Backups::handled_by();
		$destination = (bool) Config::enabled_destinations();
		$last        = $best ?? $complete ?? $newest;

		// Backups run on a schedule when either one is not left to "manual".
		$scheduled = false;
		foreach ( (array) Config::get()['schedule'] as $schedule ) {
			$scheduled = $scheduled || 'manual' !== ( $schedule['frequency'] ?? 'manual' );
		}
		$set_up = (bool) $best || '' !== $owner || ( $destination && ( $scheduled || $newest ) );

		if ( $best ) {
			$state  = 'ready';
			$reason = '';
		} elseif ( '' !== $owner ) {
			// Another plugin backs this site up. Its backups can't be read from here.
			$state  = 'external';
			$reason = sprintf(
				/* translators: %s: plugin name */
				__( 'Backups on this site are made by %s, and GemOffload can\'t check them. Make sure you have a recent one that includes the database and the uploads.', 'gemoffload' ),
				$owner
			);
		} elseif ( ! $newest ) {
			$state  = 'none';
			$reason = $destination
				? __( 'No backup has been made yet. Make one that includes the database and the uploads.', 'gemoffload' )
				: __( 'No backup storage is set up and no backup exists yet.', 'gemoffload' );
		} else {
			$state = 'stale';
			if ( $complete ) {
				$reason = sprintf(
					/* translators: 1: age of the last full backup, 2: hours */
					__( 'The last backup that includes the database and the uploads is %1$s old. It should be from the last %2$d hours.', 'gemoffload' ),
					human_time_diff( $now - $complete['age_seconds'], $now ),
					(int) round( $recent / HOUR_IN_SECONDS )
				);
			} else {
				$reason = sprintf(
					/* translators: %s: what is missing */
					__( 'The last backup does not include %s, which are needed to recover.', 'gemoffload' ),
					implode( ' and ', array_map( [ self::class, 'component_label' ], $newest['missing'] ) )
				);
			}
		}

		$status = [
			'state'           => $state,
			'ok'              => 'ready' === $state,
			'set_up'          => $set_up,
			'reason'          => $reason,
			'recent_seconds'  => $recent,
			'has_destination' => $destination,
			'scheduled'       => $scheduled,
			'handled_by'      => $owner,
			'blocker'         => Backups::blocker(),
			'last'            => $last,
		];

		/**
		 * Filters the backup state the screens and the guards read.
		 *
		 * @param array $status See Readiness::status().
		 */
		return (array) apply_filters( 'gemoffload/backups/readiness', $status );
	}

	/**
	 * Refuse an action that moves or removes data unless the site can be
	 * recovered, or the person says they have their own backup.
	 *
	 * @param bool $acknowledged They confirmed they have a backup of their own.
	 */
	public static function guard( bool $acknowledged = false ): ?WP_Error {
		$status = self::status();
		if ( $status['ok'] || $acknowledged ) {
			return null;
		}
		return new WP_Error(
			'gemoffload_backup_needed',
			trim( $status['reason'] . ' ' . __( 'Back up the site first, or confirm that you have a backup of your own.', 'gemoffload' ) ),
			[ 'status' => 409, 'backup' => $status ]
		);
	}

	/** @return array{id:string,created:string,age_seconds:int,components:string[],missing:string[],complete:bool,destinations:string[]} */
	private static function summary( array $entry, int $now ): array {
		$created    = (int) ( $entry['manifest']['created'] ?? 0 );
		$components = array_values( array_map( 'strval', (array) ( $entry['manifest']['components'] ?? [] ) ) );
		$missing    = array_values( array_diff( self::NEEDS, $components ) );

		return [
			'id'           => (string) $entry['id'],
			'created'      => gmdate( 'c', $created ),
			'age_seconds'  => max( 0, $now - $created ),
			'components'   => $components,
			'missing'      => $missing,
			'complete'     => ! $missing,
			'destinations' => array_values( array_map( 'strval', (array) $entry['destinations'] ) ),
		];
	}

	private static function component_label( string $component ): string {
		return 'uploads' === $component ? __( 'the uploads', 'gemoffload' ) : __( 'the database', 'gemoffload' );
	}
}
