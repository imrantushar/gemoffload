<?php
namespace GemOffload\Backups;

use GemOffload\Security\Credentials;
use GemOffload\Security\Vault;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Backup settings. One network-wide option; every secret is sealed with the
 * Vault and never sent back to the browser.
 */
final class Config {

	const OPTION = 'gemoffload_backup_config';

	const COMPONENTS = [ 'database', 'plugins', 'themes', 'uploads', 'others', 'core', 'config', Documents::COMPONENT ];

	const FREQUENCIES = [
		'manual'      => 0,
		'hourly'      => 3600,
		'6hours'      => 21600,
		'12hours'     => 43200,
		'daily'       => 86400,
		'weekly'      => 604800,
		'fortnightly' => 1209600,
		'monthly'     => 2592000,
	];

	const MIN_PASSPHRASE = 12;

	public static function defaults(): array {
		return [
			'components'        => [ 'database', 'plugins', 'themes', 'uploads', 'others' ],
			'include_offloaded' => true,
			'exclude'           => [ '*.log', 'node_modules', '.git' ],
			'exclude_tables'    => [],
			'schedule'          => [
				'database' => [
					'frequency' => 'manual',
					'time'      => '02:00',
					'replace'   => false,
				],
				'files'    => [
					'frequency'   => 'manual',
					'time'        => '03:00',
					'incremental' => false,
					'full_every'  => 7,
					'replace'     => false,
				],
			],
			'retention'         => [
				'keep_count' => 14,
				'keep_days'  => 0,
			],
			'destinations'      => [],
			'encryption'        => [
				'enabled'    => false,
				'passphrase' => '',
			],
			'notify'            => [
				'email'      => '',
				'on_failure' => true,
				'on_success' => false,
				'webhook'    => '',
			],
			'before_updates'    => false,
			'split_mb'          => 400,
		];
	}

	public static function get(): array {
		$saved    = get_site_option( self::OPTION, [] );
		$saved    = is_array( $saved ) ? $saved : [];
		$defaults = self::defaults();
		$config   = array_merge( $defaults, $saved );
		foreach ( [ 'retention', 'encryption', 'notify' ] as $key ) {
			$config[ $key ] = array_merge( $defaults[ $key ], (array) $config[ $key ] );
		}
		foreach ( [ 'database', 'files' ] as $key ) {
			$config['schedule'][ $key ] = array_merge( $defaults['schedule'][ $key ], (array) ( $saved['schedule'][ $key ] ?? [] ) );
		}
		// "cache" used to be a default. As a bare name it matches a folder of that
		// name at any depth, including plugin and theme code (includes/cache), which
		// was then left out of the backup and removed by a restore.
		$config['exclude'] = array_values( array_diff( (array) $config['exclude'], [ 'cache' ] ) );
		return $config;
	}

	/** The saved passphrase, from wp-config.php when defined there. */
	public static function passphrase(): string {
		if ( defined( 'GEMOFFLOAD_BACKUP_PASSPHRASE' ) ) {
			return (string) GEMOFFLOAD_BACKUP_PASSPHRASE;
		}
		$sealed = (string) self::get()['encryption']['passphrase'];
		return '' === $sealed ? '' : (string) Vault::decrypt( $sealed );
	}

	public static function encrypting(): bool {
		return (bool) self::get()['encryption']['enabled'];
	}

	/**
	 * One destination with its secrets opened, or null.
	 */
	public static function destination( string $id ): ?array {
		$row = self::get()['destinations'][ $id ] ?? null;
		if ( ! $row ) {
			return null;
		}
		foreach ( (array) ( $row['secrets'] ?? [] ) as $key => $sealed ) {
			$row['settings'][ $key ] = '' === $sealed ? '' : (string) Vault::decrypt( (string) $sealed );
		}
		return $row;
	}

	/**
	 * @return string[] IDs of destinations switched on.
	 */
	public static function enabled_destinations(): array {
		return array_keys( array_filter( self::get()['destinations'], function ( $d ) {
			return ! empty( $d['enabled'] );
		} ) );
	}

	/** Store a value a destination learned itself, such as an OAuth token. */
	public static function set_secret( string $id, string $key, string $value ): void {
		$config = self::get();
		if ( ! isset( $config['destinations'][ $id ] ) ) {
			return;
		}
		$config['destinations'][ $id ]['secrets'][ $key ] = '' === $value ? '' : Vault::encrypt( $value );
		update_site_option( self::OPTION, $config );
	}

	/** What the settings screen may see. */
	public static function for_display(): array {
		$config = self::get();
		foreach ( $config['destinations'] as $id => $row ) {
			$settings = (array) ( $row['settings'] ?? [] );
			foreach ( (array) ( $row['secrets'] ?? [] ) as $key => $sealed ) {
				$settings[ $key ] = '' === $sealed ? '' : Credentials::MASK;
			}
			$config['destinations'][ $id ] = [
				'id'        => $id,
				'type'      => $row['type'],
				'label'     => $row['label'],
				'enabled'   => ! empty( $row['enabled'] ),
				'settings'  => (object) $settings,
				'connected' => ! empty( $row['secrets']['refresh_token'] ),
			];
		}
		$config['destinations'] = array_values( $config['destinations'] );
		$config['encryption']   = [
			'enabled'        => (bool) $config['encryption']['enabled'],
			'has_passphrase' => '' !== self::passphrase(),
			'constant'       => defined( 'GEMOFFLOAD_BACKUP_PASSPHRASE' ),
		];
		return $config;
	}

	/**
	 * Validate and store changes. Keys not sent keep their value.
	 *
	 * @throws BackupException With the first problem found.
	 */
	public static function save( array $data ): void {
		$config = self::get();

		if ( isset( $data['components'] ) ) {
			$config['components'] = array_values( array_intersect( self::COMPONENTS, array_map( 'strval', (array) $data['components'] ) ) );
		}
		foreach ( [ 'include_offloaded', 'before_updates' ] as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$config[ $key ] = (bool) $data[ $key ];
			}
		}
		foreach ( [ 'exclude', 'exclude_tables' ] as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$config[ $key ] = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) $data[ $key ] ) ) ) );
			}
		}
		if ( isset( $data['split_mb'] ) ) {
			$config['split_mb'] = max( 25, min( 4000, (int) $data['split_mb'] ) );
		}
		foreach ( [ 'database', 'files' ] as $key ) {
			$in = (array) ( $data['schedule'][ $key ] ?? [] );
			if ( isset( $in['frequency'] ) && isset( self::FREQUENCIES[ $in['frequency'] ] ) ) {
				$config['schedule'][ $key ]['frequency'] = $in['frequency'];
			}
			if ( isset( $in['time'] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $in['time'] ) ) {
				$config['schedule'][ $key ]['time'] = $in['time'];
			}
			if ( isset( $in['replace'] ) ) {
				$config['schedule'][ $key ]['replace'] = (bool) $in['replace'];
			}
			if ( 'files' === $key && isset( $in['incremental'] ) ) {
				$config['schedule'][ $key ]['incremental'] = (bool) $in['incremental'];
			}
			if ( 'files' === $key && isset( $in['full_every'] ) ) {
				$config['schedule'][ $key ]['full_every'] = max( 2, min( 60, (int) $in['full_every'] ) );
			}
		}
		if ( isset( $data['retention'] ) ) {
			$config['retention'] = [
				'keep_count' => max( 0, min( 1000, (int) ( $data['retention']['keep_count'] ?? 0 ) ) ),
				'keep_days'  => max( 0, min( 3650, (int) ( $data['retention']['keep_days'] ?? 0 ) ) ),
			];
		}
		if ( isset( $data['notify'] ) ) {
			$config['notify'] = [
				'email'      => sanitize_text_field( (string) ( $data['notify']['email'] ?? '' ) ),
				'on_failure' => ! empty( $data['notify']['on_failure'] ),
				'on_success' => ! empty( $data['notify']['on_success'] ),
				'webhook'    => esc_url_raw( (string) ( $data['notify']['webhook'] ?? '' ), [ 'https' ] ),
			];
		}
		if ( isset( $data['encryption'] ) ) {
			$passphrase = (string) ( $data['encryption']['passphrase'] ?? '' );
			if ( '' !== $passphrase ) {
				if ( strlen( $passphrase ) < self::MIN_PASSPHRASE ) {
					throw new BackupException( sprintf( /* translators: %d: characters */ __( 'Use a passphrase of at least %d characters.', 'gemoffload' ), self::MIN_PASSPHRASE ) );
				}
				$config['encryption']['passphrase'] = Vault::encrypt( $passphrase );
			}
			if ( isset( $data['encryption']['enabled'] ) ) {
				$config['encryption']['enabled'] = (bool) $data['encryption']['enabled'];
			}
			if ( $config['encryption']['enabled'] ) {
				if ( ! Crypto::available() ) {
					throw new BackupException( __( 'This server\'s PHP cannot do AES-256-GCM (OpenSSL is missing).', 'gemoffload' ) );
				}
				if ( '' === $config['encryption']['passphrase'] && ! defined( 'GEMOFFLOAD_BACKUP_PASSPHRASE' ) ) {
					throw new BackupException( __( 'Set a passphrase to switch encryption on.', 'gemoffload' ) );
				}
			}
		}
		if ( in_array( 'config', $config['components'], true ) && ! $config['encryption']['enabled'] ) {
			throw new BackupException( __( 'wp-config.php holds your database password and secret keys. Switch encryption on to include it.', 'gemoffload' ) );
		}
		if ( in_array( Documents::COMPONENT, $config['components'], true ) && ! $config['encryption']['enabled'] ) {
			throw new BackupException( __( 'Customer documents are identity papers. Switch encryption on to include them.', 'gemoffload' ) );
		}
		if ( isset( $data['destinations'] ) ) {
			$config['destinations'] = self::sanitize_destinations( (array) $data['destinations'], $config['destinations'] );
		}

		update_site_option( self::OPTION, $config );
	}

	private static function sanitize_destinations( array $rows, array $previous ): array {
		$clean = [];
		foreach ( $rows as $row ) {
			$type  = (string) ( $row['type'] ?? '' );
			$class = Destinations\Registry::class_for( $type );
			if ( ! $class ) {
				continue;
			}
			$id = preg_replace( '/[^a-z0-9]/', '', (string) ( $row['id'] ?? '' ) );
			if ( '' === $id || ( isset( $previous[ $id ] ) && $previous[ $id ]['type'] !== $type ) ) {
				$id = strtolower( wp_generate_password( 10, false ) );
			}
			$old      = $previous[ $id ] ?? [];
			$settings = [];
			$secrets  = [];
			$changed  = false;

			foreach ( $class::fields() as $field ) {
				$key   = $field['key'];
				$value = $row['settings'][ $key ] ?? ( $field['default'] ?? '' );
				if ( 'toggle' === $field['type'] ) {
					$settings[ $key ] = (bool) $value;
					continue;
				}
				$value = trim( (string) $value );
				if ( ! empty( $field['secret'] ) ) {
					if ( Credentials::is_mask( $value ) ) {
						$secrets[ $key ] = (string) ( $old['secrets'][ $key ] ?? '' );
					} else {
						$secrets[ $key ] = '' === $value ? '' : Vault::encrypt( $value );
						$changed         = true;
					}
					continue;
				}
				$settings[ $key ] = sanitize_text_field( $value );
				$changed          = $changed || ( $old && (string) ( $old['settings'][ $key ] ?? '' ) !== $settings[ $key ] );
			}

			// A saved password must not be sent to a newly typed address.
			if ( $old && $class::address_changed( (array) $old['settings'], $settings ) ) {
				foreach ( $class::fields() as $field ) {
					if ( ! empty( $field['secret'] ) && Credentials::is_mask( trim( (string) ( $row['settings'][ $field['key'] ] ?? '' ) ) ) ) {
						throw new BackupException( __( 'The server address changed. Enter the password or secret key again.', 'gemoffload' ) );
					}
				}
			}

			// The OAuth grant stays unless the app it was given to changed.
			if ( $class::uses_oauth() && ! $changed && ! empty( $old['secrets']['refresh_token'] ) ) {
				$secrets['refresh_token'] = $old['secrets']['refresh_token'];
			}

			$clean[ $id ] = [
				'id'       => $id,
				'type'     => $type,
				'label'    => sanitize_text_field( (string) ( $row['label'] ?? '' ) ) ?: $class::label(),
				'enabled'  => ! empty( $row['enabled'] ),
				'settings' => $settings,
				'secrets'  => $secrets,
			];
		}
		return $clean;
	}
}
