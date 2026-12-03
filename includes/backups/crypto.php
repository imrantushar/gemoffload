<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Authenticated file encryption from standard parts: AES-256-GCM in 1 MB
 * chunks (the STREAM construction), with the key derived from a passphrase by
 * PBKDF2-HMAC-SHA256. tools/decrypt.php reads the same format without
 * WordPress.
 *
 *   header  "GOENC1\n" | salt (16) | iterations (uint32 BE) | chunk size (uint32 BE)
 *   chunks  ciphertext | tag (16), repeated
 *   nonce   chunk number (11 bytes, BE) | 1 for the last chunk, else 0
 *   aad     the header
 *
 * Changing, reordering or cutting off any part makes decryption fail.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- streaming large files.
 */
final class Crypto {

	const MAGIC      = "GOENC1\n";
	const HEADER     = 31;
	const CHUNK      = 1048576;
	const TAG        = 16;
	const ITERATIONS = 600000;
	const SUFFIX     = '.enc';

	/** @var array<string,string> */
	private static array $keys = [];

	public static function available(): bool {
		return function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
	}

	public static function is_encrypted( string $file ): bool {
		return self::MAGIC === (string) @file_get_contents( $file, false, null, 0, strlen( self::MAGIC ) );
	}

	private static function key( string $passphrase, string $salt, int $iterations ): string {
		$id = hash( 'sha256', $passphrase . "\0" . $salt . $iterations );
		if ( ! isset( self::$keys[ $id ] ) ) {
			self::$keys[ $id ] = hash_pbkdf2( 'sha256', $passphrase, $salt, $iterations, 32, true );
		}
		return self::$keys[ $id ];
	}

	private static function nonce( int $number, bool $last ): string {
		return "\0\0\0" . pack( 'J', $number ) . ( $last ? "\1" : "\0" );
	}

	/**
	 * Encrypt $source into $target, resuming from $state.
	 *
	 * @param array $state Kept between calls; start with [].
	 * @return bool True when finished.
	 */
	public static function encrypt_step( string $source, string $target, string $passphrase, array &$state, float $deadline ): bool {
		if ( empty( $state['header'] ) ) {
			$state = [
				'header' => base64_encode( self::MAGIC . random_bytes( 16 ) . pack( 'NN', self::ITERATIONS, self::CHUNK ) ),
				'chunk'  => 0,
				'size'   => 0,
			];
		}
		$header = (string) base64_decode( $state['header'] );
		$key    = self::key( $passphrase, substr( $header, 7, 16 ), self::ITERATIONS );
		$total  = (int) filesize( $source );
		$chunks = max( 1, (int) ceil( $total / self::CHUNK ) );

		Workspace::resume_file( $target, (int) $state['size'] );

		$in  = fopen( $source, 'rb' );
		$out = fopen( $target, 'ab' );
		if ( ! $in || ! $out ) {
			throw new BackupException( __( 'Could not open a file for encryption.', 'gemoffload' ) );
		}
		if ( 0 === (int) $state['size'] ) {
			self::put( $out, $header );
			$state['size'] = strlen( $header );
		}
		fseek( $in, $state['chunk'] * self::CHUNK );

		while ( $state['chunk'] < $chunks ) {
			$plain  = $total ? (string) fread( $in, self::CHUNK ) : '';
			$last   = $state['chunk'] === $chunks - 1;
			$tag    = '';
			$cipher = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, self::nonce( $state['chunk'], $last ), $tag, $header, self::TAG );
			if ( false === $cipher ) {
				throw new BackupException( __( 'Encryption failed.', 'gemoffload' ) );
			}
			self::put( $out, $cipher . $tag );
			$state['size'] += strlen( $cipher ) + self::TAG;
			++$state['chunk'];
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		fclose( $in );
		fclose( $out );

		return $state['chunk'] >= $chunks;
	}

	/**
	 * Decrypt a whole file or a slice of it. Output is only trustworthy once
	 * this returns true.
	 *
	 * @throws BackupException On a wrong passphrase or any change to the file.
	 */
	public static function decrypt_step( string $source, string $target, string $passphrase, array &$state, float $deadline ): bool {
		clearstatcache( true, $source );
		$total = (int) filesize( $source );
		$in    = fopen( $source, 'rb' );
		if ( ! $in ) {
			throw new BackupException( __( 'Could not open the encrypted file.', 'gemoffload' ) );
		}
		$header = (string) fread( $in, self::HEADER );
		if ( strlen( $header ) !== self::HEADER || self::MAGIC !== substr( $header, 0, 7 ) ) {
			throw new BackupException( __( 'This is not an encrypted backup file.', 'gemoffload' ) );
		}
		$info = unpack( 'Niterations/Nchunk', substr( $header, 23, 8 ) );
		if ( $info['iterations'] < 100000 || $info['iterations'] > 10000000 || $info['chunk'] < 1024 || $info['chunk'] > 16 * self::CHUNK ) {
			throw new BackupException( __( 'The encrypted file header is damaged.', 'gemoffload' ) );
		}
		$key    = self::key( $passphrase, substr( $header, 7, 16 ), $info['iterations'] );
		$block  = $info['chunk'] + self::TAG;
		$body   = $total - self::HEADER;
		$chunks = (int) ceil( $body / $block );
		if ( $body < self::TAG ) {
			throw new BackupException( __( 'The encrypted file is cut short.', 'gemoffload' ) );
		}

		$state += [ 'chunk' => 0, 'size' => 0 ];
		Workspace::resume_file( $target, (int) $state['size'] );
		$out = fopen( $target, 'ab' );
		fseek( $in, self::HEADER + $state['chunk'] * $block );

		while ( $state['chunk'] < $chunks ) {
			$data  = (string) fread( $in, $block );
			$last  = $state['chunk'] === $chunks - 1;
			$plain = strlen( $data ) >= self::TAG ? openssl_decrypt( substr( $data, 0, -self::TAG ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, self::nonce( $state['chunk'], $last ), substr( $data, -self::TAG ), $header ) : false;
			if ( false === $plain ) {
				fclose( $in );
				fclose( $out );
				unlink( $target );
				throw new BackupException( __( 'Decryption failed: the passphrase is wrong, or the file was damaged or changed.', 'gemoffload' ) );
			}
			self::put( $out, $plain );
			$state['size'] += strlen( $plain );
			++$state['chunk'];
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		fclose( $in );
		fclose( $out );

		return $state['chunk'] >= $chunks;
	}

	private static function put( $handle, string $data ): void {
		if ( '' !== $data && fwrite( $handle, $data ) !== strlen( $data ) ) {
			throw new BackupException( __( 'Could not write to disk. Check free disk space.', 'gemoffload' ) );
		}
	}
}
