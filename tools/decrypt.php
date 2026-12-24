<?php
/**
 * Decrypts a GemOffload backup file without WordPress.
 *
 *   php decrypt.php <file.enc> [output]
 *
 * The passphrase is read from the GEMOFFLOAD_PASSPHRASE environment variable,
 * or asked for. The format is AES-256-GCM in chunks with a PBKDF2-SHA256 key;
 * see includes/backups/crypto.php.
 *
 * @package GemOffload
 */

// phpcs:disable -- a command line script that does not load WordPress.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

function stop( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
}

if ( $argc < 2 ) {
	stop( 'Usage: php decrypt.php <file.enc> [output]' );
}
$source = $argv[1];
$target = $argv[2] ?? preg_replace( '/\.enc$/', '', $source );
if ( $target === $source || file_exists( $target ) ) {
	stop( "The output {$target} already exists. Give another name." );
}
$passphrase = (string) getenv( 'GEMOFFLOAD_PASSPHRASE' );
if ( '' === $passphrase ) {
	fwrite( STDERR, 'Passphrase: ' );
	$hidden = '/' === DIRECTORY_SEPARATOR && function_exists( 'shell_exec' );
	if ( $hidden ) {
		shell_exec( 'stty -echo' );
	}
	$passphrase = rtrim( (string) fgets( STDIN ), "\r\n" );
	if ( $hidden ) {
		shell_exec( 'stty echo' );
		fwrite( STDERR, "\n" );
	}
}

$in     = fopen( $source, 'rb' ) ?: stop( "Cannot open {$source}." );
$header = (string) fread( $in, 31 );
if ( 31 !== strlen( $header ) || "GOENC1\n" !== substr( $header, 0, 7 ) ) {
	stop( 'This is not a GemOffload encrypted file.' );
}
$info = unpack( 'Niterations/Nchunk', substr( $header, 23, 8 ) );
if ( $info['iterations'] < 100000 || $info['iterations'] > 10000000 || $info['chunk'] < 1024 || $info['chunk'] > 16777216 ) {
	stop( 'The file header is damaged.' );
}
$key    = hash_pbkdf2( 'sha256', $passphrase, substr( $header, 7, 16 ), $info['iterations'], 32, true );
$block  = $info['chunk'] + 16;
$chunks = (int) ceil( ( filesize( $source ) - 31 ) / $block );
$out    = fopen( $target, 'xb' ) ?: stop( "Cannot create {$target}." );

for ( $n = 0; $n < max( 1, $chunks ); $n++ ) {
	$data  = (string) fread( $in, $block );
	$nonce = "\0\0\0" . pack( 'J', $n ) . ( $n === $chunks - 1 ? "\1" : "\0" );
	$plain = strlen( $data ) >= 16 ? openssl_decrypt( substr( $data, 0, -16 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr( $data, -16 ), $header ) : false;
	if ( false === $plain ) {
		fclose( $out );
		unlink( $target );
		stop( 'Decryption failed: wrong passphrase, or the file was damaged or changed.' );
	}
	if ( fwrite( $out, $plain ) !== strlen( $plain ) ) {
		stop( 'Could not write the output. Check free disk space.' );
	}
}
fclose( $out );
echo "Decrypted to {$target}\n";
