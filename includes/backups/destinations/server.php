<?php
namespace GemOffload\Backups\Destinations;

use GemOffload\Backups\BackupException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * FTP, FTPS and SFTP through cURL, which verifies TLS certificates and SSH
 * host keys.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- the WordPress HTTP API does not speak FTP or SFTP.
 * phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
 */
final class Server extends Destination {

	public static function type(): string {
		return 'server';
	}

	public static function label(): string {
		return __( 'SFTP / FTP server', 'gemoffload' );
	}

	public static function unavailable(): string {
		return function_exists( 'curl_init' ) ? '' : __( 'This server\'s PHP has no cURL extension.', 'gemoffload' );
	}

	public static function fields(): array {
		return [
			[
				'key'     => 'protocol',
				'label'   => __( 'Protocol', 'gemoffload' ),
				'type'    => 'select',
				'default' => 'sftp',
				'options' => [
					'sftp' => 'SFTP (SSH)',
					'ftps' => __( 'FTPS (FTP over TLS)', 'gemoffload' ),
					'ftp'  => __( 'FTP (not encrypted)', 'gemoffload' ),
				],
			],
			[
				'key'   => 'host',
				'label' => __( 'Host', 'gemoffload' ),
				'type'  => 'text',
			],
			[
				'key'   => 'port',
				'label' => __( 'Port', 'gemoffload' ),
				'type'  => 'text',
				'help'  => __( 'Empty uses 22 for SFTP and 21 for FTP.', 'gemoffload' ),
			],
			[
				'key'   => 'username',
				'label' => __( 'Username', 'gemoffload' ),
				'type'  => 'text',
			],
			[
				'key'    => 'password',
				'label'  => __( 'Password or key passphrase', 'gemoffload' ),
				'type'   => 'password',
				'secret' => true,
			],
			[
				'key'   => 'key_file',
				'label' => __( 'SSH private key file (optional)', 'gemoffload' ),
				'type'  => 'text',
				'help'  => __( 'Absolute path on this server. The matching .pub file must sit beside it.', 'gemoffload' ),
			],
			[
				'key'     => 'folder',
				'label'   => __( 'Folder', 'gemoffload' ),
				'type'    => 'text',
				'default' => 'backups',
				'help'    => __( 'Relative to the login folder, or starting with / for a full path (SFTP).', 'gemoffload' ),
			],
			[
				'key'   => 'fingerprint',
				'label' => __( 'SFTP host fingerprint', 'gemoffload' ),
				'type'  => 'text',
				'help'  => __( 'MD5 (32 hex characters) or SHA256:… of the server\'s host key. Confirms you reach the right server.', 'gemoffload' ),
			],
			[
				'key'     => 'insecure',
				'label'   => __( 'Allow without verification (plain FTP, or SFTP with no fingerprint)', 'gemoffload' ),
				'type'    => 'toggle',
				'default' => false,
			],
		];
	}

	protected static function address_fields(): array {
		return [ 'protocol', 'host', 'port', 'fingerprint', 'insecure' ];
	}

	private function protocol(): string {
		$protocol = $this->setting( 'protocol', 'sftp' );
		return in_array( $protocol, [ 'sftp', 'ftps', 'ftp' ], true ) ? $protocol : 'sftp';
	}

	private function folder(): string {
		$folder = $this->setting( 'folder', 'backups' );
		if ( preg_match( '/["\r\n]|(^|\/)\.\.(\/|$)/', $folder ) ) {
			throw new BackupException( __( 'The folder name has characters that are not allowed.', 'gemoffload' ) );
		}
		return $folder;
	}

	/** Folder and file as the server's commands expect them. */
	private function remote_path( string $name ): string {
		$folder = rtrim( $this->folder(), '/' );
		return ( '' === $folder ? '' : $folder . '/' ) . $name;
	}

	private function url( string $name = '' ): string {
		$protocol = $this->protocol();
		$host     = $this->required( 'host', __( 'Host', 'gemoffload' ) );
		if ( ! preg_match( '/^[A-Za-z0-9.\-]+$|^\[[0-9a-fA-F:]+\]$/', $host ) ) {
			throw new BackupException( __( 'Enter the host name only, without ftp:// or a path.', 'gemoffload' ) );
		}
		$port   = (int) $this->setting( 'port' );
		$folder = $this->folder();
		$path   = implode( '/', array_map( 'rawurlencode', array_filter( explode( '/', trim( $folder, '/' ) ), 'strlen' ) ) );
		if ( 'sftp' === $protocol ) {
			$path = ( '/' === substr( $folder, 0, 1 ) ? '/' : '/~/' ) . $path;
		} else {
			$path = '/' . $path;
		}
		// FTPS here is explicit TLS on the FTP port (AUTH TLS).
		return ( 'sftp' === $protocol ? 'sftp' : 'ftp' ) . '://' . $host . ( $port ? ':' . $port : '' ) . rtrim( $path, '/' ) . '/' . rawurlencode( $name );
	}

	/**
	 * @return array{0:string,1:array} body and cURL info
	 */
	private function curl( string $url, array $options ): array {
		$protocol = $this->protocol();
		$scheme   = 'sftp' === $protocol ? 'sftp' : 'ftp';
		if ( ! in_array( $scheme, curl_version()['protocols'], true ) ) {
			throw new BackupException( sprintf( /* translators: %s: protocol */ __( 'This server\'s cURL cannot use %s. Ask your host, or choose another destination.', 'gemoffload' ), strtoupper( $scheme ) ) );
		}
		$base = [
			CURLOPT_URL            => $url,
			CURLOPT_USERNAME       => $this->required( 'username', __( 'Username', 'gemoffload' ) ),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 30,
			CURLOPT_TIMEOUT        => 300,
		];
		$insecure = ! empty( $this->settings['insecure'] );

		if ( 'sftp' === $protocol ) {
			$key = $this->setting( 'key_file' );
			if ( '' !== $key ) {
				$base[ CURLOPT_SSH_AUTH_TYPES ]       = CURLSSH_AUTH_PUBLICKEY;
				$base[ CURLOPT_SSH_PRIVATE_KEYFILE ] = $key;
				$base[ CURLOPT_SSH_PUBLIC_KEYFILE ]  = $key . '.pub';
				$base[ CURLOPT_KEYPASSWD ]           = $this->setting( 'password' );
			} else {
				$base[ CURLOPT_PASSWORD ] = $this->setting( 'password' );
			}
			$print = trim( $this->setting( 'fingerprint' ) );
			if ( 0 === stripos( $print, 'SHA256:' ) ) {
				if ( ! defined( 'CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256' ) ) {
					throw new BackupException( __( 'This server can only check MD5 fingerprints. Enter the MD5 one.', 'gemoffload' ) );
				}
				$base[ CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256 ] = rtrim( substr( $print, 7 ), '=' );
			} elseif ( '' !== $print ) {
				$md5 = strtolower( preg_replace( '/^MD5:|:/i', '', $print ) );
				if ( ! preg_match( '/^[a-f0-9]{32}$/', $md5 ) ) {
					throw new BackupException( __( 'The fingerprint is not a valid MD5 or SHA256 fingerprint.', 'gemoffload' ) );
				}
				$base[ CURLOPT_SSH_HOST_PUBLIC_KEY_MD5 ] = $md5;
			} elseif ( ! $insecure ) {
				throw new BackupException( __( 'Enter the server\'s host fingerprint, or allow connecting without verification.', 'gemoffload' ) );
			}
		} else {
			$base[ CURLOPT_PASSWORD ] = $this->setting( 'password' );
			if ( 'ftps' === $protocol ) {
				$base[ CURLOPT_USE_SSL ]        = CURLUSESSL_ALL;
				$base[ CURLOPT_SSL_VERIFYPEER ] = true;
				$base[ CURLOPT_SSL_VERIFYHOST ] = 2;
			} elseif ( ! $insecure ) {
				throw new BackupException( __( 'Plain FTP sends your password and backups unencrypted. Use SFTP or FTPS, or allow it explicitly.', 'gemoffload' ) );
			}
		}

		$handle = curl_init();
		curl_setopt_array( $handle, $options + $base );
		$body  = curl_exec( $handle );
		$error = curl_errno( $handle ) ? curl_error( $handle ) : '';
		$info  = curl_getinfo( $handle );
		$info['errno'] = curl_errno( $handle );
		curl_close( $handle );
		if ( '' !== $error ) {
			throw new BackupException( static::label() . ': ' . $error, (int) $info['errno'] );
		}
		return [ (string) $body, $info ];
	}

	protected function put_chunk( string $name, string $data, int $offset, int $total, array &$session ): void {
		$stream = fopen( 'php://temp', 'w+b' );
		fwrite( $stream, $data );
		rewind( $stream );
		$options = [
			CURLOPT_UPLOAD     => true,
			CURLOPT_INFILE     => $stream,
			CURLOPT_INFILESIZE => strlen( $data ),
		];
		if ( $offset > 0 ) {
			$options[ defined( 'CURLOPT_APPEND' ) ? CURLOPT_APPEND : CURLOPT_FTPAPPEND ] = true;
		}
		$options[ CURLOPT_FTP_CREATE_MISSING_DIRS ] = 1;
		try {
			$this->curl( $this->url( $name ), $options );
		} finally {
			fclose( $stream );
		}
	}

	protected function resume_offset( string $name, int $offset, int $total, array &$session ): int {
		// The server's size is the truth: a chunk may have partly arrived.
		return (int) min( $total, (int) $this->size( $name ) );
	}

	public function size( string $name ): ?int {
		try {
			list( , $info ) = $this->curl( $this->url( $name ), [
				CURLOPT_NOBODY => true,
				CURLOPT_HEADER => false,
				CURLOPT_HEADERFUNCTION => function ( $h, $line ) {
					return strlen( $line );
				},
			] );
		} catch ( BackupException $e ) {
			// 19: couldn't retrieve file, 78: remote file not found.
			if ( in_array( $e->getCode(), [ 9, 19, 78 ], true ) ) {
				return null;
			}
			throw $e;
		}
		$size = (int) ( $info['download_content_length'] ?? -1 );
		return $size >= 0 ? $size : null;
	}

	public function files(): array {
		try {
			list( $body ) = $this->curl( $this->url(), [ CURLOPT_FTPLISTONLY => true ] );
		} catch ( BackupException $e ) {
			if ( in_array( $e->getCode(), [ 9, 19, 78 ], true ) ) {
				return [];
			}
			throw $e;
		}
		$out = [];
		foreach ( preg_split( '/\r?\n/', $body ) as $line ) {
			$name = basename( trim( $line ) );
			if ( false !== strpos( $name, '--' ) ) {
				$out[ $name ] = null;
			}
		}
		return $out;
	}

	public function delete( array $names ): void {
		foreach ( $names as $name ) {
			if ( null === $this->size( $name ) ) {
				continue;
			}
			$path    = $this->remote_path( $name );
			$command = 'sftp' === $this->protocol() ? 'rm "' . $path . '"' : 'DELE ' . ltrim( $path, '/' );
			$root    = preg_replace( '#^(\w+://[^/]+).*$#', '$1', $this->url() ) . ( 'sftp' === $this->protocol() ? '/~/' : '/' );
			$this->curl( $root, [
				CURLOPT_QUOTE         => [ $command ],
				CURLOPT_FTPLISTONLY   => true,
			] );
		}
	}

	protected function read_range( string $name, int $from, int $to ): string {
		list( $body ) = $this->curl( $this->url( $name ), [ CURLOPT_RANGE => $from . '-' . $to ] );
		return substr( $body, 0, $to - $from + 1 );
	}
}
