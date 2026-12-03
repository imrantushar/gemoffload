<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The standard tar format (ustar, with GNU long names), gzip compressed, so
 * any archive tool can open a backup. Writing appends a new gzip member per
 * slice, which lets a large file span many slices without rewriting.
 */
final class Tar {

	/** Header block(s) for a regular file. */
	public static function header( string $name, int $size, int $mtime ): string {
		$out = '';
		if ( strlen( $name ) > 100 ) {
			$long = $name . "\0";
			$out .= self::block( '././@LongLink', strlen( $long ), 0, 'L' ) . $long . self::padding( strlen( $long ) );
		}
		return $out . self::block( substr( $name, 0, 100 ), $size, $mtime, '0' );
	}

	public static function padding( int $size ): string {
		return str_repeat( "\0", ( 512 - $size % 512 ) % 512 );
	}

	public static function end(): string {
		return str_repeat( "\0", 1024 );
	}

	private static function block( string $name, int $size, int $mtime, string $type ): string {
		// Sizes over 8 GB don't fit in octal; GNU base-256 covers them.
		$size_field = $size < 8589934592 ? sprintf( '%011o', $size ) . "\0" : "\x80\0\0\0" . pack( 'J', $size );

		$head = pack(
			'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
			$name,
			'0000644',
			'0000000',
			'0000000',
			$size_field,
			sprintf( '%011o', max( 0, $mtime ) ),
			'        ',
			$type,
			'',
			'ustar',
			'00',
			'',
			'',
			'',
			'',
			'',
			''
		);
		$sum = array_sum( array_map( 'ord', str_split( $head ) ) );
		return substr_replace( $head, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
	}

	/**
	 * Read the next entry of an open gzip handle, or null at the end.
	 *
	 * @return array{name:string,size:int,mtime:int,type:string}|null
	 * @throws BackupException On a damaged archive.
	 */
	public static function next( $gz ): ?array {
		$long = null;
		while ( true ) {
			$head = self::read( $gz, 512 );
			if ( str_repeat( "\0", 512 ) === $head ) {
				return null;
			}
			$stored = octdec( trim( substr( $head, 148, 8 ), "\0 " ) );
			if ( array_sum( array_map( 'ord', str_split( substr_replace( $head, '        ', 148, 8 ) ) ) ) !== $stored ) {
				throw new BackupException( __( 'The archive is damaged (bad header checksum).', 'gemoffload' ) );
			}
			$raw  = substr( $head, 124, 12 );
			$size = "\x80" === $raw[0] ? unpack( 'J', substr( $raw, 4 ) )[1] : (int) octdec( trim( $raw, "\0 " ) );
			$type = $head[156];
			if ( 'L' === $type ) {
				if ( $size > 8192 ) {
					throw new BackupException( __( 'The archive has an unreasonably long file name.', 'gemoffload' ) );
				}
				$long = rtrim( self::read( $gz, $size ), "\0" );
				self::read( $gz, strlen( self::padding( $size ) ) );
				continue;
			}
			return [
				'name'  => null !== $long ? $long : rtrim( substr( $head, 0, 100 ), "\0" ),
				'size'  => (int) $size,
				'mtime' => (int) octdec( trim( substr( $head, 136, 12 ), "\0 " ) ),
				'type'  => "\0" === $type ? '0' : $type,
			];
		}
	}

	/** Exactly $length bytes, or an error. */
	public static function read( $gz, int $length ): string {
		$data = '';
		while ( strlen( $data ) < $length ) {
			$part = gzread( $gz, $length - strlen( $data ) );
			if ( false === $part || '' === $part ) {
				throw new BackupException( __( 'The archive ends too early.', 'gemoffload' ) );
			}
			$data .= $part;
		}
		return $data;
	}

	/** A relative path that stays inside the folder it is extracted into. */
	public static function safe_name( string $name ): bool {
		if ( '' === $name || '/' === $name[0] || false !== strpos( $name, "\0" ) || false !== strpos( $name, '\\' ) || preg_match( '#^[A-Za-z]:#', $name ) ) {
			return false;
		}
		return ! array_intersect( [ '..', '.', '' ], explode( '/', $name ) );
	}
}
