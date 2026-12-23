<?php
/**
 * Journal of one backup: a small text file in the folder of the backup.
 *
 * It tells what happened and why a step failed. It never receives a secret (no token, no password, no
 * database credential): callers pass messages, not requests.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- append-only journal inside the backup folder.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Log {

	/**
	 * Largest size of a journal; after that a single closing line is written and the rest is dropped.
	 */
	const MAX_BYTES = 1048576;

	/**
	 * Adds a line.
	 *
	 * @param string $id      Backup identifier.
	 * @param string $level   "info", "warning" or "error".
	 * @param string $message Message (one line; line breaks are removed).
	 * @return void
	 */
	public static function add( $id, $level, $message ) {
		$dir = VEFBR_Paths::set_dir( $id );

		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		$file = $dir . '/log.txt';
		$size = is_file( $file ) ? (int) filesize( $file ) : 0;

		if ( $size > self::MAX_BYTES ) {
			return;
		}

		$level = in_array( $level, array( 'info', 'warning', 'error' ), true ) ? $level : 'info';
		$line  = gmdate( 'Y-m-d H:i:s' ) . ' [' . $level . '] ' . substr( preg_replace( '/\s+/', ' ', (string) $message ), 0, 1000 ) . "\n";

		if ( $size + strlen( $line ) > self::MAX_BYTES ) {
			$line = gmdate( 'Y-m-d H:i:s' ) . " [warning] The journal is full; the next lines are not kept.\n";
		}

		file_put_contents( $file, $line, FILE_APPEND ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * The last lines of a journal.
	 *
	 * @param string $id    Backup identifier.
	 * @param int    $count Number of lines.
	 * @return array<int,string>
	 */
	public static function tail( $id, $count = 200 ) {
		$dir = VEFBR_Paths::set_dir( $id );

		if ( '' === $dir || ! is_file( $dir . '/log.txt' ) ) {
			return array();
		}

		$lines = file( $dir . '/log.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

		return false === $lines ? array() : array_slice( $lines, -1 * max( 1, (int) $count ) );
	}
}
