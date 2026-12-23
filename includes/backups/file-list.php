<?php
namespace GemOffload\Backups;

use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What each component covers on disk, and a resumable walk that lists it.
 * Links are never followed, and the backup folders themselves are left out.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- streaming list files.
 */
final class FileList {

	const FILE_COMPONENTS = [ 'plugins', 'themes', 'uploads', 'others', 'core', 'config', Documents::COMPONENT ];

	public static function root( string $component ): string {
		switch ( $component ) {
			case 'plugins':
				return wp_normalize_path( WP_PLUGIN_DIR );
			case 'themes':
				return wp_normalize_path( get_theme_root() );
			case 'uploads':
				return wp_normalize_path( wp_get_upload_dir()['basedir'] );
			case 'others':
				return wp_normalize_path( WP_CONTENT_DIR );
			case Documents::COMPONENT:
				return Documents::dir();
			default:
				return untrailingslashit( wp_normalize_path( ABSPATH ) );
		}
	}

	/** Folders another component, or this feature, already owns. */
	private static function skipped_dirs( string $component ): array {
		// Caches other plugins rebuild: the uploads one is left out by name here, not by
		// a pattern that would match a folder called cache anywhere in plugin code.
		$skip = [ Workspace::base(), self::root( 'uploads' ) . '/gemoffload-tmp', self::root( 'uploads' ) . '/cache' ];
		foreach ( (array) Config::get()['destinations'] as $row ) {
			if ( 'local' === $row['type'] && ! empty( $row['settings']['path'] ) ) {
				$skip[] = untrailingslashit( wp_normalize_path( $row['settings']['path'] ) );
			}
		}
		if ( 'others' === $component ) {
			$content = self::root( 'others' );
			$skip    = array_merge( $skip, [ self::root( 'plugins' ), self::root( 'themes' ), self::root( 'uploads' ), $content . '/cache', $content . '/upgrade', $content . '/upgrade-temp-backup' ] );
		}
		return $skip;
	}

	/** First folders (or files) the walk starts from. */
	private static function seeds( string $component ): array {
		if ( 'core' === $component ) {
			$seeds = [ 'wp-admin', 'wp-includes' ];
			foreach ( (array) glob( self::root( 'core' ) . '/*.php' ) as $file ) {
				if ( 'wp-config.php' !== basename( $file ) ) {
					$seeds[] = basename( $file );
				}
			}
			return $seeds;
		}
		if ( 'config' === $component ) {
			return [ 'wp-config.php', '.htaccess' ];
		}
		if ( Documents::COMPONENT === $component ) {
			// The files themselves, never whatever else is in the folder.
			return Documents::names();
		}
		return [ '' ];
	}

	private static function excluded( string $relative, string $component ): bool {
		if ( 'core' === $component || 'config' === $component ) {
			return false;
		}
		foreach ( (array) Config::get()['exclude'] as $pattern ) {
			// A leading "/" ties the pattern to the top of the component: "/cache"
			// is its own cache folder, not every folder called cache. Plugin and
			// theme code often has one (includes/cache, vendor/psr/cache).
			if ( '/' === substr( $pattern, 0, 1 ) ) {
				if ( fnmatch( ltrim( $pattern, '/' ), $relative ) ) {
					return true;
				}
				continue;
			}
			if ( fnmatch( $pattern, basename( $relative ) ) || fnmatch( $pattern, $relative ) ) {
				return true;
			}
		}
		// Other backup plugins' archives would double every backup.
		return 'others' === $component && preg_match( '#^(updraft|ai1wm-backups|backups-dup|backupbuddy_backups|gemoffload-backups-[a-f0-9]+|gemoffload-restore-[a-z0-9]+)(/|$)#', $relative );
	}

	public static function start( string $component ): array {
		return [
			'stack'  => self::seeds( $component ),
			'files'  => 0,
			'bytes'  => 0,
			'size'   => 0,
			'cloud'  => 0,
			'cursor' => 0,
		];
	}

	/**
	 * Append [path, size, mtime] lines to $list until done or out of time.
	 */
	public static function scan_step( string $component, string $list, array &$state, float $deadline ): bool {
		Workspace::resume_file( $list, (int) $state['size'] );
		$out = fopen( $list, 'ab' );
		if ( ! $out ) {
			throw new BackupException( __( 'Could not write the file list.', 'gemoffload' ) );
		}
		$root = self::root( $component );
		$skip = array_flip( self::skipped_dirs( $component ) );

		while ( $state['stack'] && microtime( true ) < $deadline ) {
			$relative = array_pop( $state['stack'] );
			$path     = '' === $relative ? $root : $root . '/' . $relative;

			// wp-config.php may sit one level above the WordPress folder.
			if ( 'config' === $component && 'wp-config.php' === $relative && ! file_exists( $path ) ) {
				$path = dirname( $root ) . '/wp-config.php';
			}
			if ( is_link( $path ) && '' !== $relative ) {
				continue;
			}
			if ( is_file( $path ) ) {
				self::add( $out, $state, $relative, (int) filesize( $path ), (int) filemtime( $path ) );
				continue;
			}
			if ( ! is_dir( $path ) ) {
				continue;
			}
			$entries = scandir( $path );
			if ( false === $entries ) {
				throw new BackupException( sprintf( /* translators: %s: folder */ __( 'Could not read the folder %s.', 'gemoffload' ), $path ) );
			}
			foreach ( array_reverse( $entries ) as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$child = '' === $relative ? $entry : $relative . '/' . $entry;
				if ( isset( $skip[ $root . '/' . $child ] ) || self::excluded( $child, $component ) ) {
					continue;
				}
				$state['stack'][] = $child;
			}
		}

		// Media removed from this server still belongs in the backup.
		if ( ! $state['stack'] && 'uploads' === $component && Config::get()['include_offloaded'] ) {
			while ( microtime( true ) < $deadline ) {
				$items = ItemRepository::where_local_removed( 200, (int) $state['cursor'] );
				if ( ! $items ) {
					$state['cursor'] = -1;
					break;
				}
				foreach ( $items as $item ) {
					$state['cursor'] = $item->id;
					$relative        = \GemOffload\Keys::relative_to_uploads( $item->local_path );
					if ( '' !== $relative && ! file_exists( $item->local_path ) ) {
						self::add( $out, $state, $relative, (int) $item->size_bytes, (int) strtotime( $item->updated_at . ' UTC' ), $item->id );
						++$state['cloud'];
					}
				}
			}
		}

		fclose( $out );
		clearstatcache( true, $list );
		$state['size'] = filesize( $list );

		return ! $state['stack'] && ( 'uploads' !== $component || ! Config::get()['include_offloaded'] || -1 === $state['cursor'] );
	}

	private static function add( $out, array &$state, string $path, int $size, int $mtime, int $item = 0 ): void {
		$line = wp_json_encode( $item ? [ $path, $size, $mtime, $item ] : [ $path, $size, $mtime ] );
		if ( false === $line ) {
			// A name that is not valid UTF-8.
			$line = wp_json_encode( [ base64_encode( $path ), $size, $mtime, $item, 1 ] );
		}
		fwrite( $out, $line . "\n" );
		++$state['files'];
		$state['bytes'] += $size;
	}

	/**
	 * @return array{0:string,1:int,2:int,3:int} path, size, mtime, offloaded item ID
	 */
	public static function parse( string $line ): array {
		$row = json_decode( $line, true );
		if ( ! empty( $row[4] ) ) {
			$row[0] = (string) base64_decode( $row[0] );
		}
		return [ (string) $row[0], (int) $row[1], (int) $row[2], (int) ( $row[3] ?? 0 ) ];
	}
}
