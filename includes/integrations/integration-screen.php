<?php
namespace GemOffload\Integrations;

use GemOffload\Backups\Readiness;
use GemOffload\Contexts;
use GemOffload\Jobs\Queue;
use GemOffload\Manager;
use GemOffload\Media\OldAddress;
use GemOffload\Settings;
use GemOffload\Utils\Conflicts;
use GemOffload\Utils\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Cloud storage" under a product's own admin menu: what is switched on, what
 * is stored, and a button that moves the files already on the server.
 */
final class IntegrationScreen {

	const PREFIX = 'cloud-storage-';

	private string $menu;

	/** @var Integration[] */
	private array $integrations;

	/**
	 * @param Integration[] $integrations The ones sharing this menu.
	 */
	public function __construct( string $menu, array $integrations ) {
		$this->menu         = $menu;
		$this->integrations = $integrations;
	}

	/**
	 * One page per product menu.
	 *
	 * @param Integration[] $integrations
	 */
	public static function register_all( array $integrations ): void {
		$menus = [];
		foreach ( $integrations as $integration ) {
			if ( '' !== $integration->menu_slug() ) {
				$menus[ $integration->menu_slug() ][] = $integration;
			}
		}
		foreach ( $menus as $menu => $list ) {
			( new self( $menu, $list ) )->register();
		}
	}

	public function page(): string {
		return self::PREFIX . $this->menu;
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'menu' ], 999 );
		add_action( 'admin_post_' . $this->page(), [ $this, 'handle' ] );
		add_action( 'admin_footer', [ $this, 'keep_in_menu' ] );
	}

	public function menu(): void {
		add_submenu_page( $this->menu, __( 'Cloud storage', 'gemoffload' ), __( 'Cloud storage', 'gemoffload' ), 'manage_options', $this->page(), [ $this, 'render' ] );
	}

	/**
	 * Some products redraw their sidebar menu in the browser from their own
	 * list, which drops the link. Put it back whenever it goes missing.
	 */
	public function keep_in_menu(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$args = wp_json_encode( [
			'menu'  => 'toplevel_page_' . $this->menu,
			'page'  => $this->page(),
			'url'   => admin_url( 'admin.php?page=' . $this->page() ),
			'label' => __( 'Cloud storage', 'gemoffload' ),
		] );
		wp_print_inline_script_tag( '( function ( o ) {
	var top = document.getElementById( o.menu );
	if ( ! top ) {
		return;
	}
	function add() {
		var found = top.querySelectorAll( "a[href$=\'page=" + o.page + "\']" );
		var ours = top.querySelector( "li[data-gemoffload]" );
		if ( found.length ) {
			// The product shows the link itself after all: one is enough.
			if ( ours && found.length > 1 ) {
				ours.remove();
			}
			return;
		}
		// The menu\'s own list, not a fly-out nested inside one of its items.
		var list = top.querySelector( ":scope > ul.wp-submenu" );
		if ( ! list ) {
			return;
		}
		var item = document.createElement( "li" ), link = document.createElement( "a" );
		item.setAttribute( "data-gemoffload", "" );
		link.href = o.url;
		link.textContent = o.label;
		item.appendChild( link );
		list.appendChild( item );
	}
	add();
	new MutationObserver( add ).observe( top, { childList: true, subtree: true } );
}( ' . $args . ' ) );' );
	}

	public function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'gemoffload' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( $this->page() );

		$task = isset( $_POST['task'] ) ? sanitize_key( wp_unslash( $_POST['task'] ) ) : '';
		$on   = isset( $_POST['on'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['on'] ) ) : [];

		// Switching a file type on, or moving the files already here, starts
		// moving data off this server: a backup comes first.
		if ( ( 'move' === $task || ( 'save' === $task && $this->switches_on( $on ) ) ) && Readiness::guard( ! empty( $_POST['acknowledge_backup'] ) ) ) {
			wp_safe_redirect( add_query_arg( [
				'page' => $this->page(),
				'done' => 'backup',
			], admin_url( 'admin.php' ) ) );
			exit;
		}

		if ( 'save' === $task ) {
			$this->save( $on );
		} elseif ( 'move' === $task ) {
			$only = isset( $_POST['only'] ) ? sanitize_text_field( wp_unslash( $_POST['only'] ) ) : '';
			foreach ( $this->integrations as $integration ) {
				if ( $integration->key() === $only ) {
					$integration->start_move();
				}
			}
		} elseif ( 'retry' === $task ) {
			Queue::enqueue( Queue::REQUEUE, [ 'failed', 0 ] );
		}

		wp_safe_redirect( add_query_arg( [
			'page' => $this->page(),
			'done' => $task,
		], admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Whether the checked boxes switch on something that is off now.
	 *
	 * @param string[] $on Checked boxes: "context" or "context:kind".
	 */
	private function switches_on( array $on ): bool {
		foreach ( $this->integrations as $integration ) {
			foreach ( $integration->contexts() as $key ) {
				$context = Contexts::get( $key );
				if ( ! $context || ! empty( $context['internal'] ) ) {
					continue;
				}
				$boxes = $context['kinds'] ? $context['kinds'] : [ '' => [ 'enabled' => true ] ];
				foreach ( $boxes as $kind => $info ) {
					$value = '' === $kind ? $key : $key . ':' . $kind;
					$now   = $context['enabled'] && ( '' === $kind || ! empty( $info['enabled'] ) );
					if ( ! $now && in_array( $value, $on, true ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * @param string[] $on Checked boxes: "context" or "context:kind".
	 */
	public function save( array $on ): void {
		$contexts = [];
		foreach ( $this->integrations as $integration ) {
			foreach ( $integration->contexts() as $key ) {
				$context = Contexts::get( $key );
				// An internal part follows the switches of another one.
				if ( ! $context || ! empty( $context['internal'] ) ) {
					continue;
				}
				$kinds = [];
				foreach ( array_keys( (array) $context['kinds'] ) as $kind ) {
					$kinds[ $kind ] = in_array( $key . ':' . $kind, $on, true );
				}
				// A part with file types is on when any of them is.
				$real             = array_diff_key( $kinds, [ 'remove_copies' => true ] );
				$contexts[ $key ] = [
					'enabled'    => $kinds ? in_array( true, $real, true ) : in_array( $key, $on, true ),
					'visibility' => $context['visibility'],
					'kinds'      => $kinds,
				];
			}
		}
		Settings::save( [ 'contexts' => $contexts ] );
		foreach ( $this->integrations as $integration ) {
			$integration->after_save();
		}
	}

	public function render(): void {
		$action = admin_url( 'admin-post.php' );

		echo '<div class="wrap"><h1>' . esc_html__( 'Cloud storage', 'gemoffload' ) . '</h1>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a notice.
		if ( 'save' === ( $_GET['done'] ?? '' ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'gemoffload' ) . '</p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a notice.
		if ( 'backup' === ( $_GET['done'] ?? '' ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Nothing was changed.', 'gemoffload' ) . '</strong> '
				. esc_html( trim( Readiness::status()['reason'] . ' ' . __( 'Back up the site first, or tick the box that says you have a backup of your own.', 'gemoffload' ) ) ) . '</p></div>';
		}
		$this->backup_notice();
		$this->warnings();

		echo '<form method="post" action="' . esc_url( $action ) . '">';
		$this->fields( 'save' );
		foreach ( $this->integrations as $integration ) {
			foreach ( $integration->contexts() as $key ) {
				$this->switches( $key );
			}
		}
		submit_button( __( 'Save changes', 'gemoffload' ) );
		echo '</form>';

		echo '<hr /><h2>' . esc_html__( 'Your files', 'gemoffload' ) . '</h2>';
		$failed = 0;
		foreach ( $this->integrations as $integration ) {
			$counts  = $integration->counts();
			$failed += $counts['failed'];
			$this->progress( $integration, $counts, $action );
		}
		if ( $failed ) {
			$this->button( 'retry', __( 'Retry failed uploads', 'gemoffload' ), $action );
		}
		echo '</div>';
	}

	private function warnings(): void {
		$private = false;
		$public  = false;
		$media   = false;
		foreach ( $this->integrations as $integration ) {
			$media = $media || (bool) $integration->kinds();
			foreach ( $integration->contexts() as $key ) {
				$visibility = Contexts::get( $key )['visibility'] ?? '';
				$private    = $private || 'private' === $visibility;
				$public     = $public || 'public' === $visibility;
			}
		}

		if ( ! Manager::available() ) {
			$this->notice( __( 'Connect a bucket and switch cloud storage on under GemOffload → Settings → Connection.', 'gemoffload' ) );
		} elseif ( $private && ! Settings::has_private_bucket() ) {
			$this->notice( __( 'There is no usable private bucket, so private files stay on this server.', 'gemoffload' ) );
		}
		if ( $public && Manager::available() && ! Manager::public_base_url( (string) Settings::value( 'buckets.public.name', '' ) ) ) {
			$this->notice( __( 'The public bucket has no public address. Add a Public URL under Connection, or public files keep being served from this server.', 'gemoffload' ) );
		}
		if ( $media && Conflicts::active() ) {
			/* translators: %s: plugin names */
			$this->notice( sprintf( __( 'Files in the media library are not moved while %s is active.', 'gemoffload' ), implode( ', ', Conflicts::active() ) ) );
		}
		foreach ( $this->integrations as $integration ) {
			array_map( [ $this, 'notice' ], $integration->warnings() );
		}
		if ( OldAddress::failing() ) {
			$this->notice( __( 'This server doesn\'t pass some missing files to WordPress, so those server copies are kept.', 'gemoffload' ) );
		}
	}

	private function switches( string $key ): void {
		$context = Contexts::get( $key );
		if ( ! $context || ! empty( $context['internal'] ) ) {
			return;
		}
		echo '<h2>' . esc_html( $context['label'] ) . '</h2><p>' . esc_html( $context['description'] ) . '</p><fieldset>';
		$boxes = $context['kinds'] ? $context['kinds'] : [ '' => [ 'label' => $context['label'], 'enabled' => true ] ];
		foreach ( $boxes as $kind => $info ) {
			$value   = '' === $kind ? $key : $key . ':' . $kind;
			$checked = $context['enabled'] && ( '' === $kind || ! empty( $info['enabled'] ) );
			echo '<p><label><input type="checkbox" name="on[]" value="' . esc_attr( $value ) . '" ' . checked( $checked, true, false ) . ' /> ' . esc_html( $info['label'] ) . '</label>';
			if ( ! empty( $info['description'] ) ) {
				echo '<br /><span class="description">' . esc_html( $info['description'] ) . '</span>';
			}
			echo '</p>';
		}
		echo '</fieldset>';
	}

	private function progress( Integration $integration, array $counts, string $action ): void {
		$state = $integration->move_state();
		if ( count( $this->integrations ) > 1 ) {
			echo '<h3>' . esc_html( $integration->label() ) . '</h3>';
		}
		echo '<p><strong>' . esc_html( sprintf(
			/* translators: 1: files stored, 2: total size, 3: waiting, 4: failed, 5: removed from server */
			__( '%1$d stored (%2$s), %3$d waiting, %4$d failed, %5$d removed from this server', 'gemoffload' ),
			$counts['stored'],
			Helper::format_bytes( $counts['bytes'] ),
			$counts['waiting'],
			$counts['failed'],
			$counts['removed']
		) ) . '</strong></p>';

		if ( 'running' === $state['status'] ) {
			/* translators: 1: files checked, 2: files in total */
			echo '<p>' . esc_html( sprintf( __( 'Working: %1$d of %2$d files checked. Reload to update.', 'gemoffload' ), $state['done'], $state['total'] ) ) . '</p>';
			echo '<progress max="' . esc_attr( (string) max( 1, $state['total'] ) ) . '" value="' . esc_attr( (string) $state['done'] ) . '" style="width:320px"></progress>';
		} elseif ( 'done' === $state['status'] ) {
			/* translators: %d: files checked */
			echo '<p>' . esc_html( sprintf( __( 'Last run checked %d files. Uploads continue in the background.', 'gemoffload' ), $state['done'] ) ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Copies the files already on this server to the cloud, according to the switches above.', 'gemoffload' ) . '</p>';
		}
		$this->button( 'move', __( 'Move existing files', 'gemoffload' ), $action, $integration->key() );
	}

	private function fields( string $task, string $only = '' ): void {
		wp_nonce_field( $this->page() );
		echo '<input type="hidden" name="action" value="' . esc_attr( $this->page() ) . '" /><input type="hidden" name="task" value="' . esc_attr( $task ) . '" />';
		if ( '' !== $only ) {
			echo '<input type="hidden" name="only" value="' . esc_attr( $only ) . '" />';
		}
		$this->acknowledge( $task );
	}

	/** One look at the backup state per page. */
	private function backup(): array {
		static $status = null;
		return $status ?? ( $status = Readiness::status() );
	}

	/**
	 * Without a recent backup, moving files asks for a tick that says there is
	 * one. Saving only needs it when it switches something on; the server
	 * checks that, so the box there is not required.
	 */
	private function acknowledge( string $task ): void {
		if ( ! in_array( $task, [ 'save', 'move' ], true ) || $this->backup()['ok'] ) {
			return;
		}
		echo '<p><label><input type="checkbox" name="acknowledge_backup" value="1"' . ( 'move' === $task ? ' required' : '' ) . ' /> '
			. esc_html( 'move' === $task
				? __( 'I have a recent backup of my own that I can restore.', 'gemoffload' )
				: __( 'I have a recent backup of my own that I can restore. Needed to switch a file type on.', 'gemoffload' ) )
			. '</label></p>';
	}

	/** Shown until backups are set up. */
	private function backup_notice(): void {
		$status = $this->backup();
		// Once backups are set up the page stays quiet; moving files still asks for a recent one.
		if ( $status['set_up'] ) {
			return;
		}
		$url = admin_url( 'admin.php?page=gemoffload-settings&tab=backups' );
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Back up this site first.', 'gemoffload' ) . '</strong> '
			. esc_html__( 'Moving files to the cloud changes the database and can remove the copies on this server. A recent backup is how you recover if something goes wrong.', 'gemoffload' )
			. ' ' . esc_html( $status['reason'] ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Set up backups', 'gemoffload' ) . '</a></p></div>';
	}

	private function notice( string $text ): void {
		echo '<div class="notice notice-warning inline"><p>' . esc_html( $text ) . '</p></div>';
	}

	private function button( string $task, string $label, string $action, string $only = '' ): void {
		echo '<form method="post" action="' . esc_url( $action ) . '" style="display:inline-block;margin-right:8px">';
		$this->fields( $task, $only );
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form>';
	}
}
