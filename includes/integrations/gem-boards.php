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

	public function reconcile_own_files(): void {
		global $wpdb;
		if ( ! $this->enabled() || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table() ) ) !== $this->table() ) {
			return;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, file_url FROM %i', $this->table() ) );
		$ids  = [];
		foreach ( (array) $rows as $row ) {
			$ids[] = (int) $row->id;
			$this->store( (int) $row->id, self::path_for_url( (string) $row->file_url ) );
		}
		$this->retry_removals();

		// Cards deleted with their attachments fire no hook.
		foreach ( $this->stored_items() as $item ) {
			if ( ! in_array( $item->source_id, $ids, true ) ) {
				Manager::queue_delete_object( $item );
			}
		}
	}

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'gemboards_task_attachments';
	}
}
