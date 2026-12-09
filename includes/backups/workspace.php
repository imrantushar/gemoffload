<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The server folder backups are built in, and the home of job state.
 *
 * State lives in files, never in the database: a restore replaces the
 * database, and must not bring back a "backup running" flag with it.
 * The folder name is derived from the site's salts, so it can be found
 * without the database but not guessed from outside.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- streaming large files; WP_Filesystem cannot append or lock.
 */
final class Workspace {

	public static function base(): string {
		if ( defined( 'GEMOFFLOAD_BACKUP_DIR' ) && '' !== (string) GEMOFFLOAD_BACKUP_DIR ) {
			return untrailingslashit( wp_normalize_path( (string) GEMOFFLOAD_BACKUP_DIR ) );
		}
		$secret = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'NONCE_SALT' ) ? NONCE_SALT : '' ) . ABSPATH;
		return wp_normalize_path( WP_CONTENT_DIR ) . '/gemoffload-backups-' . substr( hash_hmac( 'sha256', 'workspace', $secret ), 0, 20 );
	}

	/**
	 * A folder inside the workspace, created and guarded.
	 *
	 * @throws BackupException When it cannot be written.
	 */
	public static function dir( string $sub = '' ): string {
		$base = self::base();
		$dir  = '' === $sub ? $base : $base . '/' . trim( $sub, '/' );

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new BackupException( sprintf( /* translators: %s: folder */ __( 'Could not create the backup folder %s.', 'gemoffload' ), $dir ) );
		}
		// Only the top folder is guarded: files under it are moved into the site
		// during a restore, and must not carry deny rules with them.
		self::guard( $base );
		return $dir;
	}

	/** Tell web servers not to serve or list a folder. */
	public static function guard( string $dir ): void {
		$files = [
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
			'index.php'  => "<?php // Silence.\n",
		];
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				@file_put_contents( $dir . '/' . $name, $content );
			}
		}
	}

	public static function read( string $name ): ?array {
		$file = self::base() . '/' . $name . '.json';
		clearstatcache( true, $file );
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $data ) ? $data : null;
	}

	/** Atomic: a crash leaves either the old state or the new one. */
	public static function write( string $name, array $data ): void {
		$file = self::dir() . '/' . $name . '.json';
		$tmp  = $file . '.' . wp_generate_password( 6, false ) . '.tmp';
		$json = wp_json_encode( $data );
		if ( false === $json || false === file_put_contents( $tmp, $json ) || ! rename( $tmp, $file ) ) {
			throw new BackupException( __( 'Could not save the backup state. Check free disk space.', 'gemoffload' ) );
		}
		@chmod( $file, 0600 );
	}

	public static function forget( string $name ): void {
		$file = self::base() . '/' . $name . '.json';
		if ( file_exists( $file ) ) {
			unlink( $file );
		}
	}

	/**
	 * Run $work while holding a named lock. Returns null without running when
	 * another process holds it.
	 */
	public static function locked( string $name, callable $work ) {
		$handle = fopen( self::dir() . '/' . $name . '.lock', 'c' );
		if ( ! $handle || ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			if ( $handle ) {
				fclose( $handle );
			}
			return null;
		}
		try {
			return $work();
		} finally {
			flock( $handle, LOCK_UN );
			fclose( $handle );
		}
	}

	/**
	 * Bring a file being appended to back to the size recorded after the last
	 * complete slice. Larger means a slice died part-way; smaller or missing
	 * means data is gone and the job must not continue.
	 *
	 * @throws BackupException When data is missing.
	 */
	public static function resume_file( string $file, int $expected ): void {
		clearstatcache( true, $file );
		$size = file_exists( $file ) ? filesize( $file ) : -1;
		if ( 0 === $expected ) {
			if ( $size > 0 ) {
				unlink( $file );
			}
			return;
		}
		if ( $size < $expected ) {
			throw new BackupException( sprintf( /* translators: %s: file name */ __( 'The working file %s was removed or cut short while the job was running, so the job was stopped.', 'gemoffload' ), basename( $file ) ) );
		}
		if ( $size > $expected ) {
			$handle = fopen( $file, 'r+b' );
			ftruncate( $handle, $expected );
			fclose( $handle );
			clearstatcache( true, $file );
		}
	}

	public static function log( string $job_id, string $message ): void {
		try {
			$file = self::dir( 'logs' ) . '/' . preg_replace( '/[^a-z0-9-]/', '', $job_id ) . '.log';
		} catch ( BackupException $e ) {
			return;
		}
		file_put_contents( $file, '[' . gmdate( 'Y-m-d H:i:s' ) . ' UTC] ' . $message . "\n", FILE_APPEND );
	}

	public static function read_log( string $job_id ): string {
		$file = self::base() . '/logs/' . preg_replace( '/[^a-z0-9-]/', '', $job_id ) . '.log';
		return is_readable( $file ) ? (string) file_get_contents( $file ) : '';
	}

	/** Delete a folder inside the workspace. Links are removed, never followed. */
	public static function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( (array) scandir( $path ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				self::remove_tree( $path . '/' . $entry );
			}
		}
		rmdir( $path );
	}

	/** When the current slice should stop. */
	public static function deadline(): float {
		/**
		 * Filters how long one backup or restore slice works, in seconds.
		 *
		 * @param float $seconds Default 20.
		 */
		return microtime( true ) + (float) apply_filters( 'gemoffload/backups/time_budget', 20 );
	}
}
