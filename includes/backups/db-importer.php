<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads a database backup into temporary tables beside the live ones, checks
 * it, then swaps them in with a single RENAME. Until that moment the site's
 * data is untouched, so a damaged or partial file changes nothing.
 *
 * Only the statements a backup contains are accepted.
 *
 * phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, PluginCheck.Security.DirectDB.UnescapedDBParameter -- replaying a verified dump needs raw statements.
 * phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
 */
final class DbImporter {

	public static function start( string $source_prefix ): array {
		global $wpdb;
		return [
			'offset'  => 0,
			'from'    => $source_prefix,
			'to'      => $wpdb->base_prefix,
			'token'   => strtolower( wp_generate_password( 4, false ) ),
			'map'     => [],
			'created' => [],
			'counts'  => [],
			'later'   => [],
			'footer'  => false,
		];
	}

	public static function run( string $sql ): void {
		global $wpdb;
		if ( ! mysqli_query( $wpdb->dbh, $sql ) ) {
			throw new BackupException( 'Database restore failed: ' . substr( mysqli_error( $wpdb->dbh ), 0, 300 ) );
		}
	}

	private static function session(): void {
		self::run( 'SET NAMES utf8mb4' );
		self::run( 'SET foreign_key_checks = 0' );
		self::run( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
	}

	private static function end_session(): void {
		global $wpdb;
		mysqli_query( $wpdb->dbh, 'SET foreign_key_checks = 1' );
		// Back to the modes WordPress runs with.
		$wpdb->set_sql_mode();
	}

	/** The name a backed-up table will have on this site. */
	private static function target( array $state, string $table ): string {
		if ( 0 !== strpos( $table, $state['from'] ) ) {
			throw new BackupException( "The backup contains a table outside its own prefix: {$table}" );
		}
		return $state['to'] . substr( $table, strlen( $state['from'] ) );
	}

	/** The temporary table a backed-up table is loaded into. */
	private static function temp( array &$state, string $table ): string {
		if ( ! isset( $state['map'][ $table ] ) ) {
			$state['map'][ $table ] = [
				'temp'   => 'gor_' . $state['token'] . '_' . count( $state['map'] ),
				'target' => self::target( $state, $table ),
			];
		}
		return $state['map'][ $table ]['temp'];
	}

	/**
	 * Run statements until the deadline.
	 *
	 * @return bool True when the whole file is loaded.
	 */
	public static function step( string $file, array &$state, float $deadline ): bool {
		$gz = gzopen( $file, 'rb' );
		if ( ! $gz || 0 !== gzseek( $gz, $state['offset'] ) ) {
			throw new BackupException( __( 'Could not read the database file.', 'gemoffload' ) );
		}
		$statement = '';
		$delimiter = ';';
		self::session();
		try {
			while ( false !== ( $line = gzgets( $gz, 1048576 ) ) ) {
				$statement .= $line;
				if ( "\n" !== substr( $line, -1 ) ) {
					continue;
				}
				$trimmed = trim( $statement );
				if ( '' === $trimmed || ( 0 === strpos( $trimmed, '--' ) && ';' === $delimiter ) ) {
					if ( DbDumper::FOOTER === $trimmed ) {
						$state['footer'] = true;
					}
					$statement = '';
				} elseif ( 0 === strpos( $trimmed, 'DELIMITER ' ) ) {
					$delimiter = substr( $trimmed, 10 );
					$statement = '';
				} elseif ( substr( $trimmed, -strlen( $delimiter ) ) === $delimiter ) {
					self::execute( substr( $trimmed, 0, -strlen( $delimiter ) ), $state );
					$statement = '';
				} else {
					continue;
				}
				// Only a point outside a statement and a DELIMITER block can be resumed.
				if ( ';' === $delimiter ) {
					$state['offset'] = gztell( $gz );
					if ( microtime( true ) > $deadline ) {
						return false;
					}
				}
			}
		} finally {
			gzclose( $gz );
			self::end_session();
		}
		if ( ! $state['footer'] || '' !== trim( $statement ) ) {
			throw new BackupException( __( 'The database file is incomplete. Nothing was changed.', 'gemoffload' ) );
		}
		return true;
	}

	private static function execute( string $sql, array &$state ): void {
		global $wpdb;
		$sql  = trim( $sql );
		$name = '`((?:[^`]|``)+)`';

		if ( preg_match( '/^SET (NAMES utf8mb4|foreign_key_checks = [01]|sql_mode = \'NO_AUTO_VALUE_ON_ZERO\')$/', $sql ) ) {
			return;
		}
		if ( preg_match( "/^INSERT INTO {$name} /", $sql, $m ) ) {
			$table = str_replace( '``', '`', $m[1] );
			if ( empty( $state['created'][ $table ] ) ) {
				throw new BackupException( "The backup inserts into a table it does not create: {$table}" );
			}
			self::run( 'INSERT INTO ' . DbDumper::quote( self::temp( $state, $table ) ) . ' ' . substr( $sql, strlen( $m[0] ) ) );
			$state['counts'][ $table ] = ( $state['counts'][ $table ] ?? 0 ) + mysqli_affected_rows( $wpdb->dbh );
			return;
		}
		if ( preg_match( "/^DROP TABLE IF EXISTS {$name}$/", $sql, $m ) ) {
			self::run( 'DROP TABLE IF EXISTS ' . DbDumper::quote( self::temp( $state, str_replace( '``', '`', $m[1] ) ) ) );
			return;
		}
		if ( preg_match( "/^CREATE TABLE {$name} \(/", $sql, $m ) ) {
			$table = str_replace( '``', '`', $m[1] );
			$rest  = substr( $sql, strlen( 'CREATE TABLE ' . $m[1] ) + 2 );
			// Foreign keys point at the temporary tables; the final rename carries them over.
			$rest = preg_replace_callback( "/REFERENCES {$name}/", function ( $r ) use ( &$state ) {
				return 'REFERENCES ' . DbDumper::quote( self::temp( $state, str_replace( '``', '`', $r[1] ) ) );
			}, $rest );
			// Constraint names are unique per database, and the live ones still exist.
			$rest = preg_replace_callback( "/CONSTRAINT {$name}/", function ( $r ) use ( $state ) {
				$base = preg_replace( '/_gor[a-z0-9]{4}$/', '', $r[1] );
				return 'CONSTRAINT `' . substr( $base, 0, 56 ) . '_gor' . $state['token'] . '`';
			}, $rest );
			self::run( 'CREATE TABLE ' . DbDumper::quote( self::temp( $state, $table ) ) . $rest );
			$state['created'][ $table ] = true;
			return;
		}
		// Views and triggers are made after the tables are in place.
		if ( preg_match( '/^(DROP VIEW IF EXISTS|CREATE (ALGORITHM=\w+ )?(SQL SECURITY \w+ )?VIEW|DROP TRIGGER IF EXISTS|CREATE TRIGGER) `/', $sql ) ) {
			$prefix           = '/`' . preg_quote( $state['from'], '/' ) . '(?=[A-Za-z0-9_$]*`)/';
			$state['later'][] = preg_replace( $prefix, '`' . $state['to'], $sql );
			return;
		}
		throw new BackupException( 'The database file has a statement a backup never contains: ' . substr( $sql, 0, 60 ) );
	}

	/**
	 * Compare what was loaded with what was exported.
	 *
	 * @throws BackupException
	 */
	public static function verify( array $state, ?array $expected ): void {
		global $wpdb;
		if ( ! $state['created'] ) {
			throw new BackupException( __( 'The backup holds no tables.', 'gemoffload' ) );
		}
		foreach ( (array) ( $expected['counts'] ?? [] ) as $table => $rows ) {
			if ( empty( $state['created'][ $table ] ) ) {
				throw new BackupException( sprintf( 'The table %s is missing from the backup.', $table ) );
			}
			$loaded = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DbDumper::quote( $state['map'][ $table ]['temp'] ) );
			if ( $loaded !== (int) $rows ) {
				throw new BackupException( sprintf( 'The table %1$s has %2$d rows instead of %3$d. Nothing was changed.', $table, $loaded, $rows ) );
			}
		}
		foreach ( $state['map'] as $table => $map ) {
			if ( empty( $state['created'][ $table ] ) ) {
				throw new BackupException( sprintf( 'The backup refers to a table it does not contain: %s', $table ) );
			}
		}
	}

	/**
	 * Move the loaded tables into place in one atomic statement.
	 *
	 * @return string[] The replaced tables, to drop.
	 */
	public static function swap( array $state ): array {
		global $wpdb;
		$existing = [];
		foreach ( (array) $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N ) as $row ) {
			$existing[ $row[0] ] = $row[1];
		}
		$renames = [];
		$old     = [];
		$n       = 0;
		self::session();
		foreach ( $state['map'] as $map ) {
			if ( isset( $existing[ $map['target'] ] ) ) {
				if ( 'VIEW' === $existing[ $map['target'] ] ) {
					self::run( 'DROP VIEW ' . DbDumper::quote( $map['target'] ) );
				} else {
					$name      = 'goo_' . $state['token'] . '_' . ( $n++ );
					$renames[] = DbDumper::quote( $map['target'] ) . ' TO ' . DbDumper::quote( $name );
					$old[]     = $name;
				}
			}
			$renames[] = DbDumper::quote( $map['temp'] ) . ' TO ' . DbDumper::quote( $map['target'] );
		}
		self::run( 'RENAME TABLE ' . implode( ', ', $renames ) );
		self::end_session();
		return $old;
	}

	/** Drop replaced tables, then create views and triggers. */
	public static function finish( array $state, array $old ): array {
		global $wpdb;
		self::session();
		foreach ( $old as $table ) {
			mysqli_query( $wpdb->dbh, 'DROP TABLE IF EXISTS ' . DbDumper::quote( $table ) );
		}
		$problems = [];
		foreach ( $state['later'] as $sql ) {
			// Triggers and views are one CREATE each; failures are reported, not fatal.
			if ( ! mysqli_query( $wpdb->dbh, $sql ) ) {
				$problems[] = substr( mysqli_error( $wpdb->dbh ), 0, 200 );
			}
		}
		self::end_session();
		return $problems;
	}

	/** Remove temporary tables after a failure or an abort. */
	public static function discard( array $state ): void {
		global $wpdb;
		if ( empty( $state['token'] ) ) {
			return;
		}
		// Found by name: a slice that died may have made tables the state never recorded.
		$tables = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( 'gor_' . $state['token'] . '_' ) . '%' ) );
		mysqli_query( $wpdb->dbh, 'SET foreign_key_checks = 0' );
		foreach ( $tables as $table ) {
			mysqli_query( $wpdb->dbh, 'DROP TABLE IF EXISTS ' . DbDumper::quote( $table ) );
		}
		mysqli_query( $wpdb->dbh, 'SET foreign_key_checks = 1' );
	}

	/**
	 * Rewrite addresses and the table prefix inside the loaded tables, before
	 * they go live.
	 *
	 * @param array $cursor Start with [ 't' => 0, 'last' => null ].
	 */
	public static function rewrite_step( array $state, array $pairs, array &$cursor, float $deadline ): bool {
		global $wpdb;
		$tables = array_values( $state['map'] );

		while ( $cursor['t'] < count( $tables ) ) {
			$table  = DbDumper::quote( $tables[ $cursor['t'] ]['temp'] );
			$target = substr( $tables[ $cursor['t'] ]['target'], strlen( $state['to'] ) );
			$key    = null;
			$text   = [];
			foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A ) as $column ) {
				if ( 'PRI' === $column['Key'] ) {
					$key = null === $key ? $column['Field'] : false;
				}
				if ( preg_match( '/char|text|json/i', $column['Type'] ) && false === stripos( $column['Extra'], ' GENERATED' ) ) {
					// WordPress asks that post GUIDs stay as they are.
					if ( ! ( preg_match( '/^(\d+_)?posts$/', $target ) && 'guid' === $column['Field'] ) ) {
						$text[] = $column['Field'];
					}
				}
			}
			if ( $pairs && $text && $key ) {
				$like = [];
				foreach ( $text as $column ) {
					foreach ( array_keys( $pairs ) as $needle ) {
						$like[] = $wpdb->prepare( '%i LIKE %s', $column, '%' . $wpdb->esc_like( (string) $needle ) . '%' );
					}
				}
				do {
					$after = null === $cursor['last'] ? '' : $wpdb->prepare( '%i > %s AND ', $key, $cursor['last'] );
					$rows  = (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE {$after}(" . implode( ' OR ', $like ) . ') ORDER BY ' . DbDumper::quote( $key ) . ' LIMIT 200', ARRAY_A );
					foreach ( $rows as $row ) {
						$change = [];
						foreach ( $text as $column ) {
							if ( null !== $row[ $column ] ) {
								$new = SearchReplace::value( (string) $row[ $column ], $pairs );
								if ( $new !== $row[ $column ] ) {
									$change[ $column ] = $new;
								}
							}
						}
						if ( $change && false === $wpdb->update( $tables[ $cursor['t'] ]['temp'], $change, [ $key => $row[ $key ] ] ) ) {
							throw new BackupException( 'Could not rewrite an address: ' . $wpdb->last_error );
						}
						$cursor['last'] = $row[ $key ];
					}
					if ( microtime( true ) > $deadline && 200 === count( $rows ) ) {
						return false;
					}
				} while ( 200 === count( $rows ) );
			}

			// Capability keys carry the table prefix.
			if ( $state['from'] !== $state['to'] ) {
				if ( 'usermeta' === $target || preg_match( '/^(\d+_)?options$/', $target ) ) {
					$column = 'usermeta' === $target ? 'meta_key' : 'option_name';
					$where  = 'usermeta' === $target
						? $wpdb->prepare( '%i LIKE %s', $column, $wpdb->esc_like( $state['from'] ) . '%' )
						: $wpdb->prepare( '%i LIKE %s', $column, $wpdb->esc_like( $state['from'] ) . '%user_roles' );
					$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET %i = CONCAT(%s, SUBSTRING(%i, %d)) WHERE ", $column, $state['to'], $column, strlen( $state['from'] ) + 1 ) . $where );
				}
			}
			++$cursor['t'];
			$cursor['last'] = null;
			if ( microtime( true ) > $deadline && $cursor['t'] < count( $tables ) ) {
				return false;
			}
		}
		return true;
	}
}
