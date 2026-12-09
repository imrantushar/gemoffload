<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replace a site's old addresses with its new ones, keeping serialized data
 * valid. The serialized text is rewritten token by token and never
 * unserialized, so no stored object is ever instantiated.
 */
final class SearchReplace {

	/**
	 * The strings to change when a backup moves to another address or folder.
	 *
	 * @return array<string,string>
	 */
	public static function pairs( array $from, array $to ): array {
		$pairs = [];
		$add   = function ( string $old, string $new ) use ( &$pairs ) {
			$old = rtrim( $old, '/' );
			$new = rtrim( $new, '/' );
			if ( '' === $old || $old === $new || strlen( $old ) < 5 ) {
				return;
			}
			$pairs[ $old ] = $new;
			$pairs[ str_replace( '/', '\\/', $old ) ] = str_replace( '/', '\\/', $new );
			$pairs[ rawurlencode( $old ) ]            = rawurlencode( $new );
		};
		foreach ( [ 'siteurl', 'home', 'abspath' ] as $key ) {
			$add( (string) ( $from[ $key ] ?? '' ), (string) ( $to[ $key ] ?? '' ) );
		}
		// The same address stored with the other scheme.
		foreach ( [ 'siteurl', 'home' ] as $key ) {
			$old   = (string) ( $from[ $key ] ?? '' );
			$new   = (string) ( $to[ $key ] ?? '' );
			$other = 0 === strpos( $old, 'https://' ) ? 'http://' . substr( $old, 8 ) : 'https://' . substr( $old, 7 );
			if ( preg_replace( '#^https?:#', '', $old ) !== preg_replace( '#^https?:#', '', $new ) ) {
				$add( $other, $new );
			}
		}
		return $pairs;
	}

	public static function value( string $value, array $pairs ): string {
		if ( is_serialized( $value ) ) {
			$position = 0;
			$out      = self::token( $value, $position, $pairs, 0 );
			if ( null !== $out && strlen( $value ) === $position ) {
				return $out;
			}
			// Looks serialized but doesn't parse: left alone rather than broken.
			return $value;
		}
		return strtr( $value, $pairs );
	}

	/** One serialized value starting at $p, rewritten; null if malformed. */
	private static function token( string $s, int &$p, array $pairs, int $depth ): ?string {
		if ( $depth > 200 || ! isset( $s[ $p ] ) ) {
			return null;
		}
		$type = $s[ $p ];
		if ( 'N' === $type && 'N;' === substr( $s, $p, 2 ) ) {
			$p += 2;
			return 'N;';
		}
		if ( false !== strpos( 'bidrR', $type ) ) {
			if ( ! preg_match( '/\G[bidrR]:[^;]*;/', $s, $m, 0, $p ) ) {
				return null;
			}
			$p += strlen( $m[0] );
			return $m[0];
		}
		if ( 's' === $type || 'E' === $type ) {
			if ( ! preg_match( '/\G[sE]:(\d+):"/', $s, $m, 0, $p ) ) {
				return null;
			}
			$start = $p + strlen( $m[0] );
			$text  = (string) substr( $s, $start, (int) $m[1] );
			if ( strlen( $text ) !== (int) $m[1] || '";' !== substr( $s, $start + (int) $m[1], 2 ) ) {
				return null;
			}
			$p = $start + (int) $m[1] + 2;
			if ( 's' === $type ) {
				$text = self::value( $text, $pairs );
			}
			return $type . ':' . strlen( $text ) . ':"' . $text . '";';
		}
		if ( 'a' === $type || 'O' === $type ) {
			$pattern = 'a' === $type ? '/\Ga:(\d+):\{/' : '/\GO:\d+:"[^"]*":(\d+):\{/';
			if ( ! preg_match( $pattern, $s, $m, 0, $p ) ) {
				return null;
			}
			$out = $m[0];
			$p  += strlen( $m[0] );
			for ( $i = 0; $i < 2 * (int) $m[1]; $i++ ) {
				// Keys keep their text: renaming one would change what code looks up.
				$item = self::token( $s, $p, 0 === $i % 2 ? [] : $pairs, $depth + 1 );
				if ( null === $item ) {
					return null;
				}
				$out .= $item;
			}
			if ( ! isset( $s[ $p ] ) || '}' !== $s[ $p ] ) {
				return null;
			}
			++$p;
			return $out . '}';
		}
		if ( 'C' === $type && preg_match( '/\GC:\d+:"[^"]*":(\d+):\{/', $s, $m, 0, $p ) ) {
			// Custom serialization: its inner format is unknown, so it is kept.
			$length = strlen( $m[0] ) + (int) $m[1] + 1;
			$out    = substr( $s, $p, $length );
			$p     += $length;
			return $out;
		}
		return null;
	}
}
