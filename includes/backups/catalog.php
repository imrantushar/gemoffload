<?php
namespace GemOffload\Backups;

use GemOffload\Backups\Destinations\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The list of stored backups. It can always be rebuilt from the destinations,
 * which is how a backup is found again after a server is lost.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- local temp files.
 */
final class Catalog {

	const OPTION = 'gemoffload_backup_catalog';

	/** @return array<string,array> id => entry, newest first */
	public static function all(): array {
		$all = get_site_option( self::OPTION, [] );
		$all = is_array( $all ) ? $all : [];
		// Newest first. Two started in the same second are ordered by when they ended.
		uasort( $all, function ( $a, $b ) {
			return [ $b['manifest']['created'], $b['finished'] ?? 0, $b['id'] ] <=> [ $a['manifest']['created'], $a['finished'] ?? 0, $a['id'] ];
		} );
		return $all;
	}

	public static function get( string $id ): ?array {
		return self::all()[ $id ] ?? null;
	}

	public static function put( array $entry ): void {
		$all                 = self::all();
		$all[ $entry['id'] ] = $entry;
		self::save( $all );
	}

	/** Large and rarely read, so never autoloaded. */
	private static function save( array $all ): void {
		if ( is_multisite() ) {
			update_site_option( self::OPTION, $all );
		} else {
			update_option( self::OPTION, $all, false );
		}
	}

	public static function forget( string $id ): void {
		$all = self::all();
		unset( $all[ $id ] );
		self::save( $all );
		wp_delete_file( Workspace::base() . '/index/' . $id . '.json.gz' );
	}

	/** Backups that need this one to be restorable. */
	public static function dependents( string $id ): array {
		return array_keys( array_filter( self::all(), function ( $e ) use ( $id ) {
			return ( $e['manifest']['parent'] ?? null ) === $id;
		} ) );
	}

	/**
	 * Delete from every destination, then from the list.
	 *
	 * @throws BackupException When others depend on it, or a destination refuses.
	 */
	public static function delete( string $id, bool $with_dependents = false ): void {
		$entry = self::get( $id );
		if ( ! $entry ) {
			return;
		}
		foreach ( self::dependents( $id ) as $child ) {
			if ( ! $with_dependents ) {
				throw new BackupException( __( 'Later incremental backups depend on this one. Delete them first.', 'gemoffload' ) );
			}
			self::delete( $child, true );
		}
		$names = array_column( $entry['manifest']['files'], 'remote' );
		$base  = $entry['manifest']['prefix'] . '--' . $id . '--manifest.json';
		$names = array_merge( [ $base, $base . Crypto::SUFFIX ], $names );

		foreach ( $entry['destinations'] as $destination ) {
			if ( '_local' !== $destination && ! Config::destination( $destination ) ) {
				continue; // The destination was removed; its files are left there.
			}
			Registry::make( $destination )->delete( $names );
		}
		self::forget( $id );
	}

	public static function save_index( string $id, array $index ): void {
		file_put_contents( Workspace::dir( 'index' ) . '/' . $id . '.json.gz', gzencode( (string) wp_json_encode( $index ) ) );
	}

	/** @return array<string,array<string,array{0:int,1:int}>>|null */
	public static function index( string $id ): ?array {
		static $cache = [];
		if ( ! isset( $cache[ $id ] ) ) {
			$file = Workspace::base() . '/index/' . $id . '.json.gz';
			if ( ! is_readable( $file ) ) {
				throw new BackupException( __( 'The file index of the earlier backup is missing. Run a full backup.', 'gemoffload' ) );
			}
			$cache[ $id ] = json_decode( (string) gzdecode( (string) file_get_contents( $file ) ), true );
		}
		return $cache[ $id ];
	}

	/**
	 * The backup an incremental run can build on, or null to run a full one.
	 */
	public static function incremental_parent( array $components, bool $encrypted ): ?string {
		$every = (int) Config::get()['schedule']['files']['full_every'];
		foreach ( self::all() as $id => $entry ) {
			$m = $entry['manifest'];
			if ( array_values( array_intersect( $m['components'], FileList::FILE_COMPONENTS ) ) !== $components ) {
				continue;
			}
			// An increment skips files unchanged since its parent, so a parent that left files out would leave them out for good.
			if ( empty( $entry['trusted'] ) || (bool) $m['encrypted'] !== $encrypted || ! empty( $m['stats']['lost'] ) || ! is_readable( Workspace::base() . "/index/{$id}.json.gz" ) ) {
				return null;
			}
			$length = count( self::chain( $id ) );
			return $length > 0 && $length < $every ? $id : null;
		}
		return null;
	}

	/**
	 * A backup and everything it builds on, oldest first; [] when a link is missing.
	 *
	 * @return array[]
	 */
	public static function chain( string $id ): array {
		$all   = self::all();
		$chain = [];
		while ( $id ) {
			if ( ! isset( $all[ $id ] ) || count( $chain ) > 100 ) {
				return [];
			}
			array_unshift( $chain, $all[ $id ] );
			$id = $all[ $id ]['manifest']['parent'] ?? null;
		}
		return $chain;
	}

	/**
	 * Scheduled backups that a newer scheduled one stands in for, where the
	 * schedule is set to replace. A newer backup counts only when it reached
	 * every destination, and an old one goes only when each part it holds has
	 * been backed up again.
	 *
	 * @param array[] $all Newest first.
	 * @return array<string,true>
	 */
	private static function replaced( array $all ): array {
		$schedule = Config::get()['schedule'];
		$covered  = [];
		$out      = [];

		foreach ( $all as $id => $entry ) {
			$m = $entry['manifest'];
			if ( 'scheduled' !== $m['trigger'] ) {
				continue;
			}
			if ( ! array_diff( $m['components'], $covered ) ) {
				$out[ $id ] = true;
			}
			// One that left cloud files out may be the only backup holding them.
			if ( ! empty( $entry['failed'] ) || ! empty( $m['stats']['lost'] ) ) {
				continue;
			}
			foreach ( $m['components'] as $component ) {
				$kind = 'database' === $component ? 'database' : 'files';
				if ( ! empty( $schedule[ $kind ]['replace'] ) ) {
					$covered[] = $component;
				}
			}
		}
		return $out;
	}

	/**
	 * Delete replaced backups and those beyond the keep rules. The newest
	 * backup of the database and of the files always stays, as does anything a
	 * kept one builds on.
	 */
	public static function apply_retention( string $current = '' ): int {
		$rules = Config::get()['retention'];
		$count = (int) $rules['keep_count'];
		$days  = (int) $rules['keep_days'];
		$all   = self::all();
		$keep  = [];
		$kept  = 0;
		$newest   = [];
		$replaced = self::replaced( $all );

		foreach ( $all as $id => $entry ) {
			$m = $entry['manifest'];
			// Not kept and not counted; a kept backup that builds on it still saves it.
			if ( isset( $replaced[ $id ] ) && $id !== $current ) {
				continue;
			}
			if ( 'pre-restore' === $m['trigger'] ) {
				if ( $m['created'] > time() - 14 * DAY_IN_SECONDS ) {
					$keep[ $id ] = true;
				}
				continue;
			}
			$old   = $days && $m['created'] < time() - $days * DAY_IN_SECONDS;
			$extra = $count && $kept >= $count;
			$first = false;
			foreach ( [ 'database', 'files' ] as $kind ) {
				$has = 'database' === $kind ? in_array( 'database', $m['components'], true ) : (bool) array_intersect( $m['components'], FileList::FILE_COMPONENTS );
				if ( $has && empty( $newest[ $kind ] ) ) {
					$newest[ $kind ] = true;
					$first           = true;
				}
			}
			if ( $first || $id === $current || ( ! $old && ! $extra ) ) {
				$keep[ $id ] = true;
				++$kept;
			}
		}
		foreach ( array_keys( $keep ) as $id ) {
			foreach ( self::chain( (string) $id ) as $entry ) {
				$keep[ $entry['id'] ] = true;
			}
		}

		$removed = 0;
		// Newest first, so increments go before what they build on.
		foreach ( array_keys( array_diff_key( $all, $keep ) ) as $id ) {
			try {
				self::delete( (string) $id, true );
				++$removed;
			} catch ( \Throwable $e ) {
				Workspace::log( (string) $id, 'Could not remove an old backup: ' . $e->getMessage() );
			}
		}
		return $removed;
	}

	/**
	 * Read the manifests at every destination and add what the list is missing.
	 *
	 * @return array{found:int,problems:string[]}
	 */
	public static function rescan( string $passphrase = '' ): array {
		$passphrase = '' !== $passphrase ? $passphrase : Config::passphrase();
		$found      = 0;
		$problems   = [];
		$ids        = array_merge( Config::enabled_destinations(), [ '_local' ] );

		foreach ( $ids as $destination_id ) {
			try {
				$destination = Registry::make( $destination_id );
				foreach ( array_keys( $destination->files() ) as $name ) {
					if ( ! preg_match( '/^[a-z0-9.-]+--(\d{8}-\d{6}-[a-z0-9]{6})--manifest\.json(\.enc)?$/', (string) $name, $m ) ) {
						continue;
					}
					$id    = $m[1];
					$entry = self::get( $id );
					if ( $entry ) {
						if ( ! in_array( $destination_id, $entry['destinations'], true ) ) {
							$entry['destinations'][] = $destination_id;
							self::put( $entry );
						}
						continue;
					}
					try {
						self::put( [
							'id'           => $id,
							'manifest'     => self::read_manifest( $destination, (string) $name, $id, $passphrase ),
							'destinations' => [ $destination_id ],
							'failed'       => [],
							// Only encryption proves nobody changed a manifest found in storage.
							'trusted'      => ! empty( $m[2] ),
						] );
						++$found;
					} catch ( BackupException $e ) {
						$problems[] = $id . ': ' . $e->getMessage();
					}
				}
			} catch ( BackupException $e ) {
				$problems[] = $destination_id . ': ' . $e->getMessage();
			}
		}
		return [
			'found'    => $found,
			'problems' => $problems,
		];
	}

	private static function read_manifest( Destinations\Destination $destination, string $name, string $id, string $passphrase ): array {
		$dir   = Workspace::dir( 'tmp' );
		$local = $dir . '/' . $name;
		$plain = $local . '.plain';
		wp_delete_file( $local );
		wp_delete_file( $plain );
		try {
			if ( (int) $destination->size( $name ) > 50 * MB_IN_BYTES ) {
				throw new BackupException( __( 'The manifest is too large.', 'gemoffload' ) );
			}
			$state = [];
			while ( ! $destination->download_step( $name, $local, $state, microtime( true ) + 30 ) ) {
				continue;
			}
			$source = $local;
			if ( Crypto::SUFFIX === substr( $name, -4 ) ) {
				if ( '' === $passphrase ) {
					throw new BackupException( __( 'Encrypted: enter the passphrase to read it.', 'gemoffload' ) );
				}
				$step = [];
				while ( ! Crypto::decrypt_step( $local, $plain, $passphrase, $step, microtime( true ) + 30 ) ) {
					continue;
				}
				$source = $plain;
			}
			$manifest = json_decode( (string) file_get_contents( $source ), true );
			if ( ! self::valid_manifest( $manifest, $id ) ) {
				throw new BackupException( __( 'The manifest is not valid.', 'gemoffload' ) );
			}
			return $manifest;
		} finally {
			wp_delete_file( $local );
			wp_delete_file( $plain );
		}
	}

	/** Names from a stored manifest are used as file names: check them. */
	public static function valid_manifest( $m, string $id ): bool {
		if ( ! is_array( $m ) || 1 !== ( $m['format'] ?? 0 ) || ( $m['id'] ?? '' ) !== $id || ! preg_match( '/^[a-z0-9.-]+$/', (string) ( $m['prefix'] ?? '' ) ) ) {
			return false;
		}
		if ( ! empty( $m['parent'] ) && ! preg_match( '/^\d{8}-\d{6}-[a-z0-9]{6}$/', (string) $m['parent'] ) ) {
			return false;
		}
		if ( array_diff( (array) ( $m['components'] ?? [ 'x' ] ), Config::COMPONENTS ) || ! is_array( $m['files'] ?? null ) ) {
			return false;
		}
		foreach ( $m['files'] as $file ) {
			if ( ! preg_match( '/^(database\.sql\.gz|[a-z]+\.part\d+\.tar\.gz)(\.enc)?$/', (string) ( $file['name'] ?? '' ) )
				|| ( $file['remote'] ?? '' ) !== $m['prefix'] . '--' . $id . '--' . $file['name']
				|| ! preg_match( '/^[a-f0-9]{64}$/', (string) ( $file['sha256'] ?? '' ) )
				|| ! in_array( $file['component'] ?? '', Config::COMPONENTS, true ) ) {
				return false;
			}
		}
		return true;
	}
}
