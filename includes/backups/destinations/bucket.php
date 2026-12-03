<?php
namespace GemOffload\Backups\Destinations;

use GemOffload\Backups\BackupException;
use GemOffload\Manager;
use GemOffload\Providers\S3CompatibleDriver;
use GemOffload\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The private bucket set up under Settings → Connection.
 */
final class Bucket extends S3 {

	public static function type(): string {
		return 'bucket';
	}

	public static function label(): string {
		return __( 'GemOffload private bucket', 'gemoffload' );
	}

	public static function fields(): array {
		return [
			[
				'key'     => 'folder',
				'label'   => __( 'Folder', 'gemoffload' ),
				'type'    => 'text',
				'default' => 'backups',
				'help'    => __( 'Uses the connection and private bucket from the Connection tab.', 'gemoffload' ),
			],
		];
	}

	protected static function address_fields(): array {
		return [];
	}

	protected function bucket(): string {
		$name = (string) Settings::value( 'buckets.private.name', '' );
		if ( '' === $name ) {
			throw new BackupException( __( 'Add a private bucket under Connection. Backups are never put in the public bucket.', 'gemoffload' ) );
		}
		if ( Settings::value( 'buckets.public.name', '' ) === $name ) {
			throw new BackupException( __( 'The private and public bucket are the same. Backups need a bucket of their own that is not public.', 'gemoffload' ) );
		}
		return $name;
	}

	protected function make_driver(): S3CompatibleDriver {
		if ( ! Manager::available() ) {
			throw new BackupException( __( 'Connect a bucket and switch cloud storage on first.', 'gemoffload' ) );
		}
		return Manager::driver();
	}
}
