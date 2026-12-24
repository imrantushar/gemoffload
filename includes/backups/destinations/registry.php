<?php
namespace GemOffload\Backups\Destinations;

use GemOffload\Backups\BackupException;
use GemOffload\Backups\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Registry {

	/**
	 * @return array<string,string> type => class
	 */
	public static function types(): array {
		$classes = [ Local::class, Bucket::class, S3::class, GoogleDrive::class, Dropbox::class, OneDrive::class, Server::class, WebDav::class ];

		/**
		 * Filters the destination classes. Each extends Destination.
		 *
		 * @param string[] $classes
		 */
		$out = [];
		foreach ( (array) apply_filters( 'gemoffload/backups/destinations', $classes ) as $class ) {
			if ( is_subclass_of( $class, Destination::class ) ) {
				$out[ $class::type() ] = $class;
			}
		}
		return $out;
	}

	public static function class_for( string $type ): ?string {
		return self::types()[ $type ] ?? null;
	}

	/**
	 * @throws BackupException When it does not exist or can't be used here.
	 */
	public static function make( string $id ): Destination {
		// Always available: where safety backups and imported files are kept.
		if ( '_local' === $id ) {
			return new Local( $id, [] );
		}
		$row   = Config::destination( $id );
		$class = $row ? self::class_for( $row['type'] ) : null;
		if ( ! $class ) {
			throw new BackupException( __( 'That backup destination no longer exists.', 'gemoffload' ) );
		}
		$why = $class::unavailable();
		if ( '' !== $why ) {
			throw new BackupException( $why );
		}
		return new $class( $id, (array) $row['settings'] );
	}

	/** For the settings screen. */
	public static function catalog(): array {
		$out = [];
		foreach ( self::types() as $type => $class ) {
			$out[] = [
				'type'        => $type,
				'label'       => $class::label(),
				'fields'      => $class::fields(),
				'oauth'       => $class::uses_oauth(),
				'unavailable' => $class::unavailable(),
			];
		}
		return $out;
	}
}
