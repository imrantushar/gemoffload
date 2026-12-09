<?php
namespace GemOffload\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tutor LMS lesson videos and files, described the way any plugin can describe
 * itself (see docs/public-api.md), so it shows as a third-party integration.
 *
 * Tutor keeps these in the media library and records them on the lesson,
 * assignment or course: a video as the "source_video_id" of the _video meta, files
 * as lists of attachment IDs. They stay private; students who are enrolled,
 * the course's instructors, administrators and free previews can open them.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tutor's data sits in post meta; a lookup by attachment is the only way to ask.
 */
final class TutorLms {

	const VIDEO       = '_video';
	const FILES       = '_tutor_attachments';
	const ASSIGNMENTS = '_tutor_assignment_attachments';

	/** @return array The integration, for ThirdPartyIntegration::from_array(). */
	public static function config(): array {
		return [
			'key'            => 'tutor-lms.files',
			'plugin'         => 'Tutor LMS',
			'label'          => __( 'Tutor LMS lesson files', 'gemoffload' ),
			'description'    => __( 'Lesson and course videos, lesson and course files and assignment files. Kept in the private bucket and opened only by enrolled students, the course instructors and administrators, and in free previews.', 'gemoffload' ),
			'detected'       => defined( 'TUTOR_VERSION' ) && function_exists( 'tutor_utils' ),
			'request_marker' => 'tutor',
			'kinds'          => [
				'videos'           => [
					'label'       => __( 'Videos', 'gemoffload' ),
					'description' => __( 'Videos uploaded to a lesson or as a course introduction.', 'gemoffload' ),
				],
				'lesson_files'     => [
					'label'       => __( 'Lesson files', 'gemoffload' ),
					'description' => __( 'Files attached to lessons.', 'gemoffload' ),
				],
				'course_files'     => [
					'label'       => __( 'Course files', 'gemoffload' ),
					'description' => __( 'Files attached to a whole course.', 'gemoffload' ),
				],
				'assignment_files' => [
					'label'       => __( 'Assignment files', 'gemoffload' ),
					'description' => __( 'Files instructors attach to assignments.', 'gemoffload' ),
				],
			],
			'uses'           => [ self::class, 'uses' ],
			'grants'         => [ self::class, 'grants' ],
			'attachment_ids' => [ self::class, 'attachment_ids' ],
			'hooks'          => [ self::class, 'hooks' ],
		];
	}

	/**
	 * Where an attachment is used.
	 *
	 * @return array<int,array{post:int,kind:string}>
	 */
	private static function places( int $attachment_id ): array {
		global $wpdb;
		$places = [];

		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s) AND ( meta_value LIKE %s OR meta_value LIKE %s )",
			self::VIDEO,
			self::FILES,
			self::ASSIGNMENTS,
			'%' . $wpdb->esc_like( 'i:' . $attachment_id . ';' ) . '%',
			'%' . $wpdb->esc_like( '"' . $attachment_id . '"' ) . '%'
		) );
		foreach ( $rows as $row ) {
			$value = maybe_unserialize( $row->meta_value );
			$post  = (int) $row->post_id;
			if ( self::VIDEO === $row->meta_key ) {
				if ( is_array( $value ) && (int) ( $value['source_video_id'] ?? 0 ) === $attachment_id ) {
					$places[] = [ 'post' => $post, 'kind' => 'videos' ];
				}
				continue;
			}
			if ( is_array( $value ) && in_array( $attachment_id, array_map( 'intval', $value ), true ) ) {
				if ( self::ASSIGNMENTS === $row->meta_key ) {
					$kind = 'assignment_files';
				} else {
					$kind = get_post_type( $post ) === tutor()->course_post_type ? 'course_files' : 'lesson_files';
				}
				$places[] = [ 'post' => $post, 'kind' => $kind ];
			}
		}
		return $places;
	}

	/** @return array<string,string[]> kind => one line for each place */
	public static function uses( int $attachment_id ): array {
		$out = [];
		foreach ( self::places( $attachment_id ) as $place ) {
			$title = get_the_title( $place['post'] );
			/* translators: %s: the title of a lesson, assignment or course */
			$out[ $place['kind'] ][] = sprintf( __( 'Used in "%s"', 'gemoffload' ), '' !== $title ? $title : '#' . $place['post'] );
		}
		return $out;
	}

	public static function grants( int $attachment_id ): bool {
		$user_id = get_current_user_id();
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		foreach ( self::places( $attachment_id ) as $place ) {
			$post   = $place['post'];
			$type   = get_post_type( $post );
			$course = (int) tutor_utils()->get_course_id_by( self::content_of( (string) $type ), $post );
			if ( ! $course ) {
				continue;
			}
			// Free previews and public courses are open to everyone.
			if ( get_post_meta( $post, '_is_preview', true ) || 'yes' === get_post_meta( $course, '_tutor_is_public_course', true ) ) {
				return true;
			}
			if ( $user_id && ( tutor_utils()->is_instructor_of_this_course( $user_id, $course ) || tutor_utils()->is_enrolled( $course, $user_id ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** The name Tutor's course lookup knows a post type by. */
	private static function content_of( string $post_type ): string {
		if ( tutor()->course_post_type === $post_type ) {
			return 'course';
		}
		return tutor()->assignment_post_type === $post_type ? 'assignment' : 'lesson';
	}

	/** @return int[] */
	public static function attachment_ids(): array {
		global $wpdb;
		$ids  = [];
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s) AND meta_value <> ''",
			self::VIDEO,
			self::FILES,
			self::ASSIGNMENTS
		) );
		foreach ( $rows as $row ) {
			$value = maybe_unserialize( $row->meta_value );
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( self::VIDEO === $row->meta_key ) {
				$ids[] = (int) ( $value['source_video_id'] ?? 0 );
			} else {
				$ids = array_merge( $ids, array_map( 'intval', $value ) );
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/** Protect a file as soon as Tutor records it on a lesson, assignment or course. */
	public static function hooks( callable $protect ): void {
		$keys   = [ self::VIDEO, self::FILES, self::ASSIGNMENTS ];
		$listen = function ( $meta_id, $post_id, $meta_key, $value ) use ( $keys, $protect ) {
			if ( ! in_array( $meta_key, $keys, true ) ) {
				return;
			}
			$value = maybe_unserialize( $value );
			if ( self::VIDEO === $meta_key ) {
				$protect( [ (int) ( is_array( $value ) ? ( $value['source_video_id'] ?? 0 ) : 0 ) ] );
			} elseif ( is_array( $value ) ) {
				$protect( array_map( 'intval', $value ) );
			}
		};
		add_action( 'added_post_meta', $listen, 10, 4 );
		add_action( 'updated_post_meta', $listen, 10, 4 );
	}
}
