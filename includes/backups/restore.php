<?php
namespace GemOffload\Backups;

use GemOffload\Backups\Destinations\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Restores a backup, or only verifies it, a slice at a time:
 *
 *   fetch    download every file needed and check its checksum
 *   open     decrypt
 *   inspect  read every archive to the end (verification stops here)
 *   safety   back up the current database
 *   database load into temporary tables and check the row counts
 *   rewrite  change addresses and prefix for a moved site
 *   extract  unpack files into a staging folder
 *   apply    swap files and tables in
 *
 * Nothing live changes before "apply". The state is a file, so it survives the
 * database being replaced.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.ExceptionNotEscaped
 */
final class Restore {

	const STATE = 'restore';

	public static function state(): ?array {
		return Workspace::read( self::STATE );
	}

	public static function running(): bool {
		$state = self::state();
		return $state && 'running' === $state['status'] && time() - (int) $state['touched'] <= Gate::IDLE_LIMIT;
	}

	public static function check_token( string $token ): bool {
		$state = self::state();
		return $state && '' !== $token && hash_equals( (string) $state['token'], hash( 'sha256', $token ) );
	}

	/** What the screen may see. */
	public static function for_display(): ?array {
		$s = self::state();
		if ( ! $s ) {
			return null;
		}
		return [
			'id'       => $s['id'],
			'status'   => $s['status'],
			'phase'    => $s['phase'],
			'verify'   => $s['verify'],
			'message'  => $s['message'],
			'warnings' => $s['warnings'],
			'progress' => [
				'file'  => min( $s['cursor'] + 1, count( $s['plan'] ) ),
				'files' => count( $s['plan'] ),
			],
		];
	}

	/**
	 * @param array $args id, components, destination, passphrase, verify, safety, allow_unverified.
	 * @return array{token:string}
	 * @throws BackupException
	 */
	public static function start( array $args ): array {
		if ( self::running() ) {
			throw new BackupException( __( 'A restore is already running.', 'gemoffload' ) );
		}
		if ( Job::current() ) {
			throw new BackupException( __( 'Wait for the running backup, or cancel it.', 'gemoffload' ) );
		}
		if ( is_multisite() && ! is_main_site() ) {
			throw new BackupException( __( 'Restore from the main site.', 'gemoffload' ) );
		}
		$chain = Catalog::chain( (string) $args['id'] );
		if ( ! $chain ) {
			throw new BackupException( __( 'This backup, or one it builds on, is not in the list. Rescan the destinations.', 'gemoffload' ) );
		}
		$target     = end( $chain )['manifest'];
		$verify     = ! empty( $args['verify'] );
		$components = ! empty( $args['components'] ) ? array_values( array_intersect( $target['components'], $args['components'] ) ) : $target['components'];
		if ( ! $components ) {
			throw new BackupException( __( 'This backup holds none of the chosen parts.', 'gemoffload' ) );
		}
		if ( is_multisite() !== (bool) $target['site']['multisite'] && ! $verify ) {
			throw new BackupException( __( 'A network backup restores only on a network, and a single site backup only on a single site.', 'gemoffload' ) );
		}

		$plan      = [];
		$encrypted = false;
		foreach ( $chain as $entry ) {
			$m        = $entry['manifest'];
			$unproven = empty( $entry['trusted'] ) || ( Config::encrypting() && ! $m['encrypted'] );
			if ( ! $verify && $unproven && empty( $args['allow_unverified'] ) ) {
				throw new BackupException( __( 'This backup was found in storage without encryption, so there is no proof it was not changed. Restoring it runs its files on your site: allow it only if you trust that storage.', 'gemoffload' ) );
			}
			$destination = ! empty( $args['destination'] ) && in_array( $args['destination'], $entry['destinations'], true ) ? $args['destination'] : $entry['destinations'][0];
			foreach ( $m['files'] as $file ) {
				$wanted = 'database' === $file['component'] ? $m['id'] === $target['id'] : true;
				if ( $wanted && in_array( $file['component'], $components, true ) ) {
					$plan[]    = $file + [
						'backup'      => $m['id'],
						'destination' => $destination,
					];
					$encrypted = $encrypted || $m['encrypted'];
				}
			}
		}
		if ( empty( $args['verify'] ) && in_array( Documents::COMPONENT, $components, true ) && ! Documents::restorable() ) {
			throw new BackupException( sprintf( /* translators: %s: folder */ __( 'The folder for customer documents, %s, can\'t be written. Make it writable, or restore without the documents.', 'gemoffload' ), Documents::dir() ) );
		}
		if ( ! $plan ) {
			throw new BackupException( __( 'There is nothing to restore for the chosen parts.', 'gemoffload' ) );
		}
		$passphrase = (string) ( $args['passphrase'] ?? '' );
		$passphrase = '' !== $passphrase ? $passphrase : Config::passphrase();
		if ( $encrypted && '' === $passphrase ) {
			throw new BackupException( __( 'Enter the passphrase this backup was encrypted with.', 'gemoffload' ) );
		}

		self::clean();
		$token = wp_generate_password( 48, false );
		Workspace::write( self::STATE, [
			'id'         => $target['id'],
			'status'     => 'running',
			'phase'      => 'fetch',
			'token'      => hash( 'sha256', $token ),
			'run'        => 'r' . strtolower( wp_generate_password( 10, false ) ),
			'verify'     => $verify,
			'safety'     => ! isset( $args['safety'] ) || ! empty( $args['safety'] ),
			// Sealed with this site's key, so it isn't on disk in the clear.
			'passphrase' => $encrypted ? \GemOffload\Security\Vault::encrypt( $passphrase ) : '',
			'components' => $components,
			'plan'       => $plan,
			'chain'      => array_column( array_column( $chain, 'manifest' ), 'id' ),
			'manifest'   => $target,
			'deleted'    => array_map( function ( $e ) {
				return [
					'id'      => $e['manifest']['id'],
					'deleted' => $e['manifest']['deleted'],
				];
			}, $chain ),
			'current'    => [
				'home'    => home_url(),
				'siteurl' => site_url(),
				'abspath' => untrailingslashit( wp_normalize_path( ABSPATH ) ),
			],
			'cursor'     => 0,
			'work'       => [],
			'db'         => null,
			'busy'       => false,
			'closed'     => false,
			'warnings'   => [],
			'message'    => '',
			'touched'    => time(),
		] );
		Workspace::log( 'restore-' . $target['id'], ( $verify ? 'Verification' : 'Restore' ) . ' started: ' . implode( ', ', $components ) );
		return [ 'token' => $token ];
	}

	private static function dir( array $state, string $sub = '' ): string {
		return Workspace::dir( 'restore/' . $state['run'] . ( '' !== $sub ? '/' . $sub : '' ) );
	}

	/** Run one slice. */
	public static function step(): ?array {
		Workspace::locked( 'restore', function () {
			$state = self::state();
			if ( ! $state || 'running' !== $state['status'] ) {
				return;
			}
			ignore_user_abort( true );
			// The database load can't repeat statements, so a slice that died starts it again.
			if ( $state['busy'] && in_array( $state['phase'], [ 'database', 'rewrite' ], true ) ) {
				DbImporter::discard( (array) $state['db'] );
				$state['phase'] = 'database';
				$state['db']    = null;
				$state['work']  = [];
				Workspace::log( 'restore-' . $state['id'], 'The last slice stopped part-way; loading the database again.' );
			}
			if ( $state['busy'] && 'apply' === $state['phase'] ) {
				self::fail( $state, __( 'The server stopped while swapping data in. Check the site; replaced files are kept in the restore folder.', 'gemoffload' ) );
				return;
			}
			$state['crashes'] = $state['busy'] ? (int) ( $state['crashes'] ?? 0 ) + 1 : 0;
			if ( $state['crashes'] > 5 ) {
				self::fail( $state, __( 'The restore kept stopping part-way. The server may be running out of memory or time.', 'gemoffload' ) );
				return;
			}
			$state['busy']    = true;
			$state['touched'] = time();
			Workspace::write( self::STATE, $state );

			$deadline = Workspace::deadline();
			try {
				do {
					if ( self::advance( $state, $deadline ) ) {
						return;
					}
					$state['touched'] = time();
					Workspace::write( self::STATE, $state );
				} while ( microtime( true ) < $deadline );
				$state['busy'] = false;
				Workspace::write( self::STATE, $state );
			} catch ( \Throwable $e ) {
				self::fail( self::state() ?: $state, $e->getMessage() );
			}
		} );
		return self::for_display();
	}

	private static function passphrase( array $state ): string {
		return '' === $state['passphrase'] ? '' : (string) \GemOffload\Security\Vault::decrypt( $state['passphrase'] );
	}

	private static function local( array $state, array $file ): string {
		return self::dir( $state, 'files/' . $file['backup'] ) . '/' . $file['name'];
	}

	private static function plain( array $state, array $file ): string {
		$path = self::local( $state, $file );
		return Crypto::SUFFIX === substr( $path, -4 ) ? substr( $path, 0, -4 ) : $path;
	}

	private static function next_phase( array &$state, string $phase ): void {
		$state['phase']  = $phase;
		$state['cursor'] = 0;
		$state['work']   = [];
		Workspace::log( 'restore-' . $state['id'], 'Phase: ' . $phase );
	}

	private static function advance( array &$state, float $deadline ): bool {
		$plan = $state['plan'];
		switch ( $state['phase'] ) {
			case 'fetch':
				if ( $state['cursor'] >= count( $plan ) ) {
					self::next_phase( $state, 'open' );
					return false;
				}
				$file = $plan[ $state['cursor'] ];
				$path = self::local( $state, $file );
				if ( Registry::make( $file['destination'] )->download_step( $file['remote'], $path, $state['work'], $deadline ) ) {
					if ( hash_file( 'sha256', $path ) !== $file['sha256'] ) {
						throw new BackupException( sprintf( __( '%s does not match its checksum: it is damaged or was changed. Nothing was changed on this site.', 'gemoffload' ), $file['remote'] ) );
					}
					$state['work'] = [];
					++$state['cursor'];
				}
				return false;

			case 'open':
				if ( $state['cursor'] >= count( $plan ) ) {
					self::next_phase( $state, 'inspect' );
					return false;
				}
				$file = $plan[ $state['cursor'] ];
				if ( Crypto::SUFFIX === substr( $file['name'], -4 ) ) {
					if ( ! Crypto::decrypt_step( self::local( $state, $file ), self::plain( $state, $file ), self::passphrase( $state ), $state['work'], $deadline ) ) {
						return false;
					}
				}
				$state['work'] = [];
				++$state['cursor'];
				return false;

			case 'inspect':
				if ( $state['cursor'] >= count( $plan ) ) {
					if ( $state['verify'] ) {
						self::done( $state, __( 'Verified: every file is present, unchanged and readable.', 'gemoffload' ) );
						return true;
					}
					// From here on the site is closed to others.
					$state['closed'] = true;
					self::next_phase( $state, 'safety' );
					return false;
				}
				self::inspect( self::plain( $state, $plan[ $state['cursor'] ] ), $plan[ $state['cursor'] ] );
				++$state['cursor'];
				return false;

			case 'safety':
				if ( $state['safety'] && in_array( 'database', $state['components'], true ) ) {
					if ( empty( $state['work']['started'] ) ) {
						$job = Job::create( [
							'components'   => [ 'database' ],
							'destinations' => [ '_local' ],
							'trigger'      => 'pre-restore',
						] );
						$state['work'] = [
							'started' => true,
							'id'      => $job['id'],
						];
						return false;
					}
					if ( Job::step() ) {
						return false;
					}
					if ( ! Catalog::get( $state['work']['id'] ) ) {
						throw new BackupException( __( 'The safety backup of the current database failed, so nothing was restored. Free up disk space, or restore without the safety backup.', 'gemoffload' ) );
					}
				}
				self::next_phase( $state, 'database' );
				return false;

			case 'database':
				$files = array_values( array_filter( $plan, function ( $f ) {
					return 'database' === $f['component'];
				} ) );
				if ( ! $files ) {
					self::next_phase( $state, 'extract' );
					return false;
				}
				if ( null === $state['db'] ) {
					$state['db'] = DbImporter::start( $state['manifest']['site']['prefix'] );
					Workspace::write( self::STATE, $state );
				}
				try {
					$loaded = DbImporter::step( self::plain( $state, $files[0] ), $state['db'], $deadline );
					if ( $loaded ) {
						DbImporter::verify( $state['db'], $state['manifest']['database'] );
						self::next_phase( $state, 'rewrite' );
					}
				} catch ( BackupException $e ) {
					DbImporter::discard( $state['db'] );
					throw $e;
				}
				return false;

			case 'rewrite':
				$pairs = SearchReplace::pairs( $state['manifest']['site'], $state['current'] );
				if ( empty( $state['work'] ) ) {
					$state['work'] = [
						't'    => 0,
						'last' => null,
					];
				}
				if ( DbImporter::rewrite_step( $state['db'], $pairs, $state['work'], $deadline ) ) {
					self::next_phase( $state, 'extract' );
				}
				return false;

			case 'extract':
				$files = array_values( array_filter( $plan, function ( $f ) {
					return 'database' !== $f['component'];
				} ) );
				if ( $state['cursor'] >= count( $files ) ) {
					self::apply_deletions( $state );
					self::next_phase( $state, 'apply' );
					return false;
				}
				$file = $files[ $state['cursor'] ];
				if ( self::extract_step( self::plain( $state, $file ), self::dir( $state, 'staging/' . $file['component'] ), $state['work'], $deadline ) ) {
					$state['work'] = [];
					++$state['cursor'];
				}
				return false;

			default:
				self::apply( $state );
				return true;
		}
	}

	private static function inspect( string $path, array $file ): void {
		$gz = gzopen( $path, 'rb' );
		if ( ! $gz ) {
			throw new BackupException( sprintf( __( '%s cannot be opened.', 'gemoffload' ), $file['name'] ) );
		}
		try {
			if ( 'database' === $file['component'] ) {
				$tail = '';
				while ( ! gzeof( $gz ) ) {
					$chunk = gzread( $gz, 1048576 );
					if ( false === $chunk || '' === $chunk ) {
						break;
					}
					$tail = substr( $tail . $chunk, -200 );
				}
				if ( DbDumper::FOOTER !== substr( rtrim( $tail ), -strlen( DbDumper::FOOTER ) ) ) {
					throw new BackupException( __( 'The database file is incomplete.', 'gemoffload' ) );
				}
				return;
			}
			while ( $entry = Tar::next( $gz ) ) {
				if ( '0' !== $entry['type'] || ! Tar::safe_name( $entry['name'] ) ) {
					throw new BackupException( sprintf( __( 'The archive contains an unsafe entry: %s', 'gemoffload' ), $entry['name'] ) );
				}
				$left = $entry['size'] + strlen( Tar::padding( $entry['size'] ) );
				while ( $left > 0 ) {
					$left -= strlen( Tar::read( $gz, (int) min( 1048576, $left ) ) );
				}
			}
		} finally {
			gzclose( $gz );
		}
	}

	private static function extract_step( string $archive, string $to, array &$work, float $deadline ): bool {
		$work += [
			'offset' => 0,
			'entry'  => null,
		];
		$gz    = gzopen( $archive, 'rb' );
		if ( ! $gz || 0 !== gzseek( $gz, $work['offset'] ) ) {
			throw new BackupException( __( 'Could not read an archive.', 'gemoffload' ) );
		}
		try {
			while ( true ) {
				if ( null === $work['entry'] ) {
					$entry = Tar::next( $gz );
					if ( ! $entry ) {
						return true;
					}
					if ( '0' !== $entry['type'] || ! Tar::safe_name( $entry['name'] ) ) {
						throw new BackupException( sprintf( __( 'The archive contains an unsafe entry: %s', 'gemoffload' ), $entry['name'] ) );
					}
					$work['entry']  = $entry + [ 'done' => 0 ];
					$work['offset'] = gztell( $gz );
				}
				$entry = $work['entry'];
				$path  = $to . '/' . $entry['name'];
				if ( ! wp_mkdir_p( dirname( $path ) ) ) {
					throw new BackupException( __( 'Could not create a folder while unpacking.', 'gemoffload' ) );
				}
				// A later increment replaces the earlier copy.
				if ( 0 === $entry['done'] && file_exists( $path ) ) {
					unlink( $path );
				}
				Workspace::resume_file( $path, $entry['done'] );
				$out = fopen( $path, 'ab' );
				if ( ! $out ) {
					throw new BackupException( sprintf( __( 'Could not write %s.', 'gemoffload' ), $entry['name'] ) );
				}
				while ( $entry['done'] < $entry['size'] ) {
					$data = Tar::read( $gz, (int) min( 1048576, $entry['size'] - $entry['done'] ) );
					if ( fwrite( $out, $data ) !== strlen( $data ) ) {
						throw new BackupException( __( 'Could not write to disk. Check free disk space.', 'gemoffload' ) );
					}
					$entry['done'] += strlen( $data );
					if ( microtime( true ) > $deadline && $entry['done'] < $entry['size'] ) {
						fclose( $out );
						$work['entry']  = $entry;
						$work['offset'] = gztell( $gz );
						return false;
					}
				}
				fclose( $out );
				if ( $entry['mtime'] ) {
					@touch( $path, $entry['mtime'] );
				}
				$padding = strlen( Tar::padding( $entry['size'] ) );
				if ( $padding ) {
					Tar::read( $gz, $padding );
				}
				$work['entry']  = null;
				$work['offset'] = gztell( $gz );
				if ( microtime( true ) > $deadline ) {
					return false;
				}
			}
		} finally {
			gzclose( $gz );
		}
	}

	/**
	 * Files an increment recorded as removed leave the staging folder, unless a
	 * newer increment brought them back.
	 */
	private static function apply_deletions( array $state ): void {
		$staging = self::dir( $state, 'staging' );
		$packed  = [];
		// Newest first: remember what later archives contain.
		foreach ( array_reverse( $state['deleted'] ) as $step ) {
			foreach ( (array) $step['deleted'] as $component => $paths ) {
				foreach ( (array) $paths as $relative ) {
					if ( Tar::safe_name( (string) $relative ) && empty( $packed[ $component ][ $relative ] ) && is_file( "{$staging}/{$component}/{$relative}" ) ) {
						unlink( "{$staging}/{$component}/{$relative}" );
					}
				}
			}
			foreach ( $state['plan'] as $file ) {
				if ( $file['backup'] !== $step['id'] || 'database' === $file['component'] ) {
					continue;
				}
				$gz = gzopen( self::plain( $state, $file ), 'rb' );
				while ( $gz && ( $entry = Tar::next( $gz ) ) ) {
					$packed[ $file['component'] ][ $entry['name'] ] = true;
					$left = $entry['size'] + strlen( Tar::padding( $entry['size'] ) );
					while ( $left > 0 ) {
						$left -= strlen( Tar::read( $gz, (int) min( 1048576, $left ) ) );
					}
				}
				if ( $gz ) {
					gzclose( $gz );
				}
			}
		}
	}

	/** Swap everything in. */
	private static function apply( array &$state ): void {
		global $wpdb;
		$moves = [];
		try {
			foreach ( [ 'plugins', 'themes', 'uploads', 'others', 'core', Documents::COMPONENT ] as $component ) {
				$staging = Workspace::base() . '/restore/' . $state['run'] . '/staging/' . $component;
				if ( ! in_array( $component, $state['components'], true ) || ! is_dir( $staging ) ) {
					continue;
				}
				$rollback = self::dir( $state, 'rollback/' . $component );
				if ( 'core' === $component || Documents::COMPONENT === $component ) {
					// Added file by file: whatever else is in those folders stays.
					self::merge( $staging, FileList::root( $component ), $rollback, $moves );
				} else {
					// A moved site keeps this server's cache and database drop-ins.
					$moved_site = $state['manifest']['site']['abspath'] !== $state['current']['abspath'] || $state['manifest']['site']['home'] !== $state['current']['home'];
					$skip       = 'others' === $component && $moved_site ? [ 'object-cache.php', 'advanced-cache.php', 'db.php' ] : [];
					self::swap_entries( $component, $staging, FileList::root( $component ), $rollback, $moves, $skip );
				}
			}

			if ( $state['db'] ) {
				$keep = self::snapshot();
				$old  = DbImporter::swap( $state['db'] );
			}
		} catch ( \Throwable $e ) {
			self::undo( $moves );
			if ( $state['db'] ) {
				DbImporter::discard( $state['db'] );
			}
			throw $e;
		}

		if ( $state['db'] ) {
			wp_cache_flush();
			self::reinstate( $keep );
			$state['warnings'] = array_merge( $state['warnings'], DbImporter::finish( $state['db'], $old ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", 'rewrite_rules' ) );
			wp_cache_flush();
		}
		if ( in_array( 'config', $state['components'], true ) ) {
			$state['warnings'][] = sprintf( __( 'wp-config.php and .htaccess were not overwritten. The backed-up copies are in %s.', 'gemoffload' ), 'restore/' . $state['run'] . '/staging/config' );
		}
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset();
		}
		self::done( $state, __( 'Restore complete.', 'gemoffload' ) );

		/** Fires after a restore has replaced data. */
		do_action( 'gemoffload/backups/restored', $state['id'], $state['components'] );
	}

	/** Replace top-level folders and files, keeping what was there. */
	private static function swap_entries( string $component, string $staging, string $root, string $rollback, array &$moves, array $skip = [] ): void {
		$own  = basename( GEMOFFLOAD_ROOT_DIR_PATH );
		$keep = array_merge( $skip, [ basename( Workspace::base() ) ] );
		if ( 'plugins' === $component ) {
			// The plugin doing the restore stays as it is.
			$keep[] = $own;
		}
		if ( 'others' === $component ) {
			$keep = array_merge( $keep, [ basename( FileList::root( 'plugins' ) ), basename( FileList::root( 'themes' ) ), basename( FileList::root( 'uploads' ) ) ] );
		}
		if ( ! wp_mkdir_p( $root ) ) {
			throw new BackupException( sprintf( __( 'Could not create %s.', 'gemoffload' ), $root ) );
		}
		foreach ( array_diff( (array) scandir( $staging ), [ '.', '..' ] ) as $entry ) {
			if ( in_array( $entry, $keep, true ) || 0 === strpos( $entry, 'gemoffload-backups-' ) ) {
				continue;
			}
			$target = $root . '/' . $entry;
			if ( file_exists( $target ) || is_link( $target ) ) {
				self::move( $target, $rollback . '/' . $entry, $moves );
			}
			self::move( $staging . '/' . $entry, $target, $moves );
		}
	}

	/** Core files are overwritten one by one; others in those folders stay. */
	private static function merge( string $from, string $to, string $rollback, array &$moves ): void {
		foreach ( array_diff( (array) scandir( $from ), [ '.', '..' ] ) as $entry ) {
			$source = "{$from}/{$entry}";
			$target = "{$to}/{$entry}";
			if ( is_dir( $source ) ) {
				wp_mkdir_p( $target );
				wp_mkdir_p( "{$rollback}/{$entry}" );
				self::merge( $source, $target, "{$rollback}/{$entry}", $moves );
				continue;
			}
			if ( file_exists( $target ) ) {
				self::move( $target, "{$rollback}/{$entry}", $moves );
			}
			self::move( $source, $target, $moves );
		}
	}

	private static function move( string $from, string $to, array &$moves ): void {
		if ( ! @rename( $from, $to ) ) {
			throw new BackupException( sprintf( __( 'Could not move %s into place. Check file permissions.', 'gemoffload' ), basename( $to ) ) );
		}
		$moves[] = [ $from, $to ];
	}

	private static function undo( array $moves ): void {
		foreach ( array_reverse( $moves ) as $move ) {
			@rename( $move[1], $move[0] );
		}
	}

	/** Settings of this feature and its connection survive the restore. */
	private static function snapshot(): array {
		$keep = [
			'site'    => [],
			'options' => [],
		];
		foreach ( [ Config::OPTION, Catalog::OPTION, Scheduler::OPTION ] as $name ) {
			$keep['site'][ $name ] = get_site_option( $name, null );
		}
		foreach ( [ 'gemoffload_settings', 'gemoffload_credentials' ] as $name ) {
			$keep['options'][ $name ] = get_option( $name, null );
		}
		return $keep;
	}

	private static function reinstate( array $keep ): void {
		foreach ( $keep['site'] as $name => $value ) {
			if ( null !== $value ) {
				update_site_option( $name, $value );
			}
		}
		foreach ( $keep['options'] as $name => $value ) {
			if ( null !== $value ) {
				update_option( $name, $value );
			}
		}
		// The restored database may not have had this plugin switched on.
		$self = plugin_basename( GEMOFFLOAD_PLUGIN_FILE );
		if ( is_multisite() ) {
			$network          = (array) get_site_option( 'active_sitewide_plugins', [] );
			$network[ $self ] = time();
			update_site_option( 'active_sitewide_plugins', $network );
		} else {
			$active = (array) get_option( 'active_plugins', [] );
			if ( ! in_array( $self, $active, true ) ) {
				$active[] = $self;
				update_option( 'active_plugins', $active );
			}
		}
	}

	private static function done( array &$state, string $message ): void {
		$state['status']     = 'done';
		$state['message']    = $message;
		$state['busy']       = false;
		$state['closed']     = false;
		$state['passphrase'] = '';
		$state['touched']    = time();
		Workspace::write( self::STATE, $state );
		Workspace::log( 'restore-' . $state['id'], $message );
		// Replaced files stay until the next restore, in case they are wanted.
		$base = Workspace::base() . '/restore/' . $state['run'];
		Workspace::remove_tree( $base . '/files' );
		// No second copy of identity documents is left inside the website folder.
		Workspace::remove_tree( $base . '/staging/' . Documents::COMPONENT );
		Workspace::remove_tree( $base . '/rollback/' . Documents::COMPONENT );
		if ( ! in_array( 'config', $state['components'], true ) ) {
			Workspace::remove_tree( $base . '/staging' );
		}
	}

	public static function fail( array $state, string $message ): void {
		if ( $state['db'] && 'apply' !== $state['phase'] ) {
			DbImporter::discard( $state['db'] );
		}
		$job = Job::current();
		if ( $job && 'pre-restore' === $job['trigger'] ) {
			Job::fail( $job, $message );
		}
		$state['status']     = 'failed';
		$state['message']    = $message;
		$state['busy']       = false;
		$state['closed']     = false;
		$state['passphrase'] = '';
		$state['touched']    = time();
		Workspace::write( self::STATE, $state );
		Workspace::log( 'restore-' . $state['id'], 'Failed: ' . $message );
		$base = Workspace::base() . '/restore/' . $state['run'];
		Workspace::remove_tree( $base . '/files' );
		Workspace::remove_tree( $base . '/staging' );
	}

	/** Stop a restore that has not started swapping, or clear a finished one. */
	public static function abort(): void {
		Workspace::locked( 'restore', function () {
			$state = self::state();
			if ( $state && 'running' === $state['status'] ) {
				self::fail( $state, __( 'Stopped by an administrator. Nothing was swapped in.', 'gemoffload' ) );
			} else {
				Workspace::forget( self::STATE );
			}
		} );
	}

	/** Remove the previous restore's leftovers. */
	private static function clean(): void {
		$state = self::state();
		if ( $state && $state['db'] && 'done' !== $state['status'] ) {
			DbImporter::discard( $state['db'] );
		}
		Workspace::forget( self::STATE );
		Workspace::remove_tree( Workspace::base() . '/restore' );
	}
}
