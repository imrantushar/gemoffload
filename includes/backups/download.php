<?php
namespace GemOffload\Backups;

use GemOffload\Backups\Destinations\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends one backup file to an administrator's browser, as stored or decrypted.
 *
 * phpcs:disable WordPress.WP.AlternativeFunctions -- streaming large files.
 */
final class Download {

	public static function url( string $id, string $file, bool $decrypt = false ): string {
		return add_query_arg(
			[
				'action'   => 'gemoffload_backup_download',
				'id'       => $id,
				'file'     => $file,
				'decrypt'  => $decrypt ? 1 : 0,
				'_wpnonce' => wp_create_nonce( 'gemoffload_download_' . $id . $file ),
			],
			admin_url( 'admin-post.php' )
		);
	}

	public static function handle(): void {
		$id   = sanitize_text_field( wp_unslash( $_GET['id'] ?? '' ) );
		$file = sanitize_text_field( wp_unslash( $_GET['file'] ?? '' ) );
		if ( ! Backups::can() || ! check_admin_referer( 'gemoffload_download_' . $id . $file ) ) {
			wp_die( esc_html__( 'You are not allowed to download backups.', 'gemoffload' ), '', [ 'response' => 403 ] );
		}
		$entry = Catalog::get( $id );
		$row   = null;
		foreach ( $entry['manifest']['files'] ?? [] as $candidate ) {
			if ( $candidate['name'] === $file ) {
				$row = $candidate;
			}
		}
		if ( ! $row ) {
			wp_die( esc_html__( 'That backup file is not listed.', 'gemoffload' ), '', [ 'response' => 404 ] );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
		$temp = Workspace::dir( 'tmp' ) . '/dl-' . wp_generate_password( 16, false );
		try {
			$destination = Registry::make( $entry['destinations'][0] );
			$state       = [];
			while ( ! $destination->download_step( $row['remote'], $temp, $state, microtime( true ) + 30 ) ) {
				continue;
			}
			if ( hash_file( 'sha256', $temp ) !== $row['sha256'] ) {
				throw new BackupException( __( 'The stored file does not match its checksum.', 'gemoffload' ) );
			}
			$send = $temp;
			$name = $row['remote'];
			if ( ! empty( $_GET['decrypt'] ) && Crypto::SUFFIX === substr( $name, -4 ) ) {
				$step = [];
				while ( ! Crypto::decrypt_step( $temp, $temp . '.plain', Config::passphrase(), $step, microtime( true ) + 30 ) ) {
					continue;
				}
				$send = $temp . '.plain';
				$name = substr( $name, 0, -4 );
			}
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
			nocache_headers();
			header( 'Content-Type: application/octet-stream' );
			header( 'Content-Disposition: attachment; filename="' . $name . '"' );
			header( 'Content-Length: ' . filesize( $send ) );
			header( 'X-Content-Type-Options: nosniff' );
			readfile( $send );
		} catch ( BackupException $e ) {
			wp_die( esc_html( $e->getMessage() ), '', [ 'response' => 500 ] );
		} finally {
			wp_delete_file( $temp );
			wp_delete_file( $temp . '.plain' );
		}
		exit;
	}
}
