<?php
namespace GemOffload\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Academy LMS Pro can hold back a topic from someone who may otherwise take the
 * course: content drip (not released yet, or expired) and the course timer (the
 * student's time ran out). Its access check doesn't include either, so a file
 * link would open early; they are asked here, of Academy Pro's own code.
 */
final class AcademyLocks {

	/** Where each kind of topic keeps its drip settings. Lessons use lesson meta. */
	const DRIP_META = [
		'quiz'       => 'academy_quiz_drip_content',
		'assignment' => 'academy_assignment_drip_content',
	];

	/**
	 * Whether the topic is held back from this user right now. When Academy
	 * can't say, it is.
	 *
	 * @param string $type lesson, quiz or assignment.
	 */
	public static function locked( int $course_id, int $topic_id, string $type, int $user_id ): bool {
		try {
			// The people who run the course are never held back.
			if ( $user_id && ( user_can( $user_id, 'manage_options' ) || \Academy\Helper::is_instructor_of_this_course( $user_id, $course_id ) ) ) {
				return false;
			}
			return self::dripped( $course_id, $topic_id, $type, $user_id ) || ( 'lesson' === $type && self::timed_out( $course_id, $user_id ) );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	private static function addon_on( string $addon ): bool {
		return method_exists( '\Academy\Helper', 'get_addon_active_status' ) && \Academy\Helper::get_addon_active_status( $addon );
	}

	private static function dripped( int $course_id, int $topic_id, string $type, int $user_id ): bool {
		$class = '\AcademyProContentDrip\Hooks';
		if ( ! self::addon_on( 'content-drip' ) || ! class_exists( $class ) || ! get_post_meta( $course_id, 'academy_course_drip_content_enabled', true ) ) {
			return false;
		}
		// Academy counts from the enrolment date, which a visitor doesn't have.
		if ( 'schedule_by_enroll_date' === get_post_meta( $course_id, 'academy_course_drip_content_type', true ) && ! \Academy\Helper::is_enrolled( $course_id, $user_id ) ) {
			return true;
		}
		// Academy's check is about the signed-in user.
		if ( get_current_user_id() !== $user_id ) {
			return true;
		}

		$drip     = new $class();
		$settings = 'lesson' === $type
			? \Academy\Helper::get_lesson_meta( $topic_id, 'drip_content' )
			: get_post_meta( $topic_id, self::DRIP_META[ $type ] ?? '', true );
		if ( is_string( $settings ) ) {
			$settings = json_decode( $settings, true );
		}
		$settings = array_merge( (array) $drip->get_default_value(), is_array( $settings ) ? $settings : [] );

		return (bool) $drip->drip_content_checker( $settings, $course_id, $type, $topic_id );
	}

	private static function timed_out( int $course_id, int $user_id ): bool {
		$class = '\AcademyProCourseActiveTimer\Helper';
		return $user_id && self::addon_on( 'course-active-timer' ) && class_exists( $class )
			&& $class::is_timer_enabled( $course_id ) && $class::is_expired( $user_id, $course_id );
	}
}
