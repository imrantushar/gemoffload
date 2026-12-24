<?php
namespace GemOffload\Backups;

use GemOffload\Backups\Destinations\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One backup from start to finish, a slice at a time:
 * database → scan → archive → seal (encrypt and checksum) → upload → finalize.
 *
 * State is saved after each piece of work. A slice that dies is run again, and
 * every writer first brings its file back to the last saved size.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- streaming large files.
 */
final class Job {

	const STATE        = 'job';
	const MAX_ERRORS   = 5;
	const UPLOAD_TRIES = 3;

	public static function current(): ?array {
		return Workspace::read( self::STATE );
	}

	public static function dir( string $id ): string {
		return Workspace::dir( 'work/' . $id );
	}

	public static function new_id(): string {
		return gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false ) );
	}

	/**
	 * @param array{components:string[],destinations:string[],trigger:string,incremental?:bool} $args
	 * @throws BackupException
	 */
	public static function create( array $args ): array {
		$components = array_values( array_intersect( Config::COMPONENTS, $args['components'] ) );
		if ( ! $components ) {
			throw new BackupException( __( 'Choose at least one thing to back up.', 'gemoffload' ) );
		}
		if ( ! $args['destinations'] ) {
			throw new BackupException( __( 'Add and switch on a backup destination first.', 'gemoffload' ) );
		}
		$encrypt = Config::encrypting();
		if ( $encrypt && '' === Config::passphrase() ) {
			throw new BackupException( __( 'The encryption passphrase can\'t be read (the site\'s salts may have changed). Enter it again.', 'gemoffload' ) );
		}
		if ( in_array( 'config', $components, true ) && ! $encrypt ) {
			throw new BackupException( __( 'wp-config.php is only backed up with encryption on.', 'gemoffload' ) );
		}
		if ( in_array( Documents::COMPONENT, $components, true ) && ! $encrypt ) {
			throw new BackupException( __( 'Customer documents are only backed up with encryption on.', 'gemoffload' ) );
		}

		$parent = null;
		if ( ! empty( $args['incremental'] ) && array_intersect( $components, FileList::FILE_COMPONENTS ) ) {
			$parent = Catalog::incremental_parent( array_values( array_intersect( $components, FileList::FILE_COMPONENTS ) ), $encrypt );
		}

		$state = [
			'id'           => self::new_id(),
			'trigger'      => $args['trigger'],
			'components'   => $components,
			'destinations' => array_values( $args['destinations'] ),
			'encrypt'      => $encrypt,
			'parent'       => $parent,
			'phase'        => 'database',
			'created'      => time(),
			'touched'      => time(),
			'errors'       => 0,
			'tries'        => 0,
			'error'        => '',
			'db'           => null,
			'scan'         => [],
			'archive'      => [],
			'cursor'       => 0,
			'files'        => [],
			'seal'         => [],
			'upload'       => [
				'd'     => 0,
				'f'     => 0,
				's'     => [],
				'tries' => 0,
			],
			'ok'           => [],
			'failed'       => [],
		];
		Workspace::forget( 'cancel' );
		self::dir( $state['id'] );
		Workspace::write( self::STATE, $state );
		Workspace::log( $state['id'], 'Started (' . $args['trigger'] . '): ' . implode( ', ', $components ) . ( $parent ? ", incremental on {$parent}" : '' ) . ( $encrypt ? ', encrypted' : '' ) );
		return $state;
	}

	/**
	 * Work for one slice.
	 *
	 * @return array|null The job when it still has work, null when none is left.
	 */
	public static function step(): ?array {
		return Workspace::locked( 'job', function () {
			$state = self::current();
			if ( ! $state ) {
				return null;
			}
			if ( Workspace::read( 'cancel' ) ) {
				self::fail( $state, __( 'Cancelled.', 'gemoffload' ), 'cancelled' );
				return null;
			}
			if ( ++$state['tries'] > self::MAX_ERRORS + 1 ) {
				self::fail( $state, __( 'The backup kept stopping part-way. The server may be running out of memory or time.', 'gemoffload' ) );
				return null;
			}
			$state['touched'] = time();
			Workspace::write( self::STATE, $state );

			$deadline = Workspace::deadline();
			try {
				do {
					$done = self::advance( $state, $deadline );
					if ( $done ) {
						return null;
					}
					$state['touched'] = time();
					Workspace::write( self::STATE, $state );
				} while ( microtime( true ) < $deadline && ! Workspace::read( 'cancel' ) );

				$state['tries']  = 0;
				$state['errors'] = 0;
				$state['error']  = '';
			} catch ( \Throwable $e ) {
				Workspace::log( $state['id'], 'Error in ' . $state['phase'] . ': ' . $e->getMessage() );
				$saved           = self::current() ?: $state;
				$saved['errors'] = $state['errors'] + 1;
				$saved['tries']  = 0;
				$saved['error']  = $e->getMessage();
				if ( $saved['errors'] >= self::MAX_ERRORS ) {
					self::fail( $saved, $e->getMessage() );
					return null;
				}
				$state = $saved;
			}
			Workspace::write( self::STATE, $state );
			return $state;
		} ) ?? self::current();
	}

	/** One unit of work. True when the job has ended. */
	private static function advance( array &$state, float $deadline ): bool {
		$dir   = self::dir( $state['id'] );
		$files = array_values( array_intersect( $state['components'], FileList::FILE_COMPONENTS ) );

		switch ( $state['phase'] ) {
			case 'database':
				if ( ! in_array( 'database', $state['components'], true ) ) {
					$state['phase'] = 'scan';
					return false;
				}
				if ( null === $state['db'] ) {
					$state['db'] = DbDumper::start();
					foreach ( $state['db']['skipped'] as $table ) {
						Workspace::log( $state['id'], "Table left out (excluded or another install): {$table}" );
					}
				}
				if ( DbDumper::step( $dir . '/database.sql.gz', $state['db'], $deadline ) ) {
					$state['files'][] = [
						'component' => 'database',
						'name'      => 'database.sql.gz',
					];
					Workspace::log( $state['id'], sprintf( 'Database exported: %d tables, %d rows.', count( $state['db']['tables'] ), $state['db']['rows'] ) );
					$state['phase'] = 'scan';
				}
				return false;

			case 'scan':
				if ( $state['cursor'] >= count( $files ) ) {
					$state['cursor'] = 0;
					$state['phase']  = 'archive';
					return false;
				}
				$component = $files[ $state['cursor'] ];
				if ( ! isset( $state['scan'][ $component ] ) ) {
					$state['scan'][ $component ] = FileList::start( $component );
				}
				if ( FileList::scan_step( $component, "{$dir}/{$component}.list", $state['scan'][ $component ], $deadline ) ) {
					Workspace::log( $state['id'], sprintf( 'Listed %s: %d files.', $component, $state['scan'][ $component ]['files'] ) );
					++$state['cursor'];
				}
				return false;

			case 'archive':
				if ( $state['cursor'] >= count( $files ) ) {
					$state['cursor'] = 0;
					$state['phase']  = 'seal';
					return false;
				}
				$component = $files[ $state['cursor'] ];
				if ( ! isset( $state['archive'][ $component ] ) ) {
					$state['archive'][ $component ] = Archiver::start();
				}
				$parent = null;
				if ( $state['parent'] ) {
					$index  = Catalog::index( $state['parent'] );
					$parent = $index[ $component ] ?? [];
				}
				if ( Archiver::step( $component, $dir, $state['archive'][ $component ], $parent, $state['id'], $deadline ) ) {
					foreach ( $state['archive'][ $component ]['parts'] as $name ) {
						$state['files'][] = [
							'component' => $component,
							'name'      => $name,
						];
					}
					++$state['cursor'];
				}
				return false;

			case 'seal':
				if ( $state['cursor'] >= count( $state['files'] ) ) {
					$state['cursor'] = 0;
					$state['phase']  = 'upload';
					return false;
				}
				$file = $state['files'][ $state['cursor'] ];
				$path = $dir . '/' . $file['name'];
				if ( $state['encrypt'] ) {
					if ( ! Crypto::encrypt_step( $path, $path . Crypto::SUFFIX, Config::passphrase(), $state['seal'], $deadline ) ) {
						return false;
					}
					$file['name'] .= Crypto::SUFFIX;
				}
				clearstatcache();
				$file['size']   = filesize( $dir . '/' . $file['name'] );
				$file['sha256'] = hash_file( 'sha256', $dir . '/' . $file['name'] );

				$state['files'][ $state['cursor'] ] = $file;
				$state['seal']                      = [];
				++$state['cursor'];
				// Recorded first, then the plain copy goes.
				Workspace::write( self::STATE, $state );
				if ( $state['encrypt'] && file_exists( $path ) ) {
					unlink( $path );
				}
				return false;

			case 'upload':
				return self::upload( $state, $dir, $deadline );

			default:
				self::finalize( $state, $dir );
				return true;
		}
	}

	public static function remote_name( string $prefix, string $id, string $file ): string {
		return $prefix . '--' . $id . '--' . $file;
	}

	public static function prefix(): string {
		$host = sanitize_title( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return $host ? trim( preg_replace( '/-{2,}/', '-', $host ), '-' ) : 'site';
	}

	private static function upload( array &$state, string $dir, float $deadline ): bool {
		$u = &$state['upload'];
		if ( $u['d'] >= count( $state['destinations'] ) ) {
			if ( ! $state['ok'] ) {
				self::fail( $state, implode( ' ', $state['failed'] ) );
				return true;
			}
			$state['phase'] = 'finalize';
			return false;
		}
		$id = $state['destinations'][ $u['d'] ];
		try {
			if ( $u['f'] < count( $state['files'] ) ) {
				$file = $state['files'][ $u['f'] ];
				$name = self::remote_name( self::prefix(), $state['id'], $file['name'] );
				if ( Registry::make( $id )->upload_step( $dir . '/' . $file['name'], $name, $u['s'], $deadline ) ) {
					++$u['f'];
					$u['s']     = [];
					$u['tries'] = 0;
				}
				return false;
			}
			$state['ok'][] = $id;
			Workspace::log( $state['id'], "Stored at {$id}." );
		} catch ( \Throwable $e ) {
			Workspace::log( $state['id'], "Upload to {$id} failed: " . $e->getMessage() );
			// Keep the position once, then start the file again.
			if ( ++$u['tries'] >= 2 ) {
				$u['s'] = [];
			}
			if ( $u['tries'] < self::UPLOAD_TRIES ) {
				return false;
			}
			$state['failed'][ $id ] = $e->getMessage();
		}
		++$u['d'];
		$u['f']     = 0;
		$u['s']     = [];
		$u['tries'] = 0;
		return false;
	}

	private static function manifest( array $state, string $dir ): array {
		global $wpdb, $wp_version;
		$files = [];
		foreach ( $state['files'] as $file ) {
			$file['remote'] = self::remote_name( self::prefix(), $state['id'], $file['name'] );
			$files[]        = $file;
		}

		$index   = [];
		$deleted = [];
		$stats   = [
			'files'  => 0,
			'bytes'  => 0,
			'cloud'  => 0,
			'missed' => 0,
			'lost'   => 0,
		];
		$parent = $state['parent'] ? Catalog::index( $state['parent'] ) : null;
		foreach ( $state['scan'] as $component => $scan ) {
			$stats['files']  += $scan['files'];
			$stats['bytes']  += $scan['bytes'];
			$stats['cloud']  += $scan['cloud'];
			$stats['missed'] += $state['archive'][ $component ]['missed'] ?? 0;
			$stats['lost']   += $state['archive'][ $component ]['lost'] ?? 0;
			$index[ $component ] = [];
			$list                = fopen( "{$dir}/{$component}.list", 'rb' );
			while ( $list && false !== ( $line = fgets( $list ) ) ) {
				list( $path, $size, $mtime )  = FileList::parse( $line );
				$index[ $component ][ $path ] = [ $size, $mtime ];
			}
			if ( $list ) {
				fclose( $list );
			}
			if ( isset( $parent[ $component ] ) ) {
				$gone = array_keys( array_diff_key( $parent[ $component ], $index[ $component ] ) );
				if ( $gone ) {
					$deleted[ $component ] = array_map( 'strval', $gone );
				}
			}
		}
		if ( $index ) {
			Catalog::save_index( $state['id'], $index );
		}

		return [
			'format'     => 1,
			'plugin'     => GEMOFFLOAD_VERSION,
			'id'         => $state['id'],
			'prefix'     => self::prefix(),
			'created'    => $state['created'],
			'trigger'    => $state['trigger'],
			'components' => $state['components'],
			'type'       => $state['parent'] ? 'incremental' : 'full',
			'parent'     => $state['parent'],
			'encrypted'  => $state['encrypt'],
			'site'       => [
				'home'        => home_url(),
				'siteurl'     => site_url(),
				'abspath'     => untrailingslashit( wp_normalize_path( ABSPATH ) ),
				'prefix'      => $wpdb->base_prefix,
				'multisite'   => is_multisite(),
				'wp'          => $wp_version,
				'php'         => PHP_VERSION,
				'mysql'       => $wpdb->db_version(),
			],
			'files'      => $files,
			'database'   => $state['db'] ? [
				'rows'   => $state['db']['rows'],
				'counts' => $state['db']['counts'],
				'views'  => $state['db']['views'],
			] : null,
			'deleted'    => $deleted,
			'stats'      => $stats,
		];
	}

	/** The manifest goes up last: a backup without one is not complete. */
	private static function finalize( array &$state, string $dir ): void {
		$manifest = self::manifest( $state, $dir );
		$name     = 'manifest.json';
		file_put_contents( "{$dir}/{$name}", wp_json_encode( $manifest ) );
		if ( $state['encrypt'] ) {
			$seal = [];
			Crypto::encrypt_step( "{$dir}/{$name}", "{$dir}/{$name}" . Crypto::SUFFIX, Config::passphrase(), $seal, microtime( true ) + 60 );
			$name .= Crypto::SUFFIX;
		}
		$ok = [];
		foreach ( $state['ok'] as $id ) {
			try {
				$destination = Registry::make( $id );
				$upload      = [];
				$remote      = self::remote_name( self::prefix(), $state['id'], $name );
				while ( ! $destination->upload_step( "{$dir}/{$name}", $remote, $upload, microtime( true ) + 60 ) ) {
					continue;
				}
				$ok[] = $id;
			} catch ( \Throwable $e ) {
				$state['failed'][ $id ] = $e->getMessage();
				Workspace::log( $state['id'], "Manifest upload to {$id} failed: " . $e->getMessage() );
			}
		}
		if ( ! $ok ) {
			self::fail( $state, implode( ' ', $state['failed'] ) );
			return;
		}

		Catalog::put( [
			'id'           => $state['id'],
			'manifest'     => $manifest,
			'destinations' => $ok,
			'failed'       => $state['failed'],
			'trusted'      => true,
			'finished'     => microtime( true ),
		] );
		$lost    = (int) $manifest['stats']['lost'];
		$message = implode( ' ', $state['failed'] );
		if ( $lost ) {
			$message = trim( $message . ' ' . sprintf(
				/* translators: %d: number of files */
				_n( '%d file was left out because it is missing from cloud storage. The log names it.', '%d files were left out because they are missing from cloud storage. The log names them.', $lost, 'gemoffload' ),
				$lost
			) );
		}
		Workspace::log( $state['id'], 'Finished.' );
		Workspace::remove_tree( $dir );
		Workspace::forget( self::STATE );
		self::record( $state, ( $state['failed'] || $lost ) ? 'partial' : 'ok', $message );
		// Not during a restore: it must not delete what it is restoring.
		if ( 'pre-restore' !== $state['trigger'] ) {
			Catalog::apply_retention( $state['id'] );
		}
	}

	public static function fail( array $state, string $message, string $status = 'failed' ): void {
		Workspace::log( $state['id'], ucfirst( $status ) . ': ' . $message );
		// Half a backup is no use at a destination.
		$names = array_map( function ( $file ) use ( $state ) {
			return self::remote_name( self::prefix(), $state['id'], $file['name'] );
		}, $state['files'] );
		$touched = array_slice( $state['destinations'], 0, (int) $state['upload']['d'] + 1 );
		if ( 'upload' === $state['phase'] || 'finalize' === $state['phase'] ) {
			foreach ( $touched as $id ) {
				try {
					Registry::make( $id )->delete( $names );
				} catch ( \Throwable $e ) {
					Workspace::log( $state['id'], "Could not clean up at {$id}: " . $e->getMessage() );
				}
			}
		}
		Workspace::remove_tree( Workspace::base() . '/work/' . $state['id'] );
		Workspace::forget( self::STATE );
		Workspace::forget( 'cancel' );
		self::record( $state, $status, $message );
	}

	private static function record( array $state, string $status, string $message ): void {
		$result = [
			'id'          => $state['id'],
			'status'      => $status,
			'message'     => $message,
			'trigger'     => $state['trigger'],
			'finished_at' => time(),
		];
		Workspace::write( 'last', $result );
		Notifier::backup_finished( $result );

		/**
		 * Fires when a backup ends: ok, partial, failed or cancelled.
		 *
		 * @param array $result id, status, message, trigger, finished_at.
		 */
		do_action( 'gemoffload/backups/finished', $result );
	}
}
