<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides when the database and files schedules are due. Times of day are in
 * the site's timezone.
 */
final class Scheduler {

	const OPTION = 'gemoffload_backup_schedule';

	/** When a schedule should next run, as a timestamp, or null when manual. */
	public static function next( string $kind, ?int $now = null ): ?int {
		$rule     = Config::get()['schedule'][ $kind ];
		$interval = Config::FREQUENCIES[ $rule['frequency'] ] ?? 0;
		if ( ! $interval ) {
			return null;
		}
		$now  = $now ?? time();
		$last = (int) ( get_site_option( self::OPTION, [] )[ $kind ] ?? 0 );

		if ( $interval < DAY_IN_SECONDS ) {
			return $last ? max( $now, $last + $interval ) : $now;
		}

		list( $hour, $minute ) = array_map( 'intval', explode( ':', $rule['time'] ) );
		$today                 = ( new \DateTime( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( $hour, $minute )->getTimestamp();
		$latest                = $today <= $now ? $today : $today - DAY_IN_SECONDS;

		// Due now when the interval has passed and this time of day has come
		// since the last run; half a day of slack absorbs late runs.
		if ( $last < $latest && ( ! $last || $latest - $last >= $interval - 12 * HOUR_IN_SECONDS ) ) {
			return $now;
		}
		$next = $latest + DAY_IN_SECONDS;
		while ( $last && $next - $last < $interval - 12 * HOUR_IN_SECONDS ) {
			$next += DAY_IN_SECONDS;
		}
		return $next;
	}

	/**
	 * The backup that is due, or null.
	 *
	 * @return array{components:string[],incremental:bool,kinds:string[]}|null
	 */
	public static function due( ?int $now = null ): ?array {
		$now        = $now ?? time();
		$config     = Config::get();
		$components = [];
		$kinds      = [];
		foreach ( [ 'database', 'files' ] as $kind ) {
			$next = self::next( $kind, $now );
			if ( null === $next || $next > $now ) {
				continue;
			}
			$add = 'database' === $kind ? [ 'database' ] : array_intersect( $config['components'], FileList::FILE_COMPONENTS );
			if ( $add ) {
				$components = array_merge( $components, $add );
				$kinds[]    = $kind;
			}
		}
		if ( ! $components ) {
			return null;
		}
		return [
			'components'  => array_values( $components ),
			'incremental' => in_array( 'files', $kinds, true ) && $config['schedule']['files']['incremental'],
			'kinds'       => $kinds,
		];
	}

	public static function ran( array $kinds ): void {
		$state = (array) get_site_option( self::OPTION, [] );
		foreach ( $kinds as $kind ) {
			$state[ $kind ] = time();
		}
		update_site_option( self::OPTION, $state );
	}
}
