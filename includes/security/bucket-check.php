<?php
namespace GemOffload\Security;

use GemOffload\Manager;
use GemOffload\Providers\Endpoint;
use GemOffload\Providers\S3CompatibleDriver;
use GemOffload\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks the private bucket for a test file without signing the request. A
 * private bucket refuses; one that answers would hand every private file to
 * anyone, so GemOffload stops treating it as private until it is fixed.
 *
 * The check sees the provider's own S3 address. It cannot see a CDN or a
 * custom public domain pointed at the bucket by hand.
 */
final class BucketCheck {

	const OPTION = 'gemoffload_private_bucket_check';

	const SECURE  = 'private';
	const EXPOSED = 'public';
	const UNKNOWN = 'unknown';

	/** Identifies one bucket on one service, so an old result never carries over. */
	private static function id( array $settings, string $bucket ): string {
		return md5( $settings['provider'] . '|' . wp_json_encode( $settings['endpoint'] ) . '|' . $bucket );
	}

	/**
	 * Last result for the configured private bucket.
	 *
	 * @return array{state:string,bucket:string,checked_at:int}
	 */
	public static function result(): array {
		$settings = Settings::get();
		$bucket   = (string) $settings['buckets']['private']['name'];
		$saved    = get_option( self::OPTION, [] );

		if ( '' !== $bucket && is_array( $saved ) && ( $saved['id'] ?? '' ) === self::id( $settings, $bucket ) ) {
			return [
				'state'      => (string) $saved['state'],
				'bucket'     => $bucket,
				'checked_at' => (int) $saved['checked_at'],
			];
		}

		return [
			'state'      => self::UNKNOWN,
			'bucket'     => $bucket,
			'checked_at' => 0,
		];
	}

	public static function exposed(): bool {
		return self::EXPOSED === self::result()['state'];
	}

	/**
	 * Check the saved private bucket. Runs after the settings are saved and
	 * once a day.
	 */
	public static function refresh(): void {
		Manager::reset_driver();
		$settings = Settings::get();
		$bucket   = (string) $settings['buckets']['private']['name'];

		if ( '' === $bucket || ! Settings::is_configured() ) {
			return;
		}

		self::run( Manager::driver(), $settings, $bucket );
	}

	/**
	 * Upload a test file, fetch it unsigned, delete it, and remember the answer.
	 *
	 * @param array $settings The connection being tested, saved or not.
	 * @return string One of the state constants.
	 */
	public static function run( S3CompatibleDriver $driver, array $settings, string $bucket ): string {
		$key   = 'gemoffload-probe/' . wp_generate_password( 20, false ) . '.txt';
		$state = self::UNKNOWN;

		try {
			$driver->put_string( $bucket, $key, 'GemOffload privacy check', [ 'content-type' => 'text/plain' ] );

			list( $host, $path ) = $driver->endpoint()->locate( $bucket, Endpoint::encode_key( $key ) );
			$response            = wp_remote_get( $driver->endpoint()->scheme() . '://' . $host . $path, [
				'timeout'     => 20,
				'redirection' => 0,
			] );

			if ( ! is_wp_error( $response ) ) {
				$code = (int) wp_remote_retrieve_response_code( $response );
				if ( 200 === $code ) {
					$state = self::EXPOSED;
				} elseif ( $code >= 400 && $code < 500 ) {
					$state = self::SECURE;
				}
			}

			$driver->delete_many( $bucket, [ $key ] );
		} catch ( \Throwable $e ) {
			unset( $e ); // The connection test reports connection problems.
		}

		// A check that could not finish never clears a bucket known to be public.
		if ( self::UNKNOWN !== $state ) {
			update_option( self::OPTION, [
				'id'         => self::id( $settings, $bucket ),
				'state'      => $state,
				'checked_at' => time(),
			], false );
		}

		return $state;
	}
}
