<?php
namespace GemOffload;

use GemOffload\Admin\Assets;
use GemOffload\Admin\Menu;
use GemOffload\Admin\Notices;
use GemOffload\Api\BackupController;
use GemOffload\Api\IntegrationController;
use GemOffload\Api\RestController;
use GemOffload\Backups\Backups;
use GemOffload\Backups\Gate;
use GemOffload\Integrations\Integrations;
use GemOffload\Jobs\Queue;
use GemOffload\Media\MediaHooks;
use GemOffload\Media\PrivateDelivery;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boots every module once WordPress and Action Scheduler are loaded.
 */
final class Plugin {

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Before other plugins write anything: close the site while a restore swaps data.
		add_action( 'plugins_loaded', [ Gate::class, 'check' ], -1000 );
		add_action( 'plugins_loaded', [ $this, 'boot' ], 20 );
	}

	public function boot(): void {
		Installer::maybe_upgrade();

		// Context labels are translated, so they wait for init. Early in init, though:
		// StoreEngine answers a download link at init priority -1, so the products'
		// download hooks have to be in place before that.
		add_action( 'init', [ $this, 'register_contexts' ], -2 );

		Queue::init();
		Integrations::init();
		Backups::init();
		BackupController::init();
		IntegrationController::init();
		MediaHooks::init();
		Compat\GemCrm::init();
		PrivateDelivery::init();
		\GemOffload\Media\OldAddress::init();
		RestController::init();

		// Before the reconcile below, so nothing moves into a public bucket.
		add_action( 'gemoffload/settings_saved', [ Security\BucketCheck::class, 'refresh' ], 5, 0 );

		// A context switched back on, or a bucket just connected.
		add_action( 'gemoffload/settings_saved', [ Integrations::class, 'schedule_reconcile' ] );

		if ( is_admin() ) {
			( new Menu() )->register();
			( new Assets() )->register();
			\GemOffload\Integrations\ProductSettings::init();
			Notices::init();
			Admin\MediaActions::init();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'gemoffload', Cli\Command::class );
			\WP_CLI::add_command( 'gemoffload backup', Cli\BackupCommand::class );
		}
	}

	public function register_contexts(): void {
		Contexts::register_defaults();

		/**
		 * Fires once the storage API is ready (init, priority -2). Products
		 * register their file contexts here with Manager::register_context().
		 */
		do_action( 'gemoffload/loaded', GEMOFFLOAD_VERSION );
	}

}
