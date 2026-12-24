<?php
namespace GemOffload\Integrations;

use GemOffload\Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GemBoards task attachments: private, opened by people who can see the card.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- GemBoards' own tables.
 */
final class GemBoards extends FolderIntegration {

	public function key(): string {
		return 'gemboards.attachments';
	}

	public function label(): string {
		return __( 'Task attachments', 'gemoffload' );
	}

	/**
	 * No page of its own: the switches live in GemBoards's settings, on the Cloud storage tab.
	 */
	public function menu_slug(): string {
		return '';
	}

	public function request_marker(): string {
		return 'gemboards';
	}

	protected function product(): string {
		return 'GemBoards';
	}

	protected function description(): string {
		return __( 'Files attached to cards. Kept in the private bucket and opened only by administrators and members of the card\'s project.', 'gemoffload' );
	}

	public function detected(): bool {
		return defined( 'GEMBOARDS_VERSION' );
	}

	public function hooks(): void {
		add_action( 'gemboards/task/attachment/created', [ $this, 'on_created' ], 10, 1 );
		// GemBoards' own "task/attachment/deleted" passes 0: it reads the ID after
		// clearing it. The record's generic hook passes the real one.
		add_action( 'gemboards/task_attachment/deleted', [ $this, 'on_deleted' ], 10, 1 );
	}

	public function on_created( $attachment_id ): void {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, file_url FROM %i WHERE id = %d', $this->table(), (int) $attachment_id ) );
		if ( $row ) {
			$this->store( (int) $row->id, self::path_for_url( (string) $row->file_url ) );
		}
	}

	public function on_deleted( $attachment_id ): void {
		$this->forget_file( (int) $attachment_id );
	}

	/** The same rule GemBoards applies to viewing a card. */
	public function may_open( int $source_id, int $user_id ): bool {
		if ( ! $user_id || ! user_can( $user_id, 'read' ) ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_gemboards' ) || user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT card.id FROM {$wpdb->prefix}gemboards_task_attachments file
			INNER JOIN {$wpdb->prefix}gemboards_cards card ON card.id = file.task_id
			INNER JOIN {$wpdb->prefix}gemboards_boards board ON board.id = card.board_id
			INNER JOIN {$wpdb->prefix}gemboards_roles role ON role.object_id = board.project_id AND role.object_type = 'project' AND role.user_id = %d
			WHERE file.id = %d",
			$user_id,
			$source_id
		) );
	}

	protected function own_files(): array {
		$out = [];
		foreach ( $this->rows() as $row ) {
			$path = self::path_for_url( (string) $row->file_url );
			if ( '' !== $path ) {
				$out[ (int) $row->id ] = $path;
			}
		}
		return $out;
	}

	public function reconcile_own_files(): void {
		if ( ! $this->enabled() || ! $this->has_table() ) {
			return;
		}
		parent::reconcile_own_files();
		$this->forget_orphans();
	}

	public function pick_up( int $limit ): void {
		parent::pick_up( $limit );
		if ( $this->enabled() && $this->has_table() ) {
			$this->forget_orphans();
		}
	}

	/** Cards and boards deleted with their attachments fire no hook. */
	private function forget_orphans(): void {
		$ids = array_map( 'intval', array_column( $this->rows(), 'id' ) );
		foreach ( $this->stored_items() as $item ) {
			if ( ! in_array( $item->source_id, $ids, true ) ) {
				Manager::queue_delete_object( $item );
			}
		}
	}

	/** @return object[] id and file_url of every task attachment */
	private function rows(): array {
		global $wpdb;
		return $this->has_table() ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, file_url FROM %i', $this->table() ) ) : [];
	}

	private function has_table(): bool {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table() ) ) === $this->table();
	}

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'gemboards_task_attachments';
	}
}
