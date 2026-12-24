<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes this installation's tables as plain SQL, a slice at a time.
 *
 * Rows are paged by primary key (never by offset), so rows added or removed
 * during the export don't shift others out of it. A table without a unique key
 * is read in one statement. Binary, bit and geometry values are written as
 * hex or numbers, generated columns are left for MySQL to compute, and views
 * and triggers follow the tables. Every statement ends a line with ";", so
 * the file restores here and with the mysql command line.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- identifiers come from information_schema and are backtick-quoted; values are escaped.
 */
final class DbDumper {

	const ROWS        = 500;
	const LINE_BYTES  = 524288;
	/** Most row data read, and held in memory, at once. */
	const SLICE_BYTES = 4194304;
	const FOOTER     = '-- End of backup';

	public static function quote( string $identifier ): string {
		return '`' . str_replace( '`', '``', $identifier ) . '`';
	}

	/**
	 * The tables and views that belong to this installation.
	 *
	 * @return array{tables:string[],views:string[],skipped:string[]}
	 */
	public static function inventory( array $exclude = [] ): array {
		global $wpdb;
		$prefix = $wpdb->base_prefix;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ), ARRAY_N );
		$types  = [];
		foreach ( (array) $rows as $row ) {
			$types[ $row[0] ] = $row[1];
		}

		$foreign = self::foreign_prefixes( array_keys( $types ), $prefix );
		$out     = [
			'tables'  => [],
			'views'   => [],
			'skipped' => [],
		];
		foreach ( $types as $name => $type ) {
			$other = false;
			foreach ( $foreign as $candidate ) {
				if ( 0 === strpos( $name, $candidate ) ) {
					$other = true;
				}
			}
			// Leftovers of an interrupted restore, and anything the admin leaves out.
			$excluded = false;
			foreach ( $exclude as $pattern ) {
				if ( fnmatch( $pattern, $name ) ) {
					$excluded = true;
				}
			}
			if ( $other || $excluded ) {
				$out['skipped'][] = $name;
				continue;
			}
			$out[ 'VIEW' === $type ? 'views' : 'tables' ][] = $name;
		}
		return $out;
	}

	/**
	 * Prefixes of other WordPress installs sharing this database, such as
	 * wp_staging_ beside wp_. Subsites of this network are not foreign.
	 *
	 * @param string[] $tables
	 * @return string[]
	 */
	public static function foreign_prefixes( array $tables, string $prefix ): array {
		$set   = array_flip( $tables );
		$found = [];
		foreach ( $tables as $table ) {
			if ( 'options' !== substr( $table, -7 ) ) {
				continue;
			}
			$candidate = substr( $table, 0, -7 );
			if ( $candidate === $prefix || 0 !== strpos( $candidate, $prefix ) ) {
				continue;
			}
			if ( is_multisite() && preg_match( '/^\d+_$/', substr( $candidate, strlen( $prefix ) ) ) ) {
				continue;
			}
			// A real install has these beside its options table.
			if ( isset( $set[ $candidate . 'posts' ] ) && isset( $set[ $candidate . 'postmeta' ] ) ) {
				$found[] = $candidate;
			}
		}
		return $found;
	}

	public static function start(): array {
		$inventory = self::inventory( (array) Config::get()['exclude_tables'] );
		return [
			'tables'  => $inventory['tables'],
			'views'   => $inventory['views'],
			'skipped' => $inventory['skipped'],
			'i'       => 0,
			'last'    => null,
			'bpr'     => 0,
			'counts'  => [],
			'rows'    => 0,
			'size'    => 0,
			'done'    => false,
		];
	}

	/**
	 * Write until the deadline.
	 *
	 * @return bool True when the file is complete.
	 */
	public static function step( string $file, array &$state, float $deadline ): bool {
		Workspace::resume_file( $file, (int) $state['size'] );
		$gz = gzopen( $file, 'ab6' );
		if ( ! $gz ) {
			throw new BackupException( __( 'Could not write the database file.', 'gemoffload' ) );
		}

		try {
			if ( 0 === (int) $state['size'] ) {
				self::write( $gz, self::header( $state ) );
			}
			while ( $state['i'] < count( $state['tables'] ) && microtime( true ) < $deadline ) {
				self::table_slice( $gz, $state, $deadline );
			}
			if ( $state['i'] >= count( $state['tables'] ) ) {
				self::write_views_and_triggers( $gz, $state );
				self::write( $gz, "\nSET foreign_key_checks = 1;\n" . self::FOOTER . "\n" );
				$state['done'] = true;
			}
		} finally {
			gzclose( $gz );
		}

		clearstatcache( true, $file );
		$state['size'] = filesize( $file );
		return $state['done'];
	}

	private static function header( array $state ): string {
		global $wpdb;
		return "-- GemOffload database backup\n"
			. '-- Site: ' . home_url() . "\n"
			. '-- Created: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n"
			. '-- Prefix: ' . $wpdb->base_prefix . "\n"
			. '-- Tables: ' . count( $state['tables'] ) . "\n"
			. "SET NAMES utf8mb4;\n"
			. "SET foreign_key_checks = 0;\n"
			. "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n";
	}

	private static function write( $gz, string $data ): void {
		if ( gzwrite( $gz, $data ) !== strlen( $data ) ) {
			throw new BackupException( __( 'Could not write to disk. Check free disk space.', 'gemoffload' ) );
		}
	}

	private static function query( string $sql ): array {
		global $wpdb;
		$wpdb->last_error = '';
		$rows             = $wpdb->get_results( $sql, ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new BackupException( sprintf( 'Database read failed: %s', $wpdb->last_error ) );
		}
		return (array) $rows;
	}

	/**
	 * @return array{columns:array<string,string>,key:string[]} column => kind, and the paging key
	 */
	private static function describe( string $table ): array {
		$columns = [];
		foreach ( self::query( 'SHOW COLUMNS FROM ' . self::quote( $table ) ) as $column ) {
			if ( preg_match( '/\b(VIRTUAL|STORED) GENERATED\b/i', (string) $column['Extra'] ) ) {
				continue;
			}
			$type = strtolower( (string) $column['Type'] );
			if ( 0 === strpos( $type, 'bit' ) ) {
				$kind = 'bit';
			} elseif ( preg_match( '/blob|binary|geometry|point|linestring|polygon|collection|vector/', $type ) ) {
				$kind = 'hex';
			} elseif ( preg_match( '/^(tinyint|smallint|mediumint|int|bigint|decimal|year)/', $type ) ) {
				$kind = 'int';
			} else {
				$kind = 'text';
			}
			$columns[ $column['Field'] ] = $kind;
		}

		$indexes = [];
		foreach ( self::query( 'SHOW INDEX FROM ' . self::quote( $table ) ) as $index ) {
			if ( ! (int) $index['Non_unique'] ) {
				$usable = '' === (string) $index['Null'] && null === $index['Sub_part'] && isset( $columns[ $index['Column_name'] ] );
				$name   = $index['Key_name'];
				if ( ! $usable ) {
					$indexes[ $name ] = false;
				} elseif ( false !== ( $indexes[ $name ] ?? null ) ) {
					$indexes[ $name ][ (int) $index['Seq_in_index'] ] = $index['Column_name'];
				}
			}
		}
		$indexes = array_filter( $indexes );
		$key     = $indexes['PRIMARY'] ?? ( $indexes ? reset( $indexes ) : [] );
		ksort( $key );

		return [
			'columns' => $columns,
			'key'     => array_values( $key ),
		];
	}

	private static function table_slice( $gz, array &$state, float $deadline ): void {
		global $wpdb;
		$table = $state['tables'][ $state['i'] ];
		$info  = self::describe( $table );

		if ( ! isset( $state['counts'][ $table ] ) ) {
			$create = self::query( 'SHOW CREATE TABLE ' . self::quote( $table ) );
			if ( empty( $create[0]['Create Table'] ) ) {
				throw new BackupException( sprintf( 'Could not read the structure of %s.', $table ) );
			}
			self::write( $gz, "\n-- Table {$table}\nDROP TABLE IF EXISTS " . self::quote( $table ) . ";\n" . str_replace( [ "\r", "\n" ], ' ', $create[0]['Create Table'] ) . ";\n" );
			$state['counts'][ $table ] = 0;
		}

		$select = [];
		foreach ( $info['columns'] as $name => $kind ) {
			$q = self::quote( $name );
			if ( 'bit' === $kind ) {
				$select[] = "{$q}+0 AS {$q}";
			} elseif ( 'hex' === $kind ) {
				$select[] = "HEX({$q}) AS {$q}";
			} else {
				$select[] = $q;
			}
		}
		$base = 'SELECT ' . implode( ',', $select ) . ' FROM ' . self::quote( $table );

		if ( ! $info['key'] ) {
			self::whole_table( $gz, $state, $table, $base, $info['columns'] );
			return;
		}

		$order = implode( ',', array_map( [ self::class, 'quote' ], $info['key'] ) );

		do {
			// How many rows to ask for comes from how big the last ones were. The
			// table's average row (a statistic MySQL may keep for a day) only starts
			// it off: a run of large rows in a table of small ones must not be
			// fetched 500 at a time.
			$per_row = (float) ( $state['bpr'] ?? 0 );
			if ( $per_row <= 0 ) {
				$average = self::query( $wpdb->prepare( 'SELECT AVG_ROW_LENGTH AS a FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
				$per_row = max( 1, (int) ( $average[0]['a'] ?? 0 ) );
			}
			$limit = (int) max( 1, min( self::ROWS, floor( self::SLICE_BYTES / $per_row ) ) );

			$where = '';
			if ( null !== $state['last'] ) {
				// (a > x) OR (a = x AND b > y) …
				$parts = [];
				foreach ( $info['key'] as $n => $column ) {
					$and = [];
					for ( $m = 0; $m < $n; $m++ ) {
						$and[] = self::quote( $info['key'][ $m ] ) . ' = ' . $state['last'][ $m ];
					}
					$and[]   = self::quote( $column ) . ' > ' . $state['last'][ $n ];
					$parts[] = '(' . implode( ' AND ', $and ) . ')';
				}
				$where = ' WHERE ' . implode( ' OR ', $parts );
			}

			// The WHERE values are already escaped; "%" in them must reach MySQL as is.
			$sql = $wpdb->remove_placeholder_escape( $base . $where . " ORDER BY {$order} LIMIT {$limit}" );
			list( $rows, $bytes, $capped ) = self::read_rows( $sql, $table );
			if ( $rows ) {
				self::guard_memory( $table, $bytes, count( $rows ) );
				self::write_rows( $gz, $table, $info['columns'], $rows );
				$last          = end( $rows );
				$state['last'] = [];
				foreach ( $info['key'] as $column ) {
					$state['last'][] = self::literal( $last[ $column ], $info['columns'][ $column ] );
				}
				$state['counts'][ $table ] += count( $rows );
				$state['rows']             += count( $rows );
				$state['bpr']               = max( 1, $bytes / count( $rows ) );
			}
			// Short of what was asked, and not cut off by the size limit: the end.
			if ( ! $capped && count( $rows ) < $limit ) {
				++$state['i'];
				$state['last'] = null;
				$state['bpr']  = 0;
				return;
			}
		} while ( microtime( true ) < $deadline );
	}

	/**
	 * Read one slice a row at a time and stop once it holds SLICE_BYTES (always
	 * at least one row), so memory stays bounded however wide the rows are.
	 * Rows past the stop are not kept; the next slice starts after the last one
	 * that was.
	 *
	 * @return array{0:array<int,array>,1:int,2:bool} Rows, their size in bytes, and whether the size limit cut the slice short.
	 */
	private static function read_rows( string $sql, string $table ): array {
		global $wpdb;
		$result = mysqli_query( $wpdb->dbh, $sql, MYSQLI_USE_RESULT ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- unbuffered: rows are read one at a time.
		if ( ! $result ) {
			throw new BackupException( sprintf( 'Could not read %s: %s', $table, mysqli_error( $wpdb->dbh ) ) ); // phpcs:ignore
		}
		$rows   = [];
		$bytes  = 0;
		$capped = false;
		while ( $row = mysqli_fetch_assoc( $result ) ) { // phpcs:ignore
			$rows[] = $row;
			foreach ( $row as $value ) {
				$bytes += strlen( (string) $value );
			}
			if ( $bytes >= self::SLICE_BYTES ) {
				$capped = true;
				break;
			}
		}
		$error = mysqli_error( $wpdb->dbh ); // phpcs:ignore
		mysqli_free_result( $result ); // phpcs:ignore
		if ( $error ) {
			throw new BackupException( sprintf( 'Could not read %s: %s', $table, $error ) );
		}
		return [ $rows, $bytes, $capped ];
	}

	/**
	 * Writing a row copies its values a few times over. A row too big for that
	 * stops the backup with a message, not with a fatal error the admin cannot read.
	 */
	private static function guard_memory( string $table, int $bytes, int $count ): void {
		$limit = (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 || 1 !== $count || memory_get_usage() + 6 * $bytes < $limit ) {
			return;
		}
		throw new BackupException( sprintf(
			/* translators: 1: table, 2: size of the row, 3: PHP memory limit */
			__( 'A row of %1$s is %2$s, too large to back up within this server\'s PHP memory limit of %3$s. Raise memory_limit, or run the backup with WP-CLI.', 'gemoffload' ),
			$table,
			size_format( $bytes ),
			size_format( $limit )
		) );
	}

	/** A table with no unique key: one statement, so it is read as one snapshot. */
	private static function whole_table( $gz, array &$state, string $table, string $base, array $columns ): void {
		global $wpdb;
		$result = mysqli_query( $wpdb->dbh, $base, MYSQLI_USE_RESULT ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- unbuffered, so the table never sits in memory.
		if ( ! $result ) {
			throw new BackupException( sprintf( 'Could not read %s.', $table ) );
		}
		$batch = [];
		$count = 0;
		$bytes = 0;
		while ( $row = mysqli_fetch_assoc( $result ) ) { // phpcs:ignore
			$batch[] = $row;
			++$count;
			foreach ( $row as $value ) {
				$bytes += strlen( (string) $value );
			}
			if ( count( $batch ) >= 100 || $bytes >= self::SLICE_BYTES ) {
				self::guard_memory( $table, $bytes, count( $batch ) );
				self::write_rows( $gz, $table, $columns, $batch );
				$batch = [];
				$bytes = 0;
			}
		}
		$error = mysqli_error( $wpdb->dbh ); // phpcs:ignore
		mysqli_free_result( $result ); // phpcs:ignore
		if ( $error ) {
			throw new BackupException( sprintf( 'Could not read %s: %s', $table, $error ) );
		}
		if ( $batch ) {
			self::write_rows( $gz, $table, $columns, $batch );
		}
		$state['counts'][ $table ] = $count;
		$state['rows']            += $count;
		++$state['i'];
		$state['last'] = null;
	}

	private static function literal( $value, string $kind ): string {
		global $wpdb;
		if ( null === $value ) {
			return 'NULL';
		}
		if ( 'hex' === $kind ) {
			return "X'" . $value . "'";
		}
		if ( ( 'bit' === $kind || 'int' === $kind ) && preg_match( '/^-?\d+(\.\d+)?$/', (string) $value ) ) {
			return (string) $value;
		}
		return "'" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( (string) $value ) ) . "'";
	}

	private static function write_rows( $gz, string $table, array $columns, array $rows ): void {
		$head = 'INSERT INTO ' . self::quote( $table ) . ' (' . implode( ',', array_map( [ self::class, 'quote' ], array_map( 'strval', array_keys( $columns ) ) ) ) . ') VALUES ';
		$line = [];
		$size = 0;
		foreach ( $rows as $row ) {
			$values = [];
			foreach ( $columns as $name => $kind ) {
				$values[] = self::literal( $row[ $name ], $kind );
			}
			$tuple  = '(' . implode( ',', $values ) . ')';
			$line[] = $tuple;
			$size  += strlen( $tuple );
			if ( $size >= self::LINE_BYTES || count( $line ) >= 100 ) {
				self::write( $gz, $head . implode( ',', $line ) . ";\n" );
				$line = [];
				$size = 0;
			}
		}
		if ( $line ) {
			self::write( $gz, $head . implode( ',', $line ) . ";\n" );
		}
	}

	private static function write_views_and_triggers( $gz, array $state ): void {
		global $wpdb;
		foreach ( $state['views'] as $view ) {
			$create = self::query( 'SHOW CREATE VIEW ' . self::quote( $view ) );
			if ( empty( $create[0]['Create View'] ) ) {
				continue;
			}
			$sql = preg_replace( '/\sDEFINER=`(?:[^`]|``)*`@`(?:[^`]|``)*`/', '', $create[0]['Create View'] );
			$sql = str_replace( self::quote( DB_NAME ) . '.', '', $sql );
			self::write( $gz, "\nDROP VIEW IF EXISTS " . self::quote( $view ) . ";\n" . str_replace( [ "\r", "\n" ], ' ', $sql ) . ";\n" );
		}

		$tables = array_flip( $state['tables'] );
		foreach ( (array) $wpdb->get_results( 'SHOW TRIGGERS', ARRAY_A ) as $trigger ) {
			if ( ! isset( $tables[ $trigger['Table'] ] ) ) {
				continue;
			}
			$name = self::quote( $trigger['Trigger'] );
			self::write( $gz, "\nDROP TRIGGER IF EXISTS {$name};\nDELIMITER $$\nCREATE TRIGGER {$name} {$trigger['Timing']} {$trigger['Event']} ON " . self::quote( $trigger['Table'] ) . ' FOR EACH ROW ' . rtrim( $trigger['Statement'] ) . "\n$$\nDELIMITER ;\n" );
		}
	}
}
