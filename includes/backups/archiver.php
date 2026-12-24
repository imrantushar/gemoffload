<?php
namespace GemOffload\Backups;

use GemOffload\Http\StorageException;
use GemOffload\Items\ItemRepository;
use GemOffload\Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Packs one component's file list into tar.gz parts, resuming inside a file
 * when a slice ends. Incremental runs pack only files that differ from the
 * parent backup's index.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- streaming large files.
 */
final class Archiver {

	const CHUNK = 1048576;

	public static function start(): array {
		return [
			'offset' => 0,
			'file'   => null,
			'done'   => 0,
			'part'   => 1,
			'size'   => 0,
			'in'     => 0,
			'parts'  => [],
			'index'  => 0,
			'missed' => 0,
			'lost'   => 0,
		];
	}

	/**
	 * @param array<string,array>|null $parent Parent index (path => [size, mtime]) for incremental runs.
	 * @return bool True when every listed file is packed.
	 */
	public static function step( string $component, string $dir, array &$state, ?array $parent, string $job_id, float $deadline ): bool {
		$list  = $dir . '/' . $component . '.list';
		$root  = FileList::root( $component );
		$split = (int) Config::get()['split_mb'] * MB_IN_BYTES;
		$in    = fopen( $list, 'rb' );
		if ( ! $in ) {
			throw new BackupException( __( 'The file list is missing.', 'gemoffload' ) );
		}
		fseek( $in, $state['offset'] );

		$gz    = null;
		$part  = '';
		$open  = function () use ( &$gz, &$part, &$state, $dir, $component ) {
			$part = sprintf( '%s/%s.part%03d.tar.gz', $dir, $component, $state['part'] );
			Workspace::resume_file( $part, (int) $state['size'] );
			$gz = gzopen( $part, 'ab5' );
			if ( ! $gz ) {
				throw new BackupException( __( 'Could not write an archive.', 'gemoffload' ) );
			}
		};
		$write = function ( string $data ) use ( &$gz, &$state ) {
			if ( '' !== $data && gzwrite( $gz, $data ) !== strlen( $data ) ) {
				throw new BackupException( __( 'Could not write to disk. Check free disk space.', 'gemoffload' ) );
			}
			$state['in'] += strlen( $data );
		};
		$close = function () use ( &$gz, &$part, &$state ) {
			if ( $gz ) {
				gzclose( $gz );
				$gz = null;
				clearstatcache( true, $part );
				$state['size'] = filesize( $part );
			}
		};
		$finish_part = function () use ( &$open, &$close, &$write, &$gz, &$state, $component ) {
			if ( ! $gz ) {
				$open();
			}
			$write( Tar::end() );
			$close();
			$state['parts'][] = sprintf( '%s.part%03d.tar.gz', $component, $state['part'] );
			++$state['part'];
			$state['size'] = 0;
			$state['in']   = 0;
		};

		try {
			while ( microtime( true ) < $deadline ) {
				$position = ftell( $in );
				$line     = fgets( $in );
				if ( false === $line ) {
					if ( $state['in'] > 0 ) {
						$finish_part();
					}
					return true;
				}
				list( $relative, $size, $mtime, $item_id ) = FileList::parse( $line );

				if ( null !== $parent && isset( $parent[ $relative ] ) && $parent[ $relative ][0] === $size && $parent[ $relative ][1] === $mtime ) {
					$state['offset'] = ftell( $in );
					continue;
				}

				$source = self::source( $component, $root, $relative, $item_id, $dir );
				if ( null === $state['file'] ) {
					if ( null === $source || ! is_readable( $source ) ) {
						if ( $item_id ) {
							// Offloaded, and the object is gone from storage: nothing to pack, and no way to get it back from here.
							Workspace::log( $job_id, "Skipped, missing from cloud storage: {$component}/{$relative}" );
							$state['lost'] = (int) ( $state['lost'] ?? 0 ) + 1;
						} else {
							Workspace::log( $job_id, "Skipped, no longer readable: {$component}/{$relative}" );
						}
						++$state['missed'];
						$state['offset'] = ftell( $in );
						continue;
					}
					// The size on disk now; the header promises exactly this many bytes.
					clearstatcache( true, $source );
					$state['file'] = (int) filesize( $source );
					$state['done'] = 0;
					if ( ! $gz ) {
						$open();
					}
					$write( Tar::header( $relative, $state['file'], $mtime ) );
				} elseif ( ! $gz ) {
					$open();
				}

				$handle = $source ? @fopen( $source, 'rb' ) : false;
				if ( $handle ) {
					fseek( $handle, $state['done'] );
				}
				while ( $state['done'] < $state['file'] ) {
					$want = (int) min( self::CHUNK, $state['file'] - $state['done'] );
					$data = $handle ? (string) fread( $handle, $want ) : '';
					if ( strlen( $data ) < $want ) {
						Workspace::log( $job_id, "Changed while being read, padded: {$component}/{$relative}" );
						$data = str_pad( $data, $want, "\0" );
					}
					$write( $data );
					$state['done'] += $want;
					if ( microtime( true ) >= $deadline && $state['done'] < $state['file'] ) {
						break;
					}
				}
				if ( $handle ) {
					fclose( $handle );
				}

				if ( $state['done'] < $state['file'] ) {
					$state['offset'] = $position;
					return false;
				}

				$write( Tar::padding( $state['file'] ) );
				$state['file']   = null;
				$state['offset'] = ftell( $in );
				if ( $item_id && $source ) {
					@unlink( $source );
				}

				// Compressed output can't be measured while open, so split on input.
				if ( $state['in'] >= $split ) {
					$finish_part();
				}
			}
			return false;
		} finally {
			$close();
			fclose( $in );
		}
	}

	/** The path to read, downloading an offloaded file to a temporary copy. Null when there is nothing to read. */
	private static function source( string $component, string $root, string $relative, int $item_id, string $dir ): ?string {
		if ( ! $item_id ) {
			$path = $root . '/' . $relative;
			if ( 'config' === $component && 'wp-config.php' === $relative && ! file_exists( $path ) ) {
				$path = dirname( $root ) . '/wp-config.php';
			}
			return is_file( $path ) && ! is_link( $path ) ? $path : null;
		}
		$temp = $dir . '/cloud-' . $item_id;
		if ( ! file_exists( $temp ) ) {
			$item = ItemRepository::find( $item_id );
			if ( ! Manager::available() ) {
				throw new BackupException( sprintf( /* translators: %s: file */ __( 'The offloaded file %s could not be fetched from storage.', 'gemoffload' ), $relative ) );
			}
			if ( ! $item ) {
				return null;
			}
			try {
				Manager::driver()->get( $item->bucket, $item->object_key, $temp );
			} catch ( StorageException $e ) {
				// Only "no such object" leaves the file out. A bad key, a missing bucket or a timeout still stops the backup.
				if ( StorageException::KIND_NOT_FOUND !== $e->kind() ) {
					throw $e;
				}
				return null;
			}
		}
		return $temp;
	}
}
