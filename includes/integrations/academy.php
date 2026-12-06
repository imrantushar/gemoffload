<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;
use GemOffload\Media\MediaHooks;
use GemOffload\Media\UrlRewriter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Academy LMS: course content is private.
 *
 * Private: lesson videos (self-hosted) and their subtitles, lesson
 * attachments, assignment files, student assignment submissions, course
 * attachments, quiz pictures and audio, and files placed in the text of
 * lessons and assignments.
 * Public: course thumbnails, lesson featured images, intro videos, avatars.
 *
 * Who can open a private file, checked on every click:
 *  - lesson files: anyone Academy lets into one of the lessons using it
 *    (enrolled, the course instructor, a public course, a preview lesson),
 *    unless content drip or the course timer holds that lesson back;
 *  - assignment and quiz files: the same for the assignment or quiz;
 *  - course attachments: enrolled students and the course instructors;
 *  - submissions: the student who submitted and the course's instructors;
 *  - always: administrators and anyone who can edit the file.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery -- Academy's own meta tables, looked up by value.
 */
final class Academy extends Integration {

	const KEY = 'academy.course_files';

	const COURSE_FILES = 'academy_course_attachments';

	/** @var array<string,int[]> per-request cache of topic => course ids */
	private array $courses = [];

	/** @var array<int,array<int,array{0:string,1:int}>>|null file => topics whose text has it */
	private ?array $in_text = null;

	public function key(): string {
		return self::KEY;
	}

	public function label(): string {
		return __( 'Academy LMS', 'gemoffload' );
	}

	public function detected(): bool {
		return defined( 'ACADEMY_VERSION' ) && class_exists( '\Academy\Helper' );
	}

	/** Lesson meta role => kind switch. */
	const ROLE_KIND = [
		'video'      => 'lesson_videos',
		'subtitle'   => 'subtitles',
		'attachment' => 'lesson_attachments',
	];

	public function kinds(): array {
		return [
			'lesson_videos'      => [
				'label'       => __( 'Lesson videos', 'gemoffload' ),
				'description' => __( 'Self-hosted videos played in lessons, picked from the media library or given as an address on this site. Links last at least 4 hours so a long lesson keeps playing.', 'gemoffload' ),
			],
			'subtitles'          => [
				'label'       => __( 'Video subtitles', 'gemoffload' ),
				'description' => __( 'Caption files (.vtt) of lesson videos, streamed through this site.', 'gemoffload' ),
			],
			'lesson_attachments' => [
				'label'       => __( 'Lesson attachments', 'gemoffload' ),
				'description' => __( 'Paid materials attached to lessons: PDFs, slides, ZIPs.', 'gemoffload' ),
			],
			'assignment_files'   => [
				'label'       => __( 'Assignment files', 'gemoffload' ),
				'description' => __( 'Files instructors attach to assignments.', 'gemoffload' ),
			],
			'submissions'        => [
				'label'       => __( 'Assignment submissions', 'gemoffload' ),
				'description' => __( 'Files students submit. Only the student and the course instructors can open them.', 'gemoffload' ),
			],
			'course_attachments' => [
				'label'       => __( 'Course attachments', 'gemoffload' ),
				'description' => __( 'Files attached to a whole course (Multimedia Attachment add-on). Opened by enrolled students and the course instructors.', 'gemoffload' ),
				'opt_in'      => true,
			],
			'quiz_media'         => [
				'label'       => __( 'Quiz pictures and audio', 'gemoffload' ),
				'description' => __( 'Question pictures, question audio and answer pictures, opened by people who may take the quiz.', 'gemoffload' ),
				'opt_in'      => true,
			],
			'content_files'      => [
				'label'       => __( 'Files in lesson and assignment text', 'gemoffload' ),
				'description' => __( 'Pictures, videos and documents placed in the text. A file also used as a featured picture stays public; one you also show on a public page should not be placed in a lesson.', 'gemoffload' ),
				'opt_in'      => true,
			],
			AcademyScorm::KIND   => [
				'label'       => __( 'SCORM packages (stay on this server)', 'gemoffload' ),
				'description' => __( 'Academy LMS Pro packages open only for people who may take the course. The web server has to pass their requests to WordPress.', 'gemoffload' ),
				'opt_in'      => true,
			],
		];
	}

	/**
	 * No page of its own under the Academy menu: the switches live in Academy's
	 * Settings, on the Cloud storage tab.
	 */
	public function menu_slug(): string {
		return '';
	}

	public function request_marker(): string {
		return 'academy';
	}

	public function register_context(): void {
		Contexts::register( self::KEY, [
			'label'       => __( 'Academy LMS course files', 'gemoffload' ),
			'description' => __( 'Lesson videos, subtitles and attachments, assignment files, student submissions and the other course files switched on below. Kept in the private bucket and opened only by people Academy currently lets in, the course instructors and admins.', 'gemoffload' ),
			'visibility'  => 'private',
			'source'      => 'Academy LMS',
			'locked'      => [ 'visibility' ],
			'kinds'       => $this->kinds(),
		] );
	}

	/** Protecting SCORM packages needs no bucket. */
	public function warnings(): array {
		if ( ! AcademyScorm::on() || AcademyScorm::protected_by_server() ) {
			return [];
		}
		/* translators: %s: a web server configuration line */
		return [ sprintf( __( 'SCORM packages are still open to anyone with their address: this server sends them without asking WordPress. On nginx, add this line to the site configuration, above other location rules, and reload it: %s', 'gemoffload' ), AcademyScorm::nginx_rule() ) ];
	}

	public function hooks(): void {
		( new AcademyScorm( function ( int $lesson ) {
			return $this->courses_with( $lesson, 'lesson' );
		} ) )->register();

		// The course builder saves lessons through Academy's REST API.
		add_filter( 'rest_request_after_callbacks', [ $this, 'after_rest' ], 10, 3 );

		// Assignment files and submissions are ordinary post and comment meta.
		add_action( 'added_post_meta', [ $this, 'on_post_meta' ], 10, 4 );
		add_action( 'updated_post_meta', [ $this, 'on_post_meta' ], 10, 4 );
		add_action( 'save_post_academy_assignments', [ $this, 'on_assignment_saved' ], 10, 1 );
		add_action( 'added_comment_meta', [ $this, 'on_comment_meta' ], 10, 4 );
		add_action( 'updated_comment_meta', [ $this, 'on_comment_meta' ], 10, 4 );

		// Catch anything saved another way (imports, older builders) the first
		// time it is shown. Cheap once the files are already protected.
		add_action( 'academy/frontend/before_render_lesson', [ $this, 'on_render_lesson' ], 5, 3 );
		add_action( 'academy/templates/curriculums/before_render_lesson_content', [ $this, 'on_render_lesson' ], 5, 3 );
		add_action( 'academy_pro_assignments/frontend/before_render_assignment', [ $this, 'on_render_assignment' ], 5, 2 );
	}

	// ── Events ──────────────────────────────────────────────────────────────

	public function after_rest( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || is_wp_error( $response ) || 'GET' === $request->get_method() ) {
			return $response;
		}
		if ( preg_match( '#^/academy/v1/(quiz|question)#', $request->get_route() ) ) {
			if ( $this->kind_on( 'quiz_media' ) ) {
				$this->protect( $this->quiz_media_ids() );
			}
			return $response;
		}
		if ( ! preg_match( '#^/academy/v1/lessons(?:/(\d+))?$#', $request->get_route(), $m ) ) {
			return $response;
		}

		$lesson_id = (int) ( $m[1] ?? 0 );
		if ( ! $lesson_id ) {
			$data      = $response instanceof \WP_REST_Response ? $response->get_data() : $response;
			$lesson_id = (int) ( is_array( $data ) ? ( $data['ID'] ?? $data['id'] ?? 0 ) : ( $data->ID ?? $data->id ?? 0 ) );
		}
		if ( $lesson_id ) {
			$this->in_text = null;
			$this->protect( $this->lesson_attachment_ids( $lesson_id ) );
		}

		return $response;
	}

	public function on_post_meta( $meta_id, $object_id, $meta_key, $meta_value ): void {
		if ( 'academy_assignment_attachment' === $meta_key ) {
			$this->protect( [ (int) $meta_value ] );
		} elseif ( self::COURSE_FILES === $meta_key ) {
			$this->protect( self::id_list( $meta_value ) );
		}
	}

	public function on_assignment_saved( $assignment_id ): void {
		if ( $this->kind_on( 'content_files' ) ) {
			$this->in_text = null;
			$this->protect( self::files_in( (string) get_post_field( 'post_content', (int) $assignment_id ) ) );
		}
	}

	public function on_comment_meta( $meta_id, $object_id, $meta_key, $meta_value ): void {
		if ( 'academy_pro_assignment_attachment' === $meta_key ) {
			$this->protect( [ (int) $meta_value ] );
		}
	}

	public function on_render_lesson( $lesson, $course_id = 0, $lesson_id = 0 ): void {
		$lesson_id = (int) ( $lesson_id ?: ( is_array( $lesson ) ? ( $lesson['ID'] ?? 0 ) : 0 ) );
		if ( $lesson_id ) {
			$this->protect( $this->lesson_attachment_ids( $lesson_id ) );
		}
	}

	public function on_render_assignment( $course_id, $assignment_id ): void {
		$this->protect( [ (int) get_post_meta( (int) $assignment_id, 'academy_assignment_attachment', true ) ] );
	}

	// ── Integration ─────────────────────────────────────────────────────────

	public function uses( int $attachment_id, bool $all_kinds = false ): array {
		$reasons = [];
		$roles   = [
			/* translators: %s: lesson title. */
			'video'      => __( 'Video of lesson "%s"', 'gemoffload' ),
			/* translators: %s: lesson title. */
			'subtitle'   => __( 'Subtitles of lesson "%s"', 'gemoffload' ),
			/* translators: %s: lesson title. */
			'attachment' => __( 'Attachment of lesson "%s"', 'gemoffload' ),
		];

		foreach ( $this->lessons_using( $attachment_id ) as $lesson_id => $role ) {
			if ( $this->kind_on( self::ROLE_KIND[ $role ], $all_kinds ) ) {
				$reasons[] = sprintf( $roles[ $role ], $this->lesson_title( $lesson_id ) );
			}
		}
		$assignments = $this->kind_on( 'assignment_files', $all_kinds ) ? $this->assignments_using( $attachment_id ) : [];
		foreach ( $assignments as $assignment_id ) {
			/* translators: %s: assignment title */
			$reasons[] = sprintf( __( 'File of assignment "%s"', 'gemoffload' ), get_the_title( $assignment_id ) );
		}
		if ( $this->kind_on( 'course_attachments', $all_kinds ) ) {
			foreach ( $this->courses_attaching( $attachment_id ) as $course_id ) {
				/* translators: %s: course title */
				$reasons[] = sprintf( __( 'Attachment of course "%s"', 'gemoffload' ), get_the_title( $course_id ) );
			}
		}
		if ( $this->kind_on( 'quiz_media', $all_kinds ) ) {
			foreach ( $this->quizzes_using( $attachment_id ) as $quiz_id ) {
				/* translators: %s: quiz title */
				$reasons[] = sprintf( __( 'Picture or audio of quiz "%s"', 'gemoffload' ), get_the_title( $quiz_id ) );
			}
		}
		foreach ( $this->texts_using( $attachment_id ) as list( $type, $topic_id ) ) {
			/* translators: %s: lesson or assignment title */
			$reasons[] = sprintf( __( 'In the text of "%s"', 'gemoffload' ), 'lesson' === $type ? $this->lesson_title( $topic_id ) : get_the_title( $topic_id ) );
		}
		$submissions = $this->kind_on( 'submissions', $all_kinds ) ? $this->submissions_using( $attachment_id ) : [];
		foreach ( $submissions as $comment ) {
			$user = get_userdata( (int) $comment->user_id );
			/* translators: 1: assignment title, 2: student name */
			$reasons[] = sprintf( __( 'Submission to "%1$s" by %2$s', 'gemoffload' ), get_the_title( (int) $comment->comment_post_ID ), $user ? $user->display_name : '#' . (int) $comment->user_id );
		}

		return $reasons;
	}

	public function grants( int $attachment_id ): bool {
		$user_id = get_current_user_id();

		$topics = [];
		foreach ( array_keys( $this->lessons_using( $attachment_id ) ) as $lesson_id ) {
			$topics[] = [ 'lesson', $lesson_id ];
		}
		foreach ( $this->assignments_using( $attachment_id ) as $assignment_id ) {
			$topics[] = [ 'assignment', $assignment_id ];
		}
		foreach ( $this->quizzes_using( $attachment_id ) as $quiz_id ) {
			$topics[] = [ 'quiz', $quiz_id ];
		}
		$topics = array_merge( $topics, $this->texts_using( $attachment_id ) );

		foreach ( $topics as list( $type, $topic_id ) ) {
			if ( $this->may_open_topic( $type, $topic_id, (int) $user_id ) ) {
				return true;
			}
		}

		foreach ( $this->courses_attaching( $attachment_id ) as $course_id ) {
			if ( $user_id && ( \Academy\Helper::is_enrolled( $course_id, $user_id ) || \Academy\Helper::is_instructor_of_this_course( $user_id, $course_id ) ) ) {
				return true;
			}
		}

		foreach ( $this->submissions_using( $attachment_id ) as $comment ) {
			if ( $user_id && (int) $comment->user_id === $user_id ) {
				return true;
			}
			foreach ( $this->courses_with( (int) $comment->comment_post_ID, 'assignment' ) as $course_id ) {
				if ( $user_id && \Academy\Helper::is_instructor_of_this_course( $user_id, $course_id ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Allowed into the topic by one of its courses, and not held back there.
	 */
	private function may_open_topic( string $type, int $topic_id, int $user_id ): bool {
		foreach ( $this->courses_with( $topic_id, $type ) as $course_id ) {
			$allowed = 'lesson' === $type
				? \Academy\Helper::has_permission_to_access_lesson_curriculum( $course_id, $topic_id, $user_id )
				: \Academy\Helper::has_permission_to_access_curriculum( $course_id, $user_id, $topic_id, $type );
			if ( $allowed && ! AcademyLocks::locked( $course_id, $topic_id, $type, $user_id ) ) {
				return true;
			}
		}
		return false;
	}

	public function all_attachment_ids(): array {
		global $wpdb;

		$ids = [];
		foreach ( $this->lesson_meta_rows( "( meta_key = 'attachment' AND meta_value <> '' AND meta_value <> '0' ) OR ( meta_key = 'video_source' AND ( meta_value LIKE '%html5%' OR meta_value LIKE '%\"subtitle\":%' OR meta_value LIKE '%uploads%' OR meta_value LIKE '%gemoffload_file%' ) )" ) as $row ) {
			foreach ( self::ids_in_row( $row ) as $id => $role ) {
				if ( $this->kind_on( self::ROLE_KIND[ $role ] ) ) {
					$ids[] = $id;
				}
			}
		}

		if ( $this->kind_on( 'assignment_files' ) ) {
			$ids = array_merge( $ids, $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'academy_assignment_attachment' AND meta_value <> '' AND meta_value <> '0'" ) );
		}
		if ( $this->kind_on( 'submissions' ) ) {
			$ids = array_merge( $ids, $wpdb->get_col( "SELECT meta_value FROM {$wpdb->commentmeta} WHERE meta_key = 'academy_pro_assignment_attachment' AND meta_value <> '' AND meta_value <> '0'" ) );
		}
		if ( $this->kind_on( 'course_attachments' ) ) {
			foreach ( $this->course_files() as $files ) {
				$ids = array_merge( $ids, $files );
			}
		}
		if ( $this->kind_on( 'quiz_media' ) ) {
			$ids = array_merge( $ids, $this->quiz_media_ids() );
		}
		if ( $this->kind_on( 'content_files' ) ) {
			$this->in_text = null;
			$ids           = array_merge( $ids, array_keys( $this->text_files() ) );
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	// ── Lookups ─────────────────────────────────────────────────────────────

	/**
	 * Attachments a lesson uses: its attachment, its self-hosted video and
	 * the video's subtitles.
	 *
	 * @return int[]
	 */
	public function lesson_attachment_ids( int $lesson_id ): array {
		$ids   = [ (int) \Academy\Helper::get_lesson_meta( $lesson_id, 'attachment' ) ];
		$video = \Academy\Helper::get_lesson_meta( $lesson_id, 'video_source' );
		$video = is_string( $video ) ? json_decode( $video, true ) : $video;

		if ( is_array( $video ) ) {
			if ( 'html5' === ( $video['type'] ?? '' ) ) {
				$ids[] = (int) ( $video['id'] ?? 0 );
			}
			$ids[] = (int) ( $video['subtitle'] ?? 0 );
			$ids[] = self::video_by_address( $video );
		}
		if ( $this->kind_on( 'content_files' ) ) {
			foreach ( $this->text_files() as $id => $topics ) {
				if ( in_array( [ 'lesson', $lesson_id ], $topics, true ) ) {
					$ids[] = $id;
				}
			}
		}

		return array_values( array_filter( $ids ) );
	}

	/**
	 * @return array<int,string> lesson id => video|subtitle|attachment
	 */
	private function lessons_using( int $attachment_id ): array {
		global $wpdb;

		$id    = (string) $attachment_id;
		$likes = [];
		foreach ( [ 'id', 'subtitle' ] as $field ) {
			$likes[] = $wpdb->prepare( 'meta_value LIKE %s', '%"' . $field . '":' . $id . ',%' );
			$likes[] = $wpdb->prepare( 'meta_value LIKE %s', '%"' . $field . '":' . $id . '}%' );
			$likes[] = $wpdb->prepare( 'meta_value LIKE %s', '%"' . $field . '":"' . $id . '"%' );
		}
		// A video given as an address names the file rather than its ID.
		$file = pathinfo( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ), PATHINFO_FILENAME );
		if ( '' !== $file ) {
			$likes[] = $wpdb->prepare( 'meta_value LIKE %s', '%' . $wpdb->esc_like( $file ) . '%' );
		}
		$likes[] = $wpdb->prepare( 'meta_value LIKE %s', '%gemoffload_file=%' );
		$where   = $wpdb->prepare( "( meta_key = 'attachment' AND meta_value = %s )", $id ) . " OR ( meta_key = 'video_source' AND ( " . implode( ' OR ', $likes ) . ' ) )';

		$out = [];
		foreach ( $this->lesson_meta_rows( $where ) as $row ) {
			$role = self::ids_in_row( $row )[ $attachment_id ] ?? null;
			if ( $role && ( ! isset( $out[ (int) $row->lesson_id ] ) || 'video' === $role ) ) {
				$out[ (int) $row->lesson_id ] = $role;
			}
		}
		return $out;
	}

	/**
	 * Lesson meta rows matching $where, from whichever storage Academy uses.
	 */
	private function lesson_meta_rows( string $where ): array {
		global $wpdb;

		$hp = ! class_exists( '\Academy\Lesson\LessonApi\Lesson' ) || \Academy\Lesson\LessonApi\Lesson::is_hp();

		if ( $hp ) {
			$table = $wpdb->prefix . 'academy_lessonmeta';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is the prefixed table name; $where is built from prepared fragments by the callers.
			return (array) $wpdb->get_results( "SELECT lesson_id, meta_key, meta_value FROM {$table} WHERE {$where}" );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is built from prepared fragments by the callers.
		return (array) $wpdb->get_results(
			"SELECT pm.post_id AS lesson_id, pm.meta_key, pm.meta_value
			FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'academy_lessons'
			WHERE " . str_replace( [ 'meta_key', 'meta_value' ], [ 'pm.meta_key', 'pm.meta_value' ], $where )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * @return array<int,string> attachment id => role, as stored in one row
	 */
	private static function ids_in_row( $row ): array {
		if ( 'attachment' === $row->meta_key ) {
			$id = (int) $row->meta_value;
			return $id ? [ $id => 'attachment' ] : [];
		}

		$video = json_decode( (string) $row->meta_value, true );
		if ( ! is_array( $video ) ) {
			return [];
		}

		$out      = [];
		$subtitle = (int) ( $video['subtitle'] ?? 0 );
		if ( $subtitle ) {
			$out[ $subtitle ] = 'subtitle';
		}
		$id = (int) ( $video['id'] ?? 0 );
		if ( $id && 'html5' === ( $video['type'] ?? '' ) ) {
			$out[ $id ] = 'video';
		}
		$linked = self::video_by_address( $video );
		if ( $linked ) {
			$out[ $linked ] = 'video';
		}
		return $out;
	}

	/**
	 * The media library file behind a video given as an address on this site
	 * ("External URL", or an HTML5 video saved without an ID).
	 */
	private static function video_by_address( array $video ): int {
		$type = (string) ( $video['type'] ?? '' );
		if ( ! in_array( $type, [ 'external', 'html5' ], true ) || ( 'html5' === $type && ! empty( $video['id'] ) ) || ! is_string( $video['url'] ?? null ) ) {
			return 0;
		}
		return UrlRewriter::attachment_for_url( $video['url'] );
	}

	// ── Course attachments, quizzes, text ───────────────────────────────────

	/**
	 * @param mixed $files
	 * @return int[]
	 */
	private static function id_list( $files ): array {
		return array_values( array_filter( array_map( 'intval', array_filter( (array) maybe_unserialize( $files ), 'is_scalar' ) ) ) );
	}

	/**
	 * @return array<int,int[]> course ID => attached files
	 */
	private function course_files(): array {
		global $wpdb;
		$out = [];
		foreach ( (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'academy_courses' WHERE pm.meta_key = %s",
			self::COURSE_FILES
		) ) as $row ) {
			$ids = self::id_list( $row->meta_value );
			if ( $ids ) {
				$out[ (int) $row->post_id ] = $ids;
			}
		}
		return $out;
	}

	/** @return int[] */
	private function courses_attaching( int $attachment_id ): array {
		return array_keys( array_filter( $this->course_files(), function ( array $ids ) use ( $attachment_id ) {
			return in_array( $attachment_id, $ids, true );
		} ) );
	}

	private function has_quiz_tables(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'academy_quiz_questions';
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/** @return int[] Every file a quiz question or answer shows or plays. */
	private function quiz_media_ids(): array {
		global $wpdb;
		if ( ! $this->has_quiz_tables() ) {
			return [];
		}
		return array_map( 'intval', (array) $wpdb->get_col(
			"SELECT question_image_id FROM {$wpdb->prefix}academy_quiz_questions WHERE question_image_id > 0
			UNION SELECT question_audio_id FROM {$wpdb->prefix}academy_quiz_questions WHERE question_audio_id > 0
			UNION SELECT image_id FROM {$wpdb->prefix}academy_quiz_answers WHERE image_id > 0"
		) );
	}

	/** @return int[] Quizzes showing or playing this file. */
	private function quizzes_using( int $attachment_id ): array {
		global $wpdb;
		if ( ! $this->has_quiz_tables() ) {
			return [];
		}
		return array_values( array_filter( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT quiz_id FROM {$wpdb->prefix}academy_quiz_questions WHERE question_image_id = %d OR question_audio_id = %d
			UNION SELECT q.quiz_id FROM {$wpdb->prefix}academy_quiz_answers a INNER JOIN {$wpdb->prefix}academy_quiz_questions q ON q.question_id = a.question_id WHERE a.image_id = %d",
			$attachment_id,
			$attachment_id,
			$attachment_id
		) ) ) ) );
	}

	/**
	 * Lessons and assignments with this file in their text. Counted while the
	 * switch is on, and afterwards for files Academy's content made private.
	 *
	 * @return array<int,array{0:string,1:int}>
	 */
	private function texts_using( int $attachment_id ): array {
		// Reading every text is only worth it for files this could concern.
		$counted = $this->kind_on( 'content_files' ) || in_array( self::KEY, MediaHooks::private_by( $attachment_id ), true );
		return $counted ? ( $this->text_files()[ $attachment_id ] ?? [] ) : [];
	}

	/**
	 * @return array<int,array<int,array{0:string,1:int}>> file => topics
	 */
	private function text_files(): array {
		global $wpdb;
		if ( null !== $this->in_text ) {
			return $this->in_text;
		}
		$like = "( %1\$s LIKE '%%uploads%%' OR %1\$s LIKE '%%wp-image-%%' OR %1\$s LIKE '%%gemoffload_file%%' )";
		$hp   = ! class_exists( '\Academy\Lesson\LessonApi\Lesson' ) || \Academy\Lesson\LessonApi\Lesson::is_hp();
		$rows = [];
		// phpcs:disable WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed statements with the column name filled in.
		if ( $hp ) {
			$table = $wpdb->prefix . 'academy_lessons';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
				$rows = (array) $wpdb->get_results( "SELECT 'lesson' AS type, ID, lesson_content AS content FROM {$table} WHERE " . sprintf( $like, 'lesson_content' ) );
			}
		} else {
			$rows = (array) $wpdb->get_results( "SELECT 'lesson' AS type, ID, post_content AS content FROM {$wpdb->posts} WHERE post_type = 'academy_lessons' AND " . sprintf( $like, 'post_content' ) );
		}
		$rows = array_merge( $rows, (array) $wpdb->get_results( "SELECT 'assignment' AS type, ID, post_content AS content FROM {$wpdb->posts} WHERE post_type = 'academy_assignments' AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) AND " . sprintf( $like, 'post_content' ) ) );
		// A featured picture is shown to everyone.
		$featured = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id'" ) );
		// phpcs:enable WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$out = [];
		foreach ( $rows as $row ) {
			foreach ( array_diff( self::files_in( (string) $row->content ), $featured ) as $id ) {
				$out[ $id ][] = [ (string) $row->type, (int) $row->ID ];
			}
		}
		return $this->in_text = $out;
	}

	/**
	 * Media library files a piece of lesson text shows or links to.
	 *
	 * @return int[]
	 */
	public static function files_in( string $html ): array {
		$ids = [];
		if ( preg_match_all( '/wp-image-(\d+)/', $html, $m ) ) {
			$ids = array_map( 'intval', $m[1] );
		}
		// Any quoted address: src, href, and shortcodes such as [video mp4="…"].
		if ( preg_match_all( '#["\']([^"\'<>\s]*(?:/uploads/|gemoffload_file=)[^"\'<>]*)["\']#i', $html, $m ) ) {
			foreach ( array_unique( $m[1] ) as $url ) {
				$ids[] = UrlRewriter::attachment_for_url( html_entity_decode( $url ) );
			}
		}
		return array_values( array_unique( array_filter( $ids, function ( $id ) {
			return $id && 'attachment' === get_post_type( $id );
		} ) ) );
	}

	/**
	 * @return int[] assignment post ids
	 */
	private function assignments_using( int $attachment_id ): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			"SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = 'academy_assignment_attachment' AND pm.meta_value = %s AND p.post_type = 'academy_assignments'",
			(string) $attachment_id
		) ) );
	}

	/**
	 * @return object[] comments with user_id and comment_post_ID
	 */
	private function submissions_using( int $attachment_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT c.comment_ID, c.user_id, c.comment_post_ID FROM {$wpdb->commentmeta} cm INNER JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id
			WHERE cm.meta_key = 'academy_pro_assignment_attachment' AND cm.meta_value = %s",
			(string) $attachment_id
		) );
	}

	/**
	 * Courses whose curriculum contains this lesson or assignment. Same
	 * lookup Academy uses when it removes a topic from curriculums.
	 *
	 * @return int[]
	 */
	private function courses_with( int $topic_id, string $type ): array {
		global $wpdb;

		$cache = $type . ':' . $topic_id;
		if ( isset( $this->courses[ $cache ] ) ) {
			return $this->courses[ $cache ];
		}

		$candidates = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT post_id FROM {$wpdb->postmeta}
			WHERE meta_key = 'academy_course_curriculum'
			AND ( meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s )",
			'%"id";i:' . $topic_id . ';%',
			'%"id";s:' . strlen( (string) $topic_id ) . ':"' . $topic_id . '";%',
			'%"id":' . $topic_id . '%',
			'%"id":"' . $topic_id . '"%'
		) );

		$courses = [];
		foreach ( array_map( 'intval', $candidates ) as $course_id ) {
			if ( \Academy\Helper::is_course_curriculum( $course_id, $topic_id, $type ) ) {
				$courses[] = $course_id;
			}
		}

		return $this->courses[ $cache ] = $courses;
	}

	private function lesson_title( int $lesson_id ): string {
		global $wpdb;

		$hp = ! class_exists( '\Academy\Lesson\LessonApi\Lesson' ) || \Academy\Lesson\LessonApi\Lesson::is_hp();
		if ( $hp ) {
			$title = $wpdb->get_var( $wpdb->prepare( "SELECT lesson_title FROM {$wpdb->prefix}academy_lessons WHERE ID = %d", $lesson_id ) );
		} else {
			$title = get_the_title( $lesson_id );
		}

		return $title ? wp_strip_all_tags( (string) $title ) : '#' . $lesson_id;
	}
}
