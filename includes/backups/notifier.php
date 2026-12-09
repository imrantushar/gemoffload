<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email and webhook messages about backups.
 */
final class Notifier {

	public static function backup_finished( array $result ): void {
		$notify = Config::get()['notify'];
		$bad    = in_array( $result['status'], [ 'failed', 'partial' ], true );
		if ( ( $bad && ! $notify['on_failure'] ) || ( ! $bad && ( 'ok' !== $result['status'] || ! $notify['on_success'] ) ) ) {
			return;
		}
		$labels = [
			'ok'      => __( 'Backup finished', 'gemoffload' ),
			'partial' => __( 'Backup stored, but a destination failed', 'gemoffload' ),
			'failed'  => __( 'Backup FAILED', 'gemoffload' ),
		];
		self::send( $labels[ $result['status'] ], trim( $result['id'] . "\n" . $result['message'] ), $result['status'] );
	}

	public static function send( string $title, string $body, string $status ): void {
		$notify  = Config::get()['notify'];
		$host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$subject = "[{$host}] {$title}";
		$text    = $title . "\n\n" . home_url() . "\n" . $body . "\n\n" . network_admin_url( 'admin.php?page=' . GEMOFFLOAD_PLUGIN_SLUG . '-settings&tab=backups' );

		$to = array_filter( array_map( 'trim', explode( ',', (string) $notify['email'] ) ), 'is_email' );
		wp_mail( $to ? $to : get_site_option( 'admin_email' ), $subject, $text );

		if ( '' !== $notify['webhook'] ) {
			wp_safe_remote_post( $notify['webhook'], [
				'timeout'  => 15,
				'blocking' => false,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				// "text" is what Slack and compatible chats display.
				'body'     => wp_json_encode( [
					'text'   => $subject . "\n" . $body,
					'status' => $status,
					'site'   => home_url(),
				] ),
			] );
		}
	}
}
