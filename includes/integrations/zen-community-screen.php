<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;
use GemOffload\Items\Item;
use GemOffload\Items\ItemRepository;
use GemOffload\Jobs\Queue;
use GemOffload\Manager;
use GemOffload\Media\OldAddress;
use GemOffload\Settings;
use GemOffload\Utils\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ZenCommunity → Cloud storage: what is switched on, what is stored, and a
 * button that moves the files already on the server.
 */
final class ZenCommunityScreen {

	const PAGE = 'gemoffload-zencommunity';

	private ZenCommunity $integration;

	public function __construct( ZenCommunity $integration ) {
		$this->integration = $integration;
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'menu' ], 999 );
		add_action( 'admin_post_' . self::PAGE, [ $this, 'handle' ] );
	}

	public function menu(): void {
		// ZenCommunity's menu is registered under its settings page.
		add_submenu_page( 'zencommunity-settings', __( 'Cloud storage', 'gemoffload' ), __( 'Cloud storage', 'gemoffload' ), 'manage_options', self::PAGE, [ $this, 'render' ] );
	}

	public function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'gemoffload' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::PAGE );

		$task = isset( $_POST['task'] ) ? sanitize_key( wp_unslash( $_POST['task'] ) ) : '';
		if ( 'save' === $task ) {
			$this->save( isset( $_POST['on'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['on'] ) ) : [] );
		} elseif ( 'move' === $task ) {
			$this->integration->start_sync();
		} elseif ( 'retry' === $task ) {
			Queue::enqueue( Queue::REQUEUE, [ 'failed', 0 ] );
		}

		wp_safe_redirect( add_query_arg( [
			'page' => self::PAGE,
			'done' => $task,
		], admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * @param string[] $on Checked boxes: "context" or "context:kind".
	 */
	private function save( array $on ): void {
		$contexts = [];
		foreach ( $this->integration->contexts() as $key ) {
			$context = Contexts::get( $key );
			$kinds   = [];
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
		Settings::save( [ 'contexts' => $contexts ] );
		Contexts::set_arg( ZenCommunity::OPEN, 'remove_public', Contexts::kind_enabled( ZenCommunity::OPEN, 'remove_copies' ) );
	}

	/** @return array<string,array{stored:int,waiting:int,failed:int,removed:int,bytes:int}> */
	private function counts(): array {
		global $wpdb;
		$out = [];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GemOffload's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT source_type, status, local_state, COUNT(*) AS n, COALESCE(SUM(size_bytes),0) AS b FROM %i WHERE source_type LIKE %s GROUP BY source_type, status, local_state", ItemRepository::table(), 'zencommunity.%' ) );
		foreach ( (array) $rows as $row ) {
			$c = $out[ $row->source_type ] ?? [
				'stored'  => 0,
				'waiting' => 0,
				'failed'  => 0,
				'removed' => 0,
				'bytes'   => 0,
			];
			if ( Item::SYNCED === $row->status ) {
				$c['stored']  += (int) $row->n;
				$c['bytes']   += (int) $row->b;
				$c['removed'] += 'removed' === $row->local_state ? (int) $row->n : 0;
			} elseif ( Item::FAILED === $row->status ) {
				$c['failed'] += (int) $row->n;
			} else {
				$c['waiting'] += (int) $row->n;
			}
			$out[ $row->source_type ] = $c;
		}
		return $out;
	}

	public function render(): void {
		$counts = $this->counts();
		$state  = ZenCommunity::state();
		$action = admin_url( 'admin-post.php' );

		echo '<div class="wrap"><h1>' . esc_html__( 'Cloud storage', 'gemoffload' ) . '</h1>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a notice.
		if ( 'save' === ( $_GET['done'] ?? '' ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'gemoffload' ) . '</p></div>';
		}
		if ( ! Manager::available() ) {
			$this->notice( __( 'Connect a bucket and switch cloud storage on under GemOffload → Settings → Connection.', 'gemoffload' ) );
		} elseif ( ! Settings::has_private_bucket() ) {
			$this->notice( __( 'There is no usable private bucket, so private and live chat files stay on this server.', 'gemoffload' ) );
		}
		if ( Manager::available() && ! Manager::public_base_url( (string) Settings::value( 'buckets.public.name', '' ) ) ) {
			$this->notice( __( 'The public bucket has no public address. Add a Public URL under Connection, or public files keep being served from this server.', 'gemoffload' ) );
		}
		if ( OldAddress::failing() ) {
			$this->notice( __( 'This server doesn\'t pass some missing files to WordPress, so those server copies are kept.', 'gemoffload' ) );
		}

		echo '<form method="post" action="' . esc_url( $action ) . '">';
		wp_nonce_field( self::PAGE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::PAGE ) . '" /><input type="hidden" name="task" value="save" />';
		foreach ( $this->integration->contexts() as $key ) {
			$context = Contexts::get( $key );
			$c       = $counts[ $key ] ?? null;
			echo '<h2>' . esc_html( $context['label'] ) . '</h2><p>' . esc_html( $context['description'] ) . '</p>';
			echo '<p><strong>' . esc_html( $c ? sprintf(
				/* translators: 1: files stored, 2: total size, 3: waiting, 4: failed, 5: removed from server */
				__( '%1$d stored (%2$s), %3$d waiting, %4$d failed, %5$d removed from this server', 'gemoffload' ),
				$c['stored'],
				Helper::format_bytes( $c['bytes'] ),
				$c['waiting'],
				$c['failed'],
				$c['removed']
			) : __( 'Nothing stored yet.', 'gemoffload' ) ) . '</strong></p><fieldset>';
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
		submit_button( __( 'Save changes', 'gemoffload' ) );
		echo '</form>';

		echo '<hr /><h2>' . esc_html__( 'Existing files', 'gemoffload' ) . '</h2>';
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
		$this->button( 'move', __( 'Move existing files', 'gemoffload' ), $action );
		if ( array_sum( array_column( $counts, 'failed' ) ) ) {
			$this->button( 'retry', __( 'Retry failed uploads', 'gemoffload' ), $action );
		}
		echo '</div>';
	}

	private function notice( string $text ): void {
		echo '<div class="notice notice-warning"><p>' . esc_html( $text ) . '</p></div>';
	}

	private function button( string $task, string $label, string $action ): void {
		echo '<form method="post" action="' . esc_url( $action ) . '" style="display:inline-block;margin-right:8px">';
		wp_nonce_field( self::PAGE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::PAGE ) . '" /><input type="hidden" name="task" value="' . esc_attr( $task ) . '" />';
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form>';
	}
}
