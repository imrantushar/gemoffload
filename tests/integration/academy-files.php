<?php
// Every kind of Academy course file and who may open it, against stand-ins for
// Academy's access check, content drip and course timer.
namespace Academy {
	class Helper {
		public static array $enrolled    = []; // course => user ids
		public static array $instructors = []; // course => user ids
		public static array $addons      = [ 'content-drip' => true, 'course-active-timer' => true ];
		public static function is_enrolled( $course, $user = 0, $status = 'completed' ) { return in_array( $user, self::$enrolled[ $course ] ?? [], true ); }
		public static function is_instructor_of_this_course( $user, $course ) { return in_array( $user, self::$instructors[ $course ] ?? [], true ); }
		public static function is_course_curriculum( $course, $topic, $type ) { return true; }
		public static function has_permission_to_access_curriculum( $course, $user = null, $topic = null, $type = null ) { return self::is_enrolled( $course, $user ) || self::is_instructor_of_this_course( $user, $course ); }
		public static function has_permission_to_access_lesson_curriculum( $course, $lesson, $user = null ) { return self::has_permission_to_access_curriculum( $course, $user ); }
		public static function get_addon_active_status( $addon ) { return ! empty( self::$addons[ $addon ] ); }
		public static function get_lesson_meta( $lesson, $key ) { global $wpdb; return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->prefix}academy_lessonmeta WHERE lesson_id = %d AND meta_key = %s", $lesson, $key ) ); }
	}
}

namespace AcademyProContentDrip {
	class Hooks {
		public static array $held  = []; // "type:topic" => true
		public static bool $broken = false;
		public function get_default_value() { return [ 'schedule_by_date' => '' ]; }
		public function drip_content_checker( $settings, $course, $type, $topic ) {
			if ( self::$broken ) { throw new \RuntimeException( 'broken' ); }
			return isset( self::$held[ "$type:$topic" ] ) ? [ 'message' => 'later' ] : false;
		}
	}
}

namespace AcademyProCourseActiveTimer {
	class Helper {
		public static array $expired = []; // user ids
		public static function is_timer_enabled( $course ) { return true; }
		public static function is_expired( $user, $course ) { return in_array( $user, self::$expired, true ); }
	}
}

namespace {
	use Academy\Helper;
	use AcademyProContentDrip\Hooks as Drip;
	use AcademyProCourseActiveTimer\Helper as Timer;
	use GemOffload\Contexts;
	use GemOffload\Integrations\Academy;
	use GemOffload\Integrations\Integrations;
	use GemOffload\Items\ItemRepository;
	use GemOffload\Media\PrivateDelivery;
	use GemOffload\Settings;

	function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }
	function drain() { $r = ActionScheduler_QueueRunner::instance(); for ( $i = 0; $i < 300; $i++ ) { if ( ! $r->run() ) { break; } } ItemRepository::forget( '', 0 ); }
	function file_of( string $name ): int {
		$path = wp_upload_dir()['path'] . "/$name";
		file_put_contents( $path, "content of $name" );
		$id = wp_insert_attachment( [ 'post_mime_type' => 'text/plain', 'post_title' => $name, 'post_status' => 'inherit' ], $path );
		wp_update_attachment_metadata( $id, [ 'filesize' => filesize( $path ) ] );
		return $id;
	}
	function item( int $id ) { ItemRepository::forget( 'attachment', $id ); return ItemRepository::find_variant( 'attachment', $id ); }

	global $wpdb;
	$p = $wpdb->prefix;
	$wpdb->query( "CREATE TABLE {$p}academy_lessons ( ID bigint unsigned AUTO_INCREMENT PRIMARY KEY, lesson_title text, lesson_content longtext )" );
	$wpdb->query( "CREATE TABLE {$p}academy_lessonmeta ( meta_id bigint unsigned AUTO_INCREMENT PRIMARY KEY, lesson_id bigint, meta_key varchar(255), meta_value longtext )" );
	$wpdb->query( "CREATE TABLE {$p}academy_quiz_questions ( question_id bigint unsigned AUTO_INCREMENT PRIMARY KEY, quiz_id bigint, question_image_id bigint, question_audio_id bigint )" );
	$wpdb->query( "CREATE TABLE {$p}academy_quiz_answers ( answer_id bigint unsigned AUTO_INCREMENT PRIMARY KEY, quiz_id bigint, question_id bigint, image_id bigint )" );

	$student  = wp_insert_user( [ 'user_login' => 'student', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
	$teacher  = wp_insert_user( [ 'user_login' => 'teacher', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
	$outsider = wp_insert_user( [ 'user_login' => 'outsider', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );

	$video = file_of( 'external.mp4' ); $inline = file_of( 'inline.pdf' ); $classed = file_of( 'classed.png' ); $featured = file_of( 'featured.png' );
	$attached = file_of( 'workbook.zip' ); $qimage = file_of( 'q.png' ); $qaudio = file_of( 'q.mp3' ); $answer = file_of( 'a.png' ); $brief = file_of( 'brief.pdf' );
	drain();
	$url = function ( int $id ) { return wp_get_upload_dir()['baseurl'] . '/' . get_post_meta( $id, '_wp_attached_file', true ); };

	$wpdb->insert( "{$p}academy_lessons", [ 'lesson_title' => 'One', 'lesson_content' => '<a href="' . $url( $inline ) . '">guide</a> <img class="wp-image-' . $classed . '" src="https://elsewhere.test/x.png"> <img src="' . $url( $featured ) . '">' ] );
	$lesson = $wpdb->insert_id;
	$wpdb->insert( "{$p}academy_lessonmeta", [ 'lesson_id' => $lesson, 'meta_key' => 'video_source', 'meta_value' => wp_json_encode( [ 'type' => 'external', 'url' => $url( $video ) ] ) ] );
	$assignment = wp_insert_post( [ 'post_type' => 'academy_assignments', 'post_title' => 'Task', 'post_status' => 'publish', 'post_content' => '[video mp4="' . $url( $brief ) . '"]' ] );
	$quiz       = wp_insert_post( [ 'post_type' => 'academy_quiz', 'post_title' => 'Quiz', 'post_status' => 'publish' ] );
	$wpdb->insert( "{$p}academy_quiz_questions", [ 'quiz_id' => $quiz, 'question_image_id' => $qimage, 'question_audio_id' => $qaudio ] );
	$wpdb->insert( "{$p}academy_quiz_answers", [ 'quiz_id' => $quiz, 'question_id' => $wpdb->insert_id, 'image_id' => $answer ] );
	$course = wp_insert_post( [ 'post_type' => 'academy_courses', 'post_title' => 'Course', 'post_status' => 'publish' ] );
	update_post_meta( $course, 'academy_course_curriculum', [ [ 'topics' => [ [ 'id' => $lesson, 'type' => 'lesson' ], [ 'id' => $assignment, 'type' => 'assignment' ], [ 'id' => $quiz, 'type' => 'quiz' ] ] ] ] );
	update_post_meta( $course, 'academy_course_drip_content_enabled', 1 );
	update_post_meta( $course, '_thumbnail_id', $featured );
	update_post_meta( $course, 'academy_course_attachments', [ $attached ] );
	Helper::$enrolled    = [ $course => [ $student ] ];
	Helper::$instructors = [ $course => [ $teacher ] ];

	$academy = new Academy();
	$academy->register_context();
	$academy->hooks();
	$all = new ReflectionProperty( Integrations::class, 'all' );
	$all->setAccessible( true );
	$all->setValue( null, [ Academy::KEY => $academy ] );
	$switch = function ( bool $on ) { Settings::save( [ 'contexts' => [ Academy::KEY => [ 'enabled' => true, 'visibility' => 'private', 'kinds' => [ 'lesson_videos' => true, 'course_attachments' => $on, 'quiz_media' => $on, 'content_files' => $on ] ] ] ] ); Integrations::forget(); };

	$listed = function () use ( $academy ) { $ids = $academy->all_attachment_ids(); sort( $ids ); return $ids; };
	check( 'new switches start off', ! Contexts::kind_enabled( Academy::KEY, 'course_attachments' ) && ! Contexts::kind_enabled( Academy::KEY, 'quiz_media' ) && ! Contexts::kind_enabled( Academy::KEY, 'content_files' ) );
	check( 'off: only the external video is listed', [ $video ] === $listed(), wp_json_encode( $listed() ) );
	$switch( true );
	$expected = [ $video, $inline, $classed, $attached, $qimage, $qaudio, $answer, $brief ]; sort( $expected );
	check( 'on: every course file is listed, not the featured picture', $expected === $listed(), wp_json_encode( [ $expected, $listed() ] ) );
	check( 'the lesson offers its video and text files', ! array_diff( [ $video, $inline, $classed ], $academy->lesson_attachment_ids( $lesson ) ) );
	$academy->pick_up( 50 ); drain(); drain();
	check( 'every file is private', ! array_filter( $expected, function ( $id ) { return ! item( $id )->is_private(); } ) );
	check( 'the featured picture stays public', ! item( $featured )->is_private() );

	$can = function ( int $user, int $file ) { wp_set_current_user( $user ); Integrations::forget(); return PrivateDelivery::can_access( item( $file ) ); };
	$everyone = function ( int $user ) use ( $can, $expected ) { return array_values( array_filter( $expected, function ( $f ) use ( $can, $user ) { return $can( $user, $f ); } ) ); };
	check( 'student opens everything', $expected === $everyone( $student ) );
	check( 'instructor opens everything', $expected === $everyone( $teacher ) );
	check( 'outsider and visitor open nothing', [] === $everyone( $outsider ) && [] === $everyone( 0 ) );

	Drip::$held = [ "lesson:$lesson" => true ];
	check( 'drip holds the lesson files', ! $can( $student, $video ) && ! $can( $student, $inline ) );
	check( 'drip leaves the quiz and course files', $can( $student, $qimage ) && $can( $student, $attached ) );
	check( 'drip does not hold the instructor or an administrator', $can( $teacher, $video ) && $can( 1, $video ) );
	Drip::$held = [ "quiz:$quiz" => true, "assignment:$assignment" => true ];
	check( 'drip holds quiz and assignment files', ! $can( $student, $qaudio ) && ! $can( $student, $answer ) && ! $can( $student, $brief ) && $can( $student, $video ) );
	Helper::$addons['content-drip'] = false;
	check( 'drip add-on off: nothing is held', $can( $student, $qaudio ) );
	Helper::$addons['content-drip'] = true; Drip::$held = [];
	Drip::$broken = true;
	check( 'a broken drip check opens nothing', ! $can( $student, $video ) );
	Drip::$broken = false;

	Timer::$expired = [ $student ];
	check( 'time run out: lesson files close', ! $can( $student, $video ) && ! $can( $student, $inline ) );
	check( 'time run out: as in Academy, only lessons', $can( $student, $qimage ) );
	Helper::$addons['course-active-timer'] = false;
	check( 'timer add-on off: open again', $can( $student, $video ) );
	Helper::$addons['course-active-timer'] = true; Timer::$expired = [];

	$switch( false );
	check( 'switched off later: students keep access', $expected === $everyone( $student ) );
	check( 'switched off later: outsiders stay out', [] === $everyone( $outsider ) );

	$switch( true );
	$late = file_of( 'late.zip' ); drain();
	update_post_meta( $course, 'academy_course_attachments', [ $attached, $late ] ); drain(); drain();
	check( 'saving course attachments protects a new one at once', item( $late )->is_private() );
	$later = file_of( 'later.pdf' ); drain();
	wp_update_post( [ 'ID' => $assignment, 'post_content' => '<a href="' . $url( $later ) . '">x</a>' ] ); drain(); drain();
	check( 'saving an assignment protects a file in its text', item( $later )->is_private() );
}
