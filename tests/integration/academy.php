<?php
// Who may open an Academy SCORM package, against a stand-in for Academy's helper.
namespace Academy {
	class Helper {
		public static array $enrolled   = []; // course => user ids
		public static array $curriculum = []; // course => lesson ids
		public static bool $broken      = false;
		public static function has_permission_to_access_curriculum( $course, $user = null ) {
			if ( self::$broken ) { throw new \RuntimeException( 'broken' ); }
			return in_array( $user, self::$enrolled[ $course ] ?? [], true );
		}
		public static function has_permission_to_access_lesson_curriculum( $course, $lesson, $user = null ) {
			return in_array( $lesson, self::$curriculum[ $course ] ?? [], true ) && self::has_permission_to_access_curriculum( $course, $user );
		}
	}
}

namespace {
	use GemOffload\Integrations\Academy;
	use GemOffload\Integrations\AcademyScorm;
	use GemOffload\Settings;

	function check( string $name, bool $ok, string $detail = '' ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ": $detail" : '' ) . "\n"; }

	global $wpdb;
	$wpdb->query( "CREATE TABLE {$wpdb->prefix}academy_lessonmeta ( meta_id bigint unsigned AUTO_INCREMENT PRIMARY KEY, lesson_id bigint, meta_key varchar(255), meta_value longtext )" );
	$student  = wp_insert_user( [ 'user_login' => 'student', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
	$outsider = wp_insert_user( [ 'user_login' => 'outsider', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
	$course   = wp_insert_post( [ 'post_type' => 'post', 'post_title' => 'Course', 'post_status' => 'publish' ] );
	update_post_meta( $course, '_academy_course_builder_scorm_file', 'coursepack' );
	\Academy\Helper::$enrolled = [ $course => [ $student ], 500 => [ $student ] ];
	\Academy\Helper::$curriculum = [ 500 => [ 71, 72 ] ];
	$base = wp_get_upload_dir()['baseurl'];
	$wpdb->insert( $wpdb->prefix . 'academy_lessonmeta', [ 'lesson_id' => 71, 'meta_key' => 'scorm_data', 'meta_value' => wp_json_encode( [ 'url' => "$base/academy_uploads/lessonpack/index.html" ] ) ] );
	$wpdb->insert( $wpdb->prefix . 'academy_lessonmeta', [ 'lesson_id' => 72, 'meta_key' => 'scorm_data', 'meta_value' => serialize( [ 'url' => "$base/academy_uploads/otherpack/res/start.html" ] ) ] );

	$gate = new AcademyScorm( function ( int $lesson ) { return 71 === $lesson || 72 === $lesson ? [ 500 ] : []; } );
	foreach ( [ 'coursepack' => 'course package', 'lessonpack' => 'lesson package (JSON)', 'otherpack' => 'lesson package (serialized)' ] as $folder => $name ) {
		check( "$name: student opens it", $gate->may_open( $folder, $student ) );
		check( "$name: others do not", ! $gate->may_open( $folder, $outsider ) && ! $gate->may_open( $folder, 0 ) );
		check( "$name: administrator opens it", $gate->may_open( $folder, 1 ) );
	}
	check( 'unknown folder: administrators only', ! $gate->may_open( 'orphan', $student ) && $gate->may_open( 'orphan', 1 ) );
	check( 'a shorter name does not match a package', ! $gate->may_open( 'course', $student ) && ! $gate->may_open( 'lesson', $student ) );
	check( 'a course or lesson package is known', $gate->is_package( 'coursepack' ) && $gate->is_package( 'lessonpack' ) && ! $gate->is_package( 'orphan' ) && ! $gate->is_package( 'course' ) );
	\Academy\Helper::$broken = true;
	check( 'a broken check opens nothing', ! $gate->may_open( 'coursepack', $student ) );
	\Academy\Helper::$broken = false;

	$file = new ReflectionMethod( AcademyScorm::class, 'file' ); $file->setAccessible( true );
	$root = wp_upload_dir()['basedir'] . '/academy_uploads';
	wp_mkdir_p( "$root/coursepack/res" );
	foreach ( [ 'coursepack/res/a.html', 'coursepack/.htaccess', 'coursepack/evil.php', 'coursepack/evil.php.png', 'secret.txt' ] as $f ) { file_put_contents( "$root/$f", 'x' ); }
	check( 'serves a package file', '' !== $file->invoke( null, 'coursepack', 'res/a.html' ) );
	foreach ( [ '.htaccess', 'evil.php', 'evil.php.png', '../secret.txt', 'res', 'missing.html' ] as $bad ) {
		check( "never serves $bad", '' === $file->invoke( null, 'coursepack', $bad ) );
	}
	$requested = new ReflectionMethod( AcademyScorm::class, 'requested' ); $requested->setAccessible( true );
	$path = wp_parse_url( $base, PHP_URL_PATH );
	$ask  = function ( string $uri ) use ( $requested ) { $_SERVER['REQUEST_URI'] = $uri; return $requested->invoke( null ); };
	check( 'request: package file', [ 'coursepack', 'res/a.html' ] === $ask( "$path/academy_uploads/coursepack/res/a.html?x=1" ) );
	check( 'request: doubled slashes', [ 'coursepack', 'res/a.html' ] === $ask( "$path//academy_uploads//coursepack/res/a.html" ) );
	foreach ( [ "$path/academy_uploads/secret.txt", "$path/academy_uploads/mpdf/ttfonts/a.ttf", "$path/academy_uploads/coursepack/%2e%2e/secret.txt", "$path/other/a/b.html", "$path/academy_uploads/./coursepack/a.html" ] as $uri ) {
		check( 'request ignored: ' . substr( $uri, strlen( $path ) ), null === $ask( $uri ) );
	}

	add_filter( 'gemoffload/scorm_gate_works', '__return_false' );
	Settings::save( [ 'contexts' => [ Academy::KEY => [ 'enabled' => true, 'visibility' => 'private', 'kinds' => [ 'scorm' => true ] ] ] ] );
	( new Academy() )->register_context();
	check( 'switch: on', AcademyScorm::on() );
	$gate->apply();
	$rules = (string) file_get_contents( "$root/.htaccess" );
	check( 'switch on: Apache rules written', false !== strpos( $rules, 'BEGIN GemOffload SCORM' ) && false !== strpos( $rules, 'RewriteRule ^[^/]+/.+ /index.php [L]' ) );
	check( 'switch on: an unprotected server is reported', 1 === count( ( new Academy() )->warnings() ) );
	check( 'no test files left behind', ! is_dir( "$root/gemoffload-probe" ) );
	Settings::save( [ 'contexts' => [ Academy::KEY => [ 'enabled' => true, 'visibility' => 'private', 'kinds' => [ 'scorm' => false ] ] ] ] );
	$gate->apply();
	check( 'switch off: rules removed', false === strpos( (string) file_get_contents( "$root/.htaccess" ), 'RewriteRule' ) );
	check( 'switch off: no warning', [] === ( new Academy() )->warnings() );
}
