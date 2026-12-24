<?php
namespace GemOffload\Integrations;

use GemOffload\Contexts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Academy LMS Pro SCORM packages: only people who may take the course can open
 * their files.
 *
 * A package is a folder of pages that load each other by relative address, so it
 * stays on this server. The web server has to hand requests for it to
 * WordPress: Apache is told in a .htaccess file; other servers need a rule an
 * administrator adds. A request to the site itself shows whether that works.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Academy's own data, looked up by value.
 */
final class AcademyScorm {

	const KIND   = 'scorm';
	const ROOT   = 'academy_uploads';
	const PROBE  = 'gemoffload-probe';
	const ANSWER = 'gemoffload-scorm-ok';
	const OPTION = 'gemoffload_scorm_gate';
	const MARKER = 'GemOffload SCORM';

	/** Folders of Academy's that are not packages. */
	const NOT_PACKAGES = [ 'mpdf' ];

	/** Types a package contains that WordPress doesn't list. */
	const TYPES = [
		'html'  => 'text/html; charset=UTF-8',
		'htm'   => 'text/html; charset=UTF-8',
		'xhtml' => 'application/xhtml+xml',
		'js'    => 'application/javascript',
		'mjs'   => 'application/javascript',
		'css'   => 'text/css',
		'json'  => 'application/json',
		'xml'   => 'application/xml',
		'xsd'   => 'application/xml',
		'svg'   => 'image/svg+xml',
		'wasm'  => 'application/wasm',
		'woff'  => 'font/woff',
		'woff2' => 'font/woff2',
		'vtt'   => 'text/vtt',
	];

	/** @var callable( int ): int[] courses containing a lesson */
	private $courses_of_lesson;

	public function __construct( callable $courses_of_lesson ) {
		$this->courses_of_lesson = $courses_of_lesson;
	}

	public function register(): void {
		add_action( 'init', [ $this, 'handle' ], 99 );
		add_action( 'gemoffload/settings_saved', [ $this, 'apply' ], 30, 0 );
	}

	public static function on(): bool {
		return Contexts::kind_enabled( Academy::KEY, self::KIND );
	}

	// ── Serving ─────────────────────────────────────────────────────────────

	public function handle(): void {
		$request = self::requested();
		if ( null === $request ) {
			return;
		}
		list( $folder, $inside ) = $request;

		if ( self::PROBE === $folder ) {
			self::clear_output();
			status_header( 200 );
			nocache_headers();
			header( 'Content-Type: text/plain' );
			echo esc_html( self::ANSWER );
			exit;
		}

		$file = self::file( $folder, $inside );
		if ( '' === $file ) {
			return; // WordPress's own "not found".
		}

		// Switched off, packages are as open as they were before; nothing else
		// is handed out that the web server didn't send itself.
		if ( ! self::on() && ! $this->is_package( $folder ) ) {
			return;
		}
		if ( self::on() && ! $this->may_open( $folder, get_current_user_id() ) ) {
			self::clear_output();
			nocache_headers();
			status_header( 403 );
			wp_die( esc_html__( 'You do not have access to this file.', 'gemoffload' ), '', [ 'response' => 403 ] );
		}

		self::send( $file );
	}

	/**
	 * @return array{0:string,1:string}|null Package folder and the path inside it.
	 */
	private static function requested(): ?array {
		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked against real files below.
		$path = rawurldecode( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) );
		$base = trailingslashit( (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) ) . self::ROOT . '/';
		$path = (string) preg_replace( '#/{2,}#', '/', $path );

		if ( 0 !== strpos( $path, $base ) || false !== strpos( $path, '..' ) || false !== strpos( $path, "\0" ) ) {
			return null;
		}
		$parts = explode( '/', substr( $path, strlen( $base ) ), 2 );
		if ( 2 !== count( $parts ) || '' === $parts[0] || '.' === $parts[0] || '' === $parts[1] || in_array( $parts[0], self::NOT_PACKAGES, true ) ) {
			return null;
		}
		return $parts;
	}

	/** The file to send; '' when there is none that may ever be sent. */
	private static function file( string $folder, string $inside ): string {
		$root = realpath( trailingslashit( wp_get_upload_dir()['basedir'] ) . self::ROOT . '/' . $folder );
		$file = $root ? realpath( $root . '/' . $inside ) : false;
		if ( ! $file || ! is_file( $file ) || 0 !== strpos( $file, $root . DIRECTORY_SEPARATOR ) ) {
			return '';
		}
		$relative = substr( $file, strlen( $root ) + 1 );
		// Dotfiles and server scripts are never content.
		if ( preg_match( '#(^|/|\\\\)\.#', $relative ) || preg_match( '/\.(php\d*|phtml?|phar|pht|phps)(\.|$)/i', $relative ) ) {
			return '';
		}
		return $file;
	}

	/** Whether a course or a lesson launches from this folder. */
	public function is_package( string $folder ): bool {
		return $this->courses_of( $folder ) || $this->lessons_of( $folder );
	}

	/** @return int[] Courses whose package is this folder. */
	private function courses_of( string $folder ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_academy_course_builder_scorm_file' AND ( meta_value = %s OR meta_value LIKE %s )",
			$folder,
			$wpdb->esc_like( $folder . '/' ) . '%'
		) ) );
	}

	/**
	 * Asked of Academy each time: the package of a course, or of a lesson in a
	 * course. A folder nothing refers to opens for administrators only.
	 */
	public function may_open( string $folder, int $user_id ): bool {
		if ( $user_id && user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		if ( ! class_exists( '\Academy\Helper' ) ) {
			return false;
		}

		try {
			foreach ( $this->courses_of( $folder ) as $course ) {
				if ( \Academy\Helper::has_permission_to_access_curriculum( $course, $user_id ) ) {
					return true;
				}
			}
			foreach ( $this->lessons_of( $folder ) as $lesson ) {
				foreach ( call_user_func( $this->courses_of_lesson, $lesson ) as $course ) {
					if ( \Academy\Helper::has_permission_to_access_lesson_curriculum( $course, $lesson, $user_id ) ) {
						return true;
					}
				}
			}
		} catch ( \Throwable $e ) {
			return false;
		}
		return false;
	}

	/**
	 * @return int[] Lessons whose launch address is inside this folder.
	 */
	private function lessons_of( string $folder ): array {
		global $wpdb;
		// The address is stored serialized or as JSON, which escapes the slashes.
		$plain = '%' . $wpdb->esc_like( self::ROOT . '/' . $folder . '/' ) . '%';
		$json  = '%' . $wpdb->esc_like( self::ROOT . '\\/' . $folder . '\\/' ) . '%';

		$hp = ! class_exists( '\Academy\Lesson\LessonApi\Lesson' ) || \Academy\Lesson\LessonApi\Lesson::is_hp();
		$sql = $hp
			? "SELECT lesson_id FROM {$wpdb->prefix}academy_lessonmeta WHERE meta_key = 'scorm_data' AND ( meta_value LIKE %s OR meta_value LIKE %s )"
			: "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'scorm_data' AND ( meta_value LIKE %s OR meta_value LIKE %s )";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- one of two fixed statements.
		return array_values( array_unique( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $plain, $json ) ) ) ) );
	}

	private static function send( string $file ): void {
		$extension = strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
		$type      = self::TYPES[ $extension ] ?? ( wp_check_filetype( $file )['type'] ?: 'application/octet-stream' );
		$size      = (int) filesize( $file );
		$start     = 0;
		$end       = $size - 1;

		self::clear_output();
		status_header( 200 );
		// Players seek in videos with a byte range.
		$range = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';
		if ( preg_match( '/^bytes=(\d*)-(\d*)$/', $range, $m ) && ( '' !== $m[1] || '' !== $m[2] ) ) {
			if ( '' === $m[1] ) {
				$start = max( 0, $size - (int) $m[2] );
			} else {
				$start = (int) $m[1];
				$end   = '' === $m[2] ? $end : min( $end, (int) $m[2] );
			}
			if ( $start > $end ) {
				status_header( 416 );
				header( "Content-Range: bytes */$size" );
				exit;
			}
			status_header( 206 );
			header( "Content-Range: bytes $start-$end/$size" );
		}

		header_remove( 'Expires' );
		header( 'Cache-Control: private, max-age=300' );
		header( 'Content-Type: ' . $type );
		header( 'Content-Length: ' . max( 0, $end - $start + 1 ) );
		header( 'Accept-Ranges: bytes' );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming a file in chunks.
		$handle = fopen( $file, 'rb' );
		if ( $handle ) {
			fseek( $handle, $start );
			$left = $end - $start + 1;
			while ( $left > 0 && ! feof( $handle ) && ! connection_aborted() ) {
				$chunk = (string) fread( $handle, min( MB_IN_BYTES, $left ) );
				$left -= strlen( $chunk );
				echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file body.
				flush();
			}
			fclose( $handle );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions
		exit;
	}

	private static function clear_output(): void {
		while ( ob_get_level() > 0 && ob_end_clean() ) {
			continue;
		}
	}

	// ── The web server ──────────────────────────────────────────────────────

	/** After the switches change: tell Apache, then test what really happens. */
	public function apply(): void {
		$root = trailingslashit( wp_get_upload_dir()['basedir'] ) . self::ROOT;
		if ( ! is_dir( $root ) && ( ! self::on() || ! wp_mkdir_p( $root ) ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		$index = (string) wp_parse_url( home_url( '/index.php' ), PHP_URL_PATH );
		$rules = self::on() ? [
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteCond %{REQUEST_URI} !/' . self::ROOT . '/(' . implode( '|', self::NOT_PACKAGES ) . ')/',
			'RewriteRule ^[^/]+/.+ ' . $index . ' [L]',
			'</IfModule>',
		] : [];
		if ( $rules || is_file( "$root/.htaccess" ) ) {
			insert_with_markers( "$root/.htaccess", self::MARKER, $rules );
		}
		delete_option( self::OPTION );
		if ( self::on() ) {
			self::protected_by_server();
		}
	}

	/**
	 * Whether a file in a package folder reaches WordPress. Asked again after an
	 * hour while it doesn't, once a day while it does.
	 */
	public static function protected_by_server(): bool {
		$saved = get_option( self::OPTION );
		if ( is_array( $saved ) && $saved['at'] > time() - ( $saved['ok'] ? DAY_IN_SECONDS : HOUR_IN_SECONDS ) ) {
			return $saved['ok'];
		}

		// A real file: a server that sends it itself answers with its content.
		$folder = trailingslashit( wp_get_upload_dir()['basedir'] ) . self::ROOT . '/' . self::PROBE;
		$name   = 'probe-' . wp_generate_password( 12, false ) . '.html';
		$ok     = false;
		if ( wp_mkdir_p( $folder ) && false !== file_put_contents( "$folder/$name", 'open' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- a temporary test file.
			$response = wp_remote_get( trailingslashit( wp_get_upload_dir()['baseurl'] ) . self::ROOT . '/' . self::PROBE . '/' . $name, [
				'timeout'     => 15,
				'redirection' => 0,
				'sslverify'   => false, // This site asking itself; local certificates are common.
			] );
			$ok       = ! is_wp_error( $response ) && self::ANSWER === trim( (string) wp_remote_retrieve_body( $response ) );
			wp_delete_file( "$folder/$name" );
			rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- the empty test folder.
		}

		/**
		 * Filters whether the web server hands SCORM files to WordPress.
		 *
		 * @param bool $ok Result of the test.
		 */
		$ok = (bool) apply_filters( 'gemoffload/scorm_gate_works', $ok );

		update_option( self::OPTION, [
			'ok' => $ok,
			'at' => time(),
		], false );
		return $ok;
	}

	/** The nginx rule that sends package files to WordPress. */
	public static function nginx_rule(): string {
		$path  = (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) . '/' . self::ROOT . '/';
		$index = (string) wp_parse_url( home_url( '/index.php' ), PHP_URL_PATH );
		return 'location ~ ^' . $path . '(?!(' . implode( '|', self::NOT_PACKAGES ) . ')/)[^/]+/ { rewrite ^ ' . $index . ' last; }';
	}
}
