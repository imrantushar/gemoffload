<?php
namespace GemOffload\Integrations;

use GemOffload\Jobs\Queue;
use GemOffload\Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The products GemOffload knows how to protect files for.
 */
final class Integrations {

	/** Files no hook announced (imports, background work) are picked up this often. */
	const PICKUP_HOOK  = 'gemoffload/integrations_new';
	const PICKUP_EVERY = 5 * MINUTE_IN_SECONDS;
	const PICKUP_LIMIT = 100;

	/** Files looked at after a request that saves something, and how often. */
	const RECENT       = 20;
	const RECENT_EVERY = 30;

	/** @var Integration[] key => integration, detected products only */
	private static array $all = [];

	/** @var array<int,array<string,string[]>> per-request cache of uses() */
	private static array $uses = [];

	public static function init(): void {
		// Before plugins hooked onto gemoffload/loaded at the default priority.
		add_action( 'gemoffload/loaded', [ self::class, 'boot' ], 5 );
		add_action( Mover::HOOK, [ Mover::class, 'run' ], 10, 1 );
		add_action( self::PICKUP_HOOK, [ self::class, 'pick_up' ] );
		add_action( 'admin_init', [ self::class, 'schedule_pickup' ] );
		add_action( 'gemoffload/settings_saved', [ self::class, 'schedule_pickup' ], 20, 0 );
		add_action( 'init', [ self::class, 'watch_writes' ], 20 );
	}

	public static function boot(): void {
		/**
		 * Filters the built-in product integrations.
		 *
		 * @param Integration[] $integrations
		 */
		$candidates = (array) apply_filters( 'gemoffload/integrations', [ new Academy(), new StoreEngine(), new TruePlayer(), new QuizPress(), new GemBoards(), new ABlocks(), new ZaplaneInbox(), new ZaplaneExports(), new ZenCommunity(), new FluentCommunity(), new WooCommerceDownloads(), new BuddyPress() ] );

		/**
		 * Filters the integrations other plugins describe with a plain array.
		 * See docs/public-api.md, "Keep media library files private".
		 *
		 * @param array[] $configs One array for each integration.
		 */
		// Plugins described the same way, shipped with GemOffload.
		$shipped = [ TutorLms::config() ];

		foreach ( (array) apply_filters( 'gemoffload/third_party_integrations', $shipped ) as $config ) {
			$integration = is_array( $config ) ? ThirdPartyIntegration::from_array( $config ) : null;
			$taken       = false;
			foreach ( $candidates as $existing ) {
				$taken = $taken || ( $integration && $existing instanceof Integration && $existing->key() === $integration->key() );
			}
			if ( $integration && ! $taken ) {
				$candidates[] = $integration;
			}
		}

		foreach ( $candidates as $integration ) {
			if ( $integration instanceof Integration && $integration->detected() ) {
				$integration->register_context();
				$integration->hooks();
				self::$all[ $integration->key() ] = $integration;
			}
		}

		if ( is_admin() ) {
			IntegrationScreen::register_all( self::$all );
		}
	}

	/** Keep the short-interval check while any product is switched on. */
	public static function schedule_pickup(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}
		$wanted    = (bool) self::active();
		$scheduled = false !== as_next_scheduled_action( self::PICKUP_HOOK, [], Queue::GROUP );
		if ( $wanted && ! $scheduled ) {
			as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, self::PICKUP_EVERY, self::PICKUP_HOOK, [], Queue::GROUP );
		} elseif ( ! $wanted && $scheduled ) {
			as_unschedule_all_actions( self::PICKUP_HOOK, [], Queue::GROUP );
		}
	}

	public static function pick_up(): void {
		if ( ! Manager::available() || Queue::is_paused() ) {
			return;
		}
		foreach ( self::active() as $key => $integration ) {
			$integration->pick_up( self::PICKUP_LIMIT );
			Mover::resume( $key );
		}
	}

	/** Look for new files once a request that saves something has finished. */
	public static function watch_writes(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : '';
		if ( ! in_array( $method, [ 'post', 'put', 'patch', 'delete' ], true ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only searched for a word.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		// Form posts to admin-ajax.php name the product in the action instead.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only searched for a word.
		$uri .= isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? ' ' . wp_unslash( $_POST['action'] ) : '';
		foreach ( self::active() as $integration ) {
			$marker = $integration->request_marker();
			if ( '' !== $marker && false !== stripos( $uri, $marker ) && Manager::available() ) {
				add_action( 'shutdown', function () use ( $integration ) {
					// A busy site saves often: one look covers the requests around it.
					$recently = 'gemoffload_looked_' . str_replace( '.', '_', $integration->key() );
					if ( ! Queue::is_paused() && ! get_transient( $recently ) ) {
						set_transient( $recently, 1, self::RECENT_EVERY );
						$integration->pick_up( self::RECENT );
					}
				}, 5 );
			}
		}
	}

	/**
	 * Detected and switched on in Settings → Plugins.
	 *
	 * @return Integration[]
	 */
	public static function active(): array {
		return array_filter( self::$all, function ( Integration $i ) {
			return $i->enabled();
		} );
	}

	/**
	 * Detected and switched on, private bucket or not. Some products also
	 * keep public files in the cloud, which needs no private bucket.
	 *
	 * @return Integration[]
	 */
	public static function switched_on(): array {
		return array_filter( self::$all, function ( Integration $i ) {
			return $i->switched_on();
		} );
	}

	/**
	 * Detected and switched on, but waiting for a private bucket.
	 *
	 * @return Integration[]
	 */
	public static function waiting(): array {
		return array_filter( self::$all, function ( Integration $i ) {
			return $i->switched_on() && ! $i->enabled();
		} );
	}

	/**
	 * @param Integration[] $integrations
	 */
	public static function labels( array $integrations ): string {
		return implode( ', ', array_map( function ( Integration $i ) {
			return $i->label();
		}, $integrations ) );
	}

	/**
	 * Every detected product, switched on or not.
	 *
	 * @return Integration[]
	 */
	public static function detected(): array {
		return self::$all;
	}

	public static function get( string $key ): ?Integration {
		return self::$all[ $key ] ?? null;
	}

	/**
	 * Which active products use this attachment, and how.
	 *
	 * @return array<string,string[]> integration key => reasons
	 */
	public static function uses( int $attachment_id ): array {
		if ( ! isset( self::$uses[ $attachment_id ] ) ) {
			$out = [];
			foreach ( self::active() as $key => $integration ) {
				$reasons = $integration->uses( $attachment_id );
				if ( $reasons ) {
					$out[ $key ] = $reasons;
				}
			}
			self::$uses[ $attachment_id ] = $out;
		}
		return self::$uses[ $attachment_id ];
	}

	/**
	 * Whether any product that uses the attachment lets the current user
	 * open it. Null when no active product uses it.
	 */
	public static function grants( int $attachment_id ): ?bool {
		// Every detected product, switched on or not, and every kind: turning
		// a switch off stops new files going private, it never locks students
		// out of files that already are.
		$decided = null;
		foreach ( self::$all as $integration ) {
			if ( ! $integration->uses( $attachment_id, true ) ) {
				continue;
			}
			if ( $integration->grants( $attachment_id ) ) {
				return true;
			}
			$decided = false;
		}
		return $decided;
	}

	public static function forget( int $attachment_id = 0 ): void {
		if ( $attachment_id ) {
			unset( self::$uses[ $attachment_id ] );
		} else {
			self::$uses = [];
		}
	}

	/**
	 * Queue the check that brings every product file into line.
	 */
	public static function schedule_reconcile(): void {
		if ( self::$all ) {
			Queue::enqueue( Queue::RECONCILE, [ 0 ], 10 );
		}
	}
}
