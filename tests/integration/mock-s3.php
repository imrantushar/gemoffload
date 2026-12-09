<?php
// Local stand-in for an S3 service, path style: /bucket/key. Signatures are not
// verified; requests without one are only answered for the public buckets.
$root = getenv( 'GO_MOCK' );
if ( ! $root ) {
	http_response_code( 500 );
	exit;
}
$method = $_SERVER['REQUEST_METHOD'];
$path   = ltrim( rawurldecode( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) ), '/' );
parse_str( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_QUERY ), $q );
if ( false !== strpos( $path, '..' ) ) {
	http_response_code( 400 );
	exit;
}
$headers = array_change_key_case( getallheaders() );
$body    = file_get_contents( 'php://input' );
$bucket  = explode( '/', $path )[0];
$file    = "$root/$path";

function out( int $code, string $data = '', array $extra = [] ) {
	http_response_code( $code );
	foreach ( $extra as $name => $value ) {
		header( "$name: $value" );
	}
	echo $data;
	exit;
}
function put( string $file, string $data ) {
	if ( ! is_dir( dirname( $file ) ) ) {
		mkdir( dirname( $file ), 0700, true );
	}
	file_put_contents( $file, $data );
}

// "pub" is public on purpose; "open" is a private bucket someone left public.
$signed = isset( $headers['authorization'] ) || isset( $q['X-Amz-Signature'] );
if ( ! $signed && ! in_array( $bucket, [ 'pub', 'open' ], true ) ) {
	out( 403, '<Error><Code>AccessDenied</Code></Error>' );
}

if ( 'POST' === $method && array_key_exists( 'uploads', $q ) ) {
	out( 200, '<InitiateMultipartUploadResult><UploadId>' . bin2hex( random_bytes( 8 ) ) . '</UploadId></InitiateMultipartUploadResult>' );
}
if ( 'PUT' === $method && isset( $q['partNumber'] ) ) {
	put( "$root/.parts/{$q['uploadId']}/{$q['partNumber']}", $body );
	out( 200, '', [ 'ETag' => '"' . md5( $body ) . '"' ] );
}
if ( 'POST' === $method && isset( $q['uploadId'] ) ) {
	$parts = glob( "$root/.parts/{$q['uploadId']}/*" );
	natsort( $parts );
	put( $file, '' );
	foreach ( $parts as $part ) {
		file_put_contents( $file, file_get_contents( $part ), FILE_APPEND );
		unlink( $part );
	}
	out( 200, '<CompleteMultipartUploadResult><ETag>"x-1"</ETag></CompleteMultipartUploadResult>' );
}
if ( 'DELETE' === $method ) {
	out( 204 );
}
if ( 'POST' === $method && isset( $q['delete'] ) ) {
	foreach ( simplexml_load_string( $body )->Object as $object ) {
		@unlink( "$root/$bucket/" . (string) $object->Key );
	}
	out( 200, '<DeleteResult/>' );
}
if ( 'PUT' === $method ) {
	put( $file, $body );
	out( 200, '', [ 'ETag' => '"' . md5( $body ) . '"' ] );
}
if ( 'GET' === $method || 'HEAD' === $method ) {
	if ( ! is_file( $file ) ) {
		out( 404 );
	}
	header( 'ETag: "' . md5_file( $file ) . '"' );
	header( 'Content-Length: ' . filesize( $file ) );
	if ( 'GET' === $method ) {
		readfile( $file );
	}
	exit;
}
out( 400 );
