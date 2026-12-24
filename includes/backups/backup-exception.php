<?php
namespace GemOffload\Backups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A backup or restore step that cannot continue. The message is shown to administrators.
 */
class BackupException extends \RuntimeException {}
