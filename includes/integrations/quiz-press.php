<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * QuizPress file-upload answers. The answer is a media library file, so it is
 * made private there: open to the student, the quiz author and editors.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- QuizPress's own tables.
 */
final class QuizPress extends Integration {

	const KEY = 'quizpress.submissions';

	public function key(): string {
		return self::KEY;
	}

	public function label(): string {
		return __( 'QuizPress', 'gemoffload' );
	}

	public function detected(): bool {
		return defined( 'QUIZPRESS_VERSION' );
	}

	public function kinds(): array {
		return [];
	}

	public function menu_slug(): string {
		return 'quizpress';
	}

	public function request_marker(): string {
		return 'quizpress';
	}

	public function register_context(): void {
		Contexts::register( self::KEY, [
			'label'       => __( 'Student answer files', 'gemoffload' ),
			'product'     => 'QuizPress',
			'description' => __( 'Files students upload as quiz answers. Kept in the private bucket and opened only by the student, the quiz author and editors. QuizPress keeps only certificate fonts and temporary files in its own uploads folder; those stay on this server.', 'gemoffload' ),
			'visibility'  => 'private',
			'source'      => 'QuizPress',
			'locked'      => [ 'visibility' ],
			'opt_in'      => true,
		] );
	}

	public function hooks(): void {
		// QuizPress fires no action when it saves an answer, so look once the request ends.
		add_action( 'admin_init', [ $this, 'watch_answers' ] );
	}

	public function watch_answers(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides whether to look; changes nothing itself.
		$action = isset( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( wp_doing_ajax() && false !== strpos( $action, 'insert_quiz_answer' ) ) {
			$user = get_current_user_id();
			add_action( 'shutdown', function () use ( $user ) {
				$this->protect( $this->answer_files( $user ) );
			}, 5 );
		}
	}

	public function uses( int $attachment_id, bool $all_kinds = false ): array {
		$reasons = [];
		foreach ( $this->answers_with( $attachment_id ) as $answer ) {
			/* translators: %s: quiz title */
			$reasons[] = sprintf( __( 'Answer file of quiz "%s"', 'gemoffload' ), get_the_title( (int) $answer->quiz_id ) );
		}
		return array_values( array_unique( $reasons ) );
	}

	public function grants( int $attachment_id ): bool {
		$user = get_current_user_id();
		if ( ! $user ) {
			return false;
		}
		foreach ( $this->answers_with( $attachment_id ) as $answer ) {
			if ( (int) $answer->user_id === $user || current_user_can( 'edit_post', (int) $answer->quiz_id ) ) {
				return true;
			}
		}
		return false;
	}

	public function all_attachment_ids(): array {
		return $this->answer_files( 0 );
	}

	/**
	 * Attachment IDs given as file answers, by one student or by anyone.
	 *
	 * @return int[]
	 */
	private function answer_files( int $user_id ): array {
		if ( ! $this->has_tables() ) {
			return [];
		}
		global $wpdb;
		$sql = "SELECT a.answer, a.user_id FROM {$wpdb->prefix}quizpress_attempt_answers a
			INNER JOIN {$wpdb->prefix}quizpress_questions q ON q.question_id = a.question_id
			WHERE q.question_type = 'file_upload'";
		if ( $user_id ) {
			$sql .= $wpdb->prepare( ' AND a.user_id = %d', $user_id );
		}
		$ids = [];
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed text plus a prepared clause.
		foreach ( (array) $wpdb->get_results( $sql ) as $row ) {
			$id = self::attachment_in( (string) $row->answer );
			// A student can only turn their own upload private.
			if ( $id && 'attachment' === get_post_type( $id ) && (int) get_post_field( 'post_author', $id ) === (int) $row->user_id ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * @return object[] user_id and quiz_id of every answer naming this file.
	 */
	private function answers_with( int $attachment_id ): array {
		if ( ! $this->has_tables() ) {
			return [];
		}
		global $wpdb;
		$author = (int) get_post_field( 'post_author', $attachment_id );
		return (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT a.user_id, a.quiz_id FROM {$wpdb->prefix}quizpress_attempt_answers a
			INNER JOIN {$wpdb->prefix}quizpress_questions q ON q.question_id = a.question_id
			WHERE q.question_type = 'file_upload' AND a.user_id = %d AND a.answer IN (%s, %s)",
			$author,
			(string) $attachment_id,
			'"' . $attachment_id . '"'
		) );
	}

	/** The stored answer is the file's ID as JSON: 12 or "12". */
	private static function attachment_in( string $answer ): int {
		$value = json_decode( stripslashes( $answer ), true );
		return is_numeric( $value ) ? (int) $value : 0;
	}

	private function has_tables(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'quizpress_attempt_answers';
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}
}
