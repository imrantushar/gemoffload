<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An integration another plugin describes with a plain array, for plugins that
 * keep files in the media library and want some of them private. It does what
 * the built-in ones do, without the plugin extending GemOffload's classes.
 *
 * The callbacks belong to someone else's code: when one fails, the answer is
 * the safe one (not used, not allowed, nothing to move) and the site goes on.
 */
final class ThirdPartyIntegration extends Integration {

	/** @var array<string,mixed> */
	private array $config;

	private function __construct( array $config ) {
		$this->config = $config;
	}

	/**
	 * @param array $config See docs/public-api.md. Null when it is not usable.
	 */
	public static function from_array( array $config ): ?self {
		$key = strtolower( preg_replace( '/[^A-Za-z0-9._-]/', '', (string) ( $config['key'] ?? '' ) ) );
		if ( '' === $key || '' === trim( (string) ( $config['plugin'] ?? '' ) ) ) {
			return null;
		}
		foreach ( [ 'uses', 'grants', 'attachment_ids' ] as $required ) {
			if ( ! is_callable( $config[ $required ] ?? null ) ) {
				return null;
			}
		}
		$config['key']  = $key;
		$kinds          = [];
		foreach ( (array) ( $config['kinds'] ?? [] ) as $kind => $info ) {
			$info = is_array( $info ) ? $info : [ 'label' => (string) $info ];
			$kinds[ sanitize_key( (string) $kind ) ] = [
				'label'       => (string) ( $info['label'] ?? $kind ),
				'description' => (string) ( $info['description'] ?? '' ),
			];
		}
		$config['kinds'] = $kinds;

		return new self( $config );
	}

	public function key(): string {
		return $this->config['key'];
	}

	public function label(): string {
		return (string) ( $this->config['label'] ?? $this->config['plugin'] );
	}

	public function detected(): bool {
		$detected = $this->config['detected'] ?? true;
		return (bool) ( is_callable( $detected ) ? $this->call( $detected, [], false ) : $detected );
	}

	public function kinds(): array {
		return $this->config['kinds'];
	}

	public function request_marker(): string {
		return (string) ( $this->config['request_marker'] ?? '' );
	}

	public function register_context(): void {
		Contexts::register( $this->key(), [
			'label'        => $this->label(),
			'product'      => (string) $this->config['plugin'],
			'source'       => (string) $this->config['plugin'],
			'description'  => (string) ( $this->config['description'] ?? '' ),
			'visibility'   => 'private',
			'locked'       => [ 'visibility' ],
			'kinds'        => $this->kinds(),
			'opt_in'       => true,
			'third_party'  => true,
		] );
	}

	/** Gives the plugin a function that protects attachments it has just saved. */
	public function hooks(): void {
		$hooks = $this->config['hooks'] ?? null;
		if ( is_callable( $hooks ) ) {
			$this->call( $hooks, [ function ( $attachment_ids ) {
				$this->protect( array_map( 'intval', (array) $attachment_ids ) );
			} ], null );
		}
	}

	/**
	 * The callback returns reasons as a list, or, when the integration has
	 * kinds, as kind => reasons. Kinds switched off are left out.
	 */
	public function uses( int $attachment_id, bool $all_kinds = false ): array {
		$found = $this->call( $this->config['uses'], [ $attachment_id ], [] );
		if ( ! is_array( $found ) ) {
			return [];
		}
		if ( ! $this->config['kinds'] ) {
			return array_values( array_filter( array_map( 'strval', array_filter( $found, 'is_scalar' ) ) ) );
		}
		$out = [];
		foreach ( $found as $kind => $reasons ) {
			if ( ! isset( $this->config['kinds'][ $kind ] ) || ! $this->kind_on( (string) $kind, $all_kinds ) ) {
				continue;
			}
			foreach ( (array) $reasons as $reason ) {
				if ( is_scalar( $reason ) && '' !== (string) $reason ) {
					$out[] = (string) $reason;
				}
			}
		}
		return $out;
	}

	public function grants( int $attachment_id ): bool {
		return true === (bool) $this->call( $this->config['grants'], [ $attachment_id ], false );
	}

	public function all_attachment_ids(): array {
		$ids = $this->call( $this->config['attachment_ids'], [], [] );
		return is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : [];
	}

	/**
	 * @param mixed $fallback Returned when the callback throws.
	 * @return mixed
	 */
	private function call( callable $callback, array $args, $fallback ) {
		try {
			return $callback( ...$args );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug builds only.
				error_log( sprintf( 'GemOffload: the "%s" integration failed: %s', $this->key(), $e->getMessage() ) );
			}
			return $fallback;
		}
	}
}
